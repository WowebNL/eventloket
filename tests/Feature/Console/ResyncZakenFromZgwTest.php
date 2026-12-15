<?php

declare(strict_types=1);

/**
 * zaak:resync-zgw selects zaken and reads each of them again from its own ZGW
 * connection. These tests pin the selection rules, the dry run, the output
 * (which must never show an eigenschap value) and that a second run changes
 * nothing and sends nothing.
 */

use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Models\Municipality;
use App\Models\MunicipalityZgwConnection;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Notifications\ZaakStatusChanged;
use App\Services\Zgw\ZaakResync;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Fakes\ZgwHttpFake;

const CLI_RESYNC_OWN_BASE = 'https://gemeente.example.com';

beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');
    Cache::flush();
    Notification::fake();
    Http::preventStrayRequests();

    // The command counts documents and besluiten too.
    foreach ([ZgwHttpFake::$baseUrl, CLI_RESYNC_OWN_BASE] as $base) {
        Http::fake([
            $base.'/zaken/api/v1/zaakinformatieobjecten*' => Http::response(ZgwHttpFake::envelope([]), 200),
            $base.'/besluiten/api/v1/besluiten*' => Http::response(ZgwHttpFake::envelope([]), 200),
        ]);
    }

    $this->organisation = Organisation::factory()->create();
    $this->mainZaaktype = Zaaktype::factory()->for(Municipality::factory())->create(['connection' => 'main']);
});

/**
 * Fake a zaak on the given ZGW base url, with the status and, when given, the
 * resultaat expanded the way Open Zaak returns them.
 *
 * @param  array<string, string>  $eigenschappen  naam => waarde
 */
function cliResyncFakeZaak(string $base, string $uuid, string $status, ?string $resultaat = null, array $eigenschappen = []): string
{
    $zaakUrl = $base.'/zaken/api/v1/zaken/'.$uuid;

    $data = [
        'url' => $zaakUrl,
        'zaaktype' => $base.'/catalogi/api/v1/zaaktypen/1',
        'identificatie' => 'ZAAK-'.$uuid,
        'einddatum' => $resultaat === null ? null : '2026-12-14',
        'resultaat' => null,
        '_expand' => [
            'status' => ['_expand' => ['statustype' => [
                'url' => $base.'/catalogi/api/v1/statustypen/'.md5($status),
                'omschrijving' => $status,
            ]]],
            'eigenschappen' => array_map(fn (string $naam, string $waarde): array => [
                'url' => $zaakUrl.'/zaakeigenschappen/'.md5($naam),
                'naam' => $naam,
                'waarde' => $waarde,
            ], array_keys($eigenschappen), array_values($eigenschappen)),
        ],
    ];

    if ($resultaat !== null) {
        $data['resultaat'] = $base.'/zaken/api/v1/resultaten/'.$uuid;
        $data['_expand']['resultaat'] = [
            'url' => $data['resultaat'],
            'resultaattype' => $base.'/catalogi/api/v1/resultaattypen/'.md5($resultaat),
            '_expand' => ['resultaattype' => [
                'url' => $base.'/catalogi/api/v1/resultaattypen/'.md5($resultaat),
                'omschrijving' => $resultaat,
            ]],
        ];
    }

    Http::fake([$zaakUrl.'*' => Http::response($data, 200)]);

    return $zaakUrl;
}

function cliResyncZaak(Zaaktype $zaaktype, ?Organisation $organisation, ?string $zaakUrl, ?string $resultaat = null, array $attributes = []): Zaak
{
    return Zaak::factory()->create(array_merge([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $organisation?->id,
        'zgw_zaak_url' => $zaakUrl,
        'reference_data' => new ZaakReferenceData(
            registratiedatum: now()->toIso8601String(),
            status_name: 'In behandeling',
            statustype_url: ZgwHttpFake::$baseUrl.'/catalogi/api/v1/statustypen/'.md5('In behandeling'),
            naam_evenement: 'Test event',
            resultaat: $resultaat,
        ),
    ], $attributes));
}

/**
 * A municipality on its own ZGW instance at the given base url, with a
 * zaaktype hosted there.
 */
function cliResyncOwnInstance(string $base = CLI_RESYNC_OWN_BASE): Zaaktype
{
    $municipality = Municipality::factory()->create();
    MunicipalityZgwConnection::factory()->for($municipality)->active()->create([
        'zaken_url' => $base.'/zaken/api/v1/',
        'catalogi_url' => $base.'/catalogi/api/v1/',
        'documenten_url' => $base.'/documenten/api/v1/',
        'besluiten_url' => $base.'/besluiten/api/v1/',
    ]);

    return Zaaktype::factory()->for($municipality)->create(['connection' => "gemeente_{$municipality->id}"]);
}

function cliResyncAgeOf(Zaak $zaak, int $minutes): void
{
    DB::table('zaken')->where('id', $zaak->id)->update(['updated_at' => now()->subMinutes($minutes)]);
}

test('a zaak closed in ZGW is closed locally after a resync by zaaknummer', function () {
    $zaak = cliResyncZaak($this->mainZaaktype, $this->organisation, cliResyncFakeZaak(ZgwHttpFake::$baseUrl, 'c1', 'Afgehandeld', 'Vergunning verleend'));

    $this->artisan('zaak:resync-zgw', ['--public-id' => [$zaak->public_id]])
        ->expectsOutputToContain('resultaat: (none) -> "Vergunning verleend"')
        ->expectsOutputToContain('Read: 1, changed: 1, unchanged: 0, failed: 0.')
        ->assertSuccessful();

    expect($zaak->refresh()->isClosed())->toBeTrue()
        ->and($zaak->reference_data->resultaat)->toBe('Vergunning verleend');

    Notification::assertNothingSent();
});

test('a dry run shows the differences, writes nothing and never shows an eigenschap value', function () {
    $zaak = cliResyncZaak($this->mainZaaktype, $this->organisation, cliResyncFakeZaak(
        ZgwHttpFake::$baseUrl,
        'c2',
        'Afgehandeld',
        'Vergunning verleend',
        ['naam_evenement' => 'Testevenement Zonnedorp', 'organisator' => 'Stichting Zonnedorp'],
    ));
    $before = $zaak->fresh()->getRawOriginal('reference_data');

    Artisan::call('zaak:resync-zgw', ['--public-id' => [$zaak->public_id], '--dry-run' => true, '--notify-status-change' => true]);
    $output = Artisan::output();

    expect($output)->toContain('Dry run: nothing is written and nothing is sent.')
        ->toContain('would_update')
        ->toContain('status: "In behandeling" -> "Afgehandeld"')
        ->toContain('changed eigenschappen: naam_evenement, organisator')
        ->toContain('einddatum 2026-12-14')
        ->toContain('Read: 1, would change: 1, unchanged: 0, failed: 0.')
        ->not->toContain('Zonnedorp')
        ->and($zaak->refresh()->getRawOriginal('reference_data'))->toBe($before)
        ->and(Cache::has("zaak.{$zaak->id}.openzaak.v2"))->toBeFalse();

    Notification::assertNothingSent();
});

test('a second run changes nothing and sends no second notification', function () {
    $organiser = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation->users()->attach($organiser, ['role' => OrganisationRole::Member]);

    $zaak = cliResyncZaak($this->mainZaaktype, $this->organisation, cliResyncFakeZaak(ZgwHttpFake::$baseUrl, 'c3', 'Afgehandeld', 'Vergunning verleend'));

    $this->artisan('zaak:resync-zgw', ['--public-id' => [$zaak->public_id], '--notify-status-change' => true])
        ->expectsOutputToContain('status change notification sent to 1 user(s)')
        ->expectsOutputToContain('Read: 1, changed: 1, unchanged: 0, failed: 0.')
        ->assertSuccessful();

    $this->artisan('zaak:resync-zgw', ['--public-id' => [$zaak->public_id], '--notify-status-change' => true])
        ->expectsOutputToContain('Read: 1, changed: 0, unchanged: 1, failed: 0.')
        ->assertSuccessful();

    Notification::assertSentToTimes($organiser, ZaakStatusChanged::class, 1);
});

test('a zaaknummer on two connections is refused without --connection', function () {
    $first = cliResyncOwnInstance();
    $second = cliResyncOwnInstance('https://ander.example.com');

    $one = cliResyncZaak($first, $this->organisation, cliResyncFakeZaak(CLI_RESYNC_OWN_BASE, 'c4', 'Afgehandeld', 'Vergunning verleend'), attributes: ['public_id' => 'ZAAK-2026-000000042']);
    $two = cliResyncZaak($second, $this->organisation, 'https://ander.example.com/zaken/api/v1/zaken/c4', attributes: ['public_id' => 'ZAAK-2026-000000042']);

    $this->artisan('zaak:resync-zgw', ['--public-id' => ['ZAAK-2026-000000042']])
        ->expectsOutputToContain('exists on more than one connection')
        ->assertFailed();

    Http::assertNothingSent();

    $this->artisan('zaak:resync-zgw', ['--public-id' => ['ZAAK-2026-000000042'], '--connection' => $one->zgwConnectionName()])
        ->expectsOutputToContain('Read: 1, changed: 1, unchanged: 0, failed: 0.')
        ->assertSuccessful();

    expect($one->refresh()->isClosed())->toBeTrue()
        ->and($two->refresh()->isClosed())->toBeFalse();
});

test('--open on a connection reads its open and placeholder zaken and nothing else', function () {
    $own = cliResyncOwnInstance();
    $connection = "gemeente_{$own->municipality_id}";

    $open = cliResyncZaak($own, $this->organisation, cliResyncFakeZaak(CLI_RESYNC_OWN_BASE, 'o1', 'Afgehandeld', 'Vergunning verleend'));
    $placeholder = cliResyncZaak($own, $this->organisation, cliResyncFakeZaak(CLI_RESYNC_OWN_BASE, 'o2', 'In behandeling'), ZaakResync::PLACEHOLDER);
    $closed = cliResyncZaak($own, $this->organisation, CLI_RESYNC_OWN_BASE.'/zaken/api/v1/zaken/o3', 'Vergunning verleend');
    $imported = cliResyncZaak($own, $this->organisation, null, attributes: ['imported_data' => ['bron' => 'import']]);
    $onMain = cliResyncZaak($this->mainZaaktype, $this->organisation, ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/o4');

    $this->artisan('zaak:resync-zgw', ['--connection' => $connection, '--open' => true])
        ->expectsOutputToContain('Selected 2 zaak/zaken.')
        ->expectsOutputToContain('Read: 2, changed: 2, unchanged: 0, failed: 0.')
        ->assertSuccessful();

    expect($open->refresh()->isClosed())->toBeTrue()
        ->and($placeholder->refresh()->isClosed())->toBeFalse()
        ->and($closed->refresh()->reference_data->resultaat)->toBe('Vergunning verleend');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/zaken/o3')
        || str_contains($request->url(), '/zaken/o4'));
});

test('--municipality with --all reads every zaak of that municipality', function () {
    $own = cliResyncOwnInstance();

    cliResyncZaak($own, $this->organisation, cliResyncFakeZaak(CLI_RESYNC_OWN_BASE, 'm1', 'In behandeling'));
    cliResyncZaak($own, $this->organisation, cliResyncFakeZaak(CLI_RESYNC_OWN_BASE, 'm2', 'Afgehandeld', 'Vergunning verleend'), 'Vergunning verleend');
    cliResyncZaak($this->mainZaaktype, $this->organisation, ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/m3');

    $this->artisan('zaak:resync-zgw', ['--municipality' => (string) $own->municipality_id, '--all' => true])
        ->expectsOutputToContain('Selected 2 zaak/zaken.')
        ->assertSuccessful();
});

test('--stuck only picks up zaken that sat on the placeholder for over an hour', function () {
    $stuck = cliResyncZaak($this->mainZaaktype, $this->organisation, cliResyncFakeZaak(ZgwHttpFake::$baseUrl, 's1', 'In behandeling'), ZaakResync::PLACEHOLDER);
    $recent = cliResyncZaak($this->mainZaaktype, $this->organisation, ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/s2', ZaakResync::PLACEHOLDER);
    $open = cliResyncZaak($this->mainZaaktype, $this->organisation, ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/s3');

    cliResyncAgeOf($stuck, 120);
    cliResyncAgeOf($recent, 10);
    cliResyncAgeOf($open, 120);

    $this->artisan('zaak:resync-zgw', ['--stuck' => true])
        ->expectsOutputToContain('Selected 1 zaak/zaken.')
        ->expectsOutputToContain('resultaat: "wordt momenteel verwerkt..." -> (none)')
        ->assertSuccessful();

    expect($stuck->refresh()->isClosed())->toBeFalse()
        ->and($recent->refresh()->isClosed())->toBeTrue();
});

test('--limit caps the number of zaken read', function () {
    foreach (['l1', 'l2', 'l3'] as $uuid) {
        cliResyncZaak($this->mainZaaktype, $this->organisation, cliResyncFakeZaak(ZgwHttpFake::$baseUrl, $uuid, 'In behandeling'));
    }

    $this->artisan('zaak:resync-zgw', ['--connection' => 'main', '--all' => true, '--limit' => '2', '--dry-run' => true])
        ->expectsOutputToContain('Selected 2 zaak/zaken.')
        ->assertSuccessful();
});

test('a failing read is reported with its status only and fails the run', function () {
    Http::fake([
        ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/f1*' => Http::response(['detail' => 'Testevenement Zonnedorp'], 403),
    ]);
    $zaak = cliResyncZaak($this->mainZaaktype, $this->organisation, ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/f1');

    Artisan::call('zaak:resync-zgw', ['--public-id' => [$zaak->public_id]]);
    $output = Artisan::output();

    expect($output)->toContain('failed: HTTP 403')
        ->toContain('Read: 0, changed: 0, unchanged: 0, failed: 1.')
        ->not->toContain('Zonnedorp');

    $this->artisan('zaak:resync-zgw', ['--public-id' => [$zaak->public_id]])->assertFailed();
});

test('an unknown zaaknummer fails the run', function () {
    $this->artisan('zaak:resync-zgw', ['--public-id' => ['ZAAK-0000-404']])
        ->expectsOutputToContain('ZAAK-0000-404: no zaak with this zaaknummer.')
        ->assertFailed();
});

test('the selection options are validated before anything is read', function (array $options, string $message) {
    $this->artisan('zaak:resync-zgw', $options)
        ->expectsOutputToContain($message)
        ->assertFailed();

    Http::assertNothingSent();
})->with([
    'no selection' => [[], 'exactly one of'],
    'two selections' => [['--stuck' => true, '--public-id' => ['ZAAK-1']], 'exactly one of'],
    'open without scope' => [['--open' => true], 'need --connection or --municipality'],
    'open and all' => [['--open' => true, '--all' => true, '--connection' => 'main'], 'either --open or --all'],
    'municipality not an id' => [['--all' => true, '--municipality' => 'abc'], 'the id of a municipality'],
    'limit zero' => [['--stuck' => true, '--limit' => '0'], 'a positive number'],
]);
