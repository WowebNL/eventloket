<?php

declare(strict_types=1);

/**
 * A zaak whose notifications never arrived, or whose finish chain failed and
 * left the placeholder behind, is read again from ZGW by ZaakResync. These
 * tests pin what that read writes, what it leaves alone in a dry run, and that
 * a second run finds nothing left to do and sends nothing.
 */

use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Enums\ZaakResyncOutcome;
use App\Models\Municipality;
use App\Models\MunicipalityZgwConnection;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Notifications\Result;
use App\Notifications\ZaakStatusChanged;
use App\Services\Zgw\ZaakResync;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\Fakes\ZgwHttpFake;

beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');
    Cache::flush();

    $this->municipality = Municipality::factory()->create();
    $this->zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $this->municipality->id,
        'connection' => 'main',
    ]);
    $this->organisation = Organisation::factory()->create();
});

/**
 * Fake a zaak in ZGW. With a resultaat the expand carries the resultaat and
 * its resultaattype, the way Open Zaak returns them.
 *
 * @param  array<string, string>  $eigenschappen  naam => waarde
 */
function resyncFakeZaak(string $uuid, string $status, ?string $resultaat = null, array $eigenschappen = [], ?string $einddatum = null): string
{
    $base = ZgwHttpFake::$baseUrl;
    $zaakUrl = $base.'/zaken/api/v1/zaken/'.$uuid;

    $expand = [
        'status' => [
            'url' => $base.'/zaken/api/v1/statussen/'.$uuid,
            '_expand' => [
                'statustype' => [
                    'url' => $base.'/catalogi/api/v1/statustypen/'.md5($status),
                    'omschrijving' => $status,
                ],
            ],
        ],
        'eigenschappen' => array_map(fn (string $naam, string $waarde): array => [
            'url' => $zaakUrl.'/zaakeigenschappen/'.md5($naam),
            'zaak' => $zaakUrl,
            'eigenschap' => $base.'/catalogi/api/v1/eigenschappen/'.md5($naam),
            'naam' => $naam,
            'waarde' => $waarde,
        ], array_keys($eigenschappen), array_values($eigenschappen)),
    ];

    $data = ['_expand' => $expand, 'einddatum' => $einddatum];

    if ($resultaat !== null) {
        $data['resultaat'] = $base.'/zaken/api/v1/resultaten/'.$uuid;
        $data['_expand']['resultaat'] = [
            'url' => $base.'/zaken/api/v1/resultaten/'.$uuid,
            'resultaattype' => $base.'/catalogi/api/v1/resultaattypen/'.md5($resultaat),
            '_expand' => [
                'resultaattype' => [
                    'url' => $base.'/catalogi/api/v1/resultaattypen/'.md5($resultaat),
                    'omschrijving' => $resultaat,
                ],
            ],
        ];
    }

    ZgwHttpFake::fakeSingleZaak($uuid, $data);

    return $zaakUrl;
}

function resyncFakeCounts(): void
{
    ZgwHttpFake::fakeZaakinformatieobjecten();
    Http::fake([
        ZgwHttpFake::$baseUrl.'/besluiten/api/v1/besluiten*' => Http::response(ZgwHttpFake::envelope([
            ['url' => ZgwHttpFake::$baseUrl.'/besluiten/api/v1/besluiten/1'],
        ]), 200),
    ]);
}

function resyncZaak(object $test, string $zaakUrl, string $status = 'In behandeling', ?string $resultaat = null): Zaak
{
    return Zaak::factory()->create([
        'zaaktype_id' => $test->zaaktype->id,
        'organisation_id' => $test->organisation->id,
        'zgw_zaak_url' => $zaakUrl,
        'reference_data' => new ZaakReferenceData(
            registratiedatum: now()->toIso8601String(),
            status_name: $status,
            statustype_url: ZgwHttpFake::$baseUrl.'/catalogi/api/v1/statustypen/'.md5($status),
            naam_evenement: 'Test event',
            resultaat: $resultaat,
        ),
    ]);
}

function resyncOrganisers(Organisation $organisation, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        $organisation->users()->attach(
            User::factory()->create(['role' => Role::Organiser]),
            ['role' => OrganisationRole::Member],
        );
    }
}

test('a zaak closed in ZGW is closed locally after a resync, with its resultaattype', function () {
    $zaakUrl = resyncFakeZaak('r1', 'Afgehandeld', 'Vergunning verleend', einddatum: '2026-12-14');
    $zaak = resyncZaak($this, $zaakUrl);

    expect($zaak->isClosed())->toBeFalse();

    $result = app(ZaakResync::class)->run($zaak);

    $zaak->refresh();

    expect($result->outcome)->toBe(ZaakResyncOutcome::Updated)
        ->and($result->isClosedInZgw())->toBeTrue()
        ->and($result->einddatum)->toBe('2026-12-14')
        ->and($zaak->isClosed())->toBeTrue()
        ->and($zaak->reference_data->resultaat)->toBe('Vergunning verleend')
        ->and($zaak->reference_data->resultaattype_url)->toBe(ZgwHttpFake::$baseUrl.'/catalogi/api/v1/resultaattypen/'.md5('Vergunning verleend'))
        ->and($zaak->reference_data->status_name)->toBe('Afgehandeld')
        ->and(array_keys($result->changes))->toEqualCanonicalizing(['status_name', 'statustype_url', 'resultaat', 'resultaattype_url']);
});

test('the placeholder of a failed finish is replaced by the open state ZGW holds', function () {
    $zaakUrl = resyncFakeZaak('r2', 'In behandeling');
    $zaak = resyncZaak($this, $zaakUrl, resultaat: ZaakResync::PLACEHOLDER);

    expect($zaak->isClosed())->toBeTrue();

    $result = app(ZaakResync::class)->run($zaak);

    expect($result->outcome)->toBe(ZaakResyncOutcome::Updated)
        ->and($result->changes['resultaat'])->toBe(['old' => ZaakResync::PLACEHOLDER, 'new' => null])
        ->and($result->isClosedInZgw())->toBeFalse()
        ->and($zaak->refresh()->isClosed())->toBeFalse();
});

test('a dry run writes nothing, fills no cache and sends nothing', function () {
    Notification::fake();
    resyncFakeCounts();
    resyncOrganisers($this->organisation, 2);

    $zaakUrl = resyncFakeZaak('r3', 'Afgehandeld', 'Vergunning verleend', ['naam_evenement' => 'Testevenement Zonnedorp']);
    $zaak = resyncZaak($this, $zaakUrl);
    $before = $zaak->fresh()->getRawOriginal('reference_data');
    $updatedAt = $zaak->updated_at->toIso8601String();

    $result = app(ZaakResync::class)->run($zaak, dryRun: true, notifyStatusChange: true, withCounts: true);

    $zaak->refresh();

    expect($result->outcome)->toBe(ZaakResyncOutcome::WouldUpdate)
        ->and($result->changedEigenschappen)->toBe(['naam_evenement'])
        ->and($result->documentCount)->toBe(2)
        ->and($result->besluitCount)->toBe(1)
        ->and($zaak->getRawOriginal('reference_data'))->toBe($before)
        ->and($zaak->updated_at->toIso8601String())->toBe($updatedAt)
        ->and(Cache::has("zaak.{$zaak->id}.openzaak.v2"))->toBeFalse()
        ->and(Cache::has("zaak.{$zaak->id}.documenten"))->toBeFalse()
        ->and(Cache::has("zaak.{$zaak->id}.besluiten"))->toBeFalse()
        ->and(Activity::where('log_name', 'zgw-resync')->count())->toBe(0);

    Notification::assertNothingSent();
});

test('a second run finds nothing to change and sends nothing', function () {
    Notification::fake();
    resyncOrganisers($this->organisation, 2);

    $zaakUrl = resyncFakeZaak('r4', 'Afgehandeld', 'Vergunning verleend', ['naam_evenement' => 'Testevenement Zonnedorp']);
    $zaak = resyncZaak($this, $zaakUrl);

    $first = app(ZaakResync::class)->run($zaak, notifyStatusChange: true);
    $second = app(ZaakResync::class)->run($zaak->fresh(), notifyStatusChange: true);

    expect($first->outcome)->toBe(ZaakResyncOutcome::Updated)
        ->and($first->notified)->toBe(2)
        ->and($second->outcome)->toBe(ZaakResyncOutcome::Unchanged)
        ->and($second->hasChanges())->toBeFalse()
        ->and($second->notified)->toBe(0)
        ->and(Activity::where('log_name', 'zgw-resync')->count())->toBe(1);

    Notification::assertSentTimes(ZaakStatusChanged::class, 2);
    Notification::assertNotSentTo($this->organisation->users, Result::class);
});

test('without the option no status change notification goes out', function () {
    Notification::fake();
    resyncOrganisers($this->organisation, 2);

    $zaak = resyncZaak($this, resyncFakeZaak('r5', 'Afgehandeld', 'Vergunning verleend'));

    $result = app(ZaakResync::class)->run($zaak);

    expect($result->outcome)->toBe(ZaakResyncOutcome::Updated)
        ->and($result->notified)->toBe(0);

    Notification::assertNothingSent();
});

test('a connection that suppresses notifications gets no status change notification', function () {
    Notification::fake();
    resyncOrganisers($this->organisation, 1);

    $municipality = Municipality::factory()->create();
    MunicipalityZgwConnection::factory()->for($municipality)->active()->create([
        'zaken_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/',
        'catalogi_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/',
        'documenten_url' => ZgwHttpFake::$baseUrl.'/documenten/api/v1/',
        'besluiten_url' => ZgwHttpFake::$baseUrl.'/besluiten/api/v1/',
        'suppress_notifications' => true,
    ]);
    $this->zaaktype = Zaaktype::factory()->for($municipality)->create(['connection' => "gemeente_{$municipality->id}"]);

    $zaak = resyncZaak($this, resyncFakeZaak('r6', 'Afgehandeld', 'Vergunning verleend'));

    $result = app(ZaakResync::class)->run($zaak, notifyStatusChange: true);

    expect($zaak->suppressesNotifications())->toBeTrue()
        ->and($result->connection)->toBe("gemeente_{$municipality->id}")
        ->and($result->outcome)->toBe(ZaakResyncOutcome::Updated)
        ->and($result->notified)->toBe(0);

    Notification::assertNothingSent();
});

test('a resultaattype missing from the expand is fetched on its own', function () {
    $base = ZgwHttpFake::$baseUrl;
    // The shape a Zaken API returns when it does not honour the nested
    // expand: the resultaat is there, its resultaattype is not.
    ZgwHttpFake::fakeSingleZaak('r7', [
        'resultaat' => $base.'/zaken/api/v1/resultaten/r7',
        'einddatum' => '2026-12-14',
        '_expand' => [
            'status' => ['_expand' => ['statustype' => ['url' => $base.'/catalogi/api/v1/statustypen/9', 'omschrijving' => 'Afgehandeld']]],
            'resultaat' => [
                'url' => $base.'/zaken/api/v1/resultaten/r7',
                'resultaattype' => $base.'/catalogi/api/v1/resultaattypen/r7',
            ],
        ],
    ]);
    Http::fake([
        $base.'/catalogi/api/v1/resultaattypen/r7' => Http::response([
            'url' => $base.'/catalogi/api/v1/resultaattypen/r7',
            'omschrijving' => 'Ingetrokken',
        ], 200),
    ]);

    $zaak = resyncZaak($this, $base.'/zaken/api/v1/zaken/r7');

    $result = app(ZaakResync::class)->run($zaak);

    expect($result->isClosedInZgw())->toBeTrue()
        ->and($zaak->refresh()->reference_data->resultaat)->toBe('Ingetrokken')
        ->and($zaak->reference_data->resultaattype_url)->toBe($base.'/catalogi/api/v1/resultaattypen/r7');
});

test('a failing read reports the HTTP status and changes nothing', function () {
    Http::fake([
        ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/r8*' => Http::response(['detail' => 'Testevenement Zonnedorp'], 403),
    ]);

    $zaak = resyncZaak($this, ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/r8', resultaat: ZaakResync::PLACEHOLDER);
    $before = $zaak->fresh()->getRawOriginal('reference_data');

    $result = app(ZaakResync::class)->run($zaak);

    expect($result->outcome)->toBe(ZaakResyncOutcome::Failed)
        ->and($result->failure)->toBe('HTTP 403')
        ->and($result->isClosedInZgw())->toBeFalse()
        ->and($zaak->refresh()->getRawOriginal('reference_data'))->toBe($before);
});

test('a zaak another resync holds is left alone', function () {
    $zaak = resyncZaak($this, resyncFakeZaak('r9', 'Afgehandeld', 'Vergunning verleend'));

    $lock = Cache::lock("zaak-resync:{$zaak->id}", 60);
    $lock->get();

    $result = app(ZaakResync::class)->run($zaak);

    $lock->release();

    expect($result->outcome)->toBe(ZaakResyncOutcome::Failed)
        ->and($zaak->refresh()->isClosed())->toBeFalse();
});
