<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Exceptions\ResultaatConflictException;
use App\Jobs\Zaak\AddFinalStatusZGW;
use App\Jobs\Zaak\AddResultaatZGW;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Users\MunicipalityUser;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\ValueObjects\FinishZaakObject;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\ZgwHttpFake;
use Woweb\Zgw\Exceptions\ValidationException;

/**
 * The jobs that close a zaak ask the zaaksysteem first what is already there,
 * so a second chain for the same zaak, or a zaak that was closed in the
 * zaaksysteem itself, does not end in a refused write and three retries.
 */
const FINISH_REQUESTED_TYPE = 'https://zgw.example.com/catalogi/api/v1/resultaattypen/1';
const FINISH_OTHER_TYPE = 'https://zgw.example.com/catalogi/api/v1/resultaattypen/2';
const FINISH_EIND_STATUSTYPE = 'https://zgw.example.com/catalogi/api/v1/statustypen/3';
const FINISH_OPEN_STATUSTYPE = 'https://zgw.example.com/catalogi/api/v1/statustypen/2';

/**
 * A zaaksysteem whose answers the test sets per field. `resultaattype` is the
 * type of the resultaat the zaak has (null for none), `expand` whether the
 * zaak read expands its resultaat and status, `einddatum` and `statustype`
 * describe the current status. `resultaatAfterPost` is the resultaattype the
 * zaak has once a POST of a resultaat was answered (a race), and
 * `resultaatPost` and `statusPost` are the answers to those writes.
 */
function fakeClosingZaaksysteem(object $zgw): void
{
    Http::fake(function (Request $request) use ($zgw) {
        $base = ZgwHttpFake::$baseUrl;
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($path === '/zaken/api/v1/zaken/1' && $request->method() === 'GET') {
            $resultaatUrl = $zgw->resultaattype !== null ? $base.'/zaken/api/v1/resultaten/1' : null;
            $expand = [];

            if ($zgw->expand) {
                $expand['status'] = ['url' => $base.'/zaken/api/v1/statussen/1', 'statustype' => $zgw->statustype];

                if ($zgw->resultaattype !== null) {
                    $expand['resultaat'] = [
                        'url' => $resultaatUrl,
                        'resultaattype' => $zgw->resultaattype,
                        '_expand' => ['resultaattype' => ['url' => $zgw->resultaattype, 'omschrijving' => $zgw->omschrijvingen[$zgw->resultaattype] ?? 'Onbekend']],
                    ];
                }
            }

            return Http::response([
                'url' => $base.'/zaken/api/v1/zaken/1',
                'identificatie' => 'ZAAK-TEST-1',
                'omschrijving' => 'Testzaak',
                'zaaktype' => $base.'/catalogi/api/v1/zaaktypen/1',
                'status' => $base.'/zaken/api/v1/statussen/1',
                'startdatum' => '2026-01-01',
                'registratiedatum' => '2026-01-01',
                'einddatum' => $zgw->einddatum,
                'resultaat' => $resultaatUrl,
                'bronorganisatie' => '123456789',
                '_expand' => $expand,
            ], 200);
        }

        if ($path === '/zaken/api/v1/resultaten/1' && $request->method() === 'GET') {
            return Http::response(['url' => $base.'/zaken/api/v1/resultaten/1', 'resultaattype' => $zgw->resultaattype], 200);
        }

        if ($path === '/zaken/api/v1/statussen/1' && $request->method() === 'GET') {
            return Http::response(['url' => $base.'/zaken/api/v1/statussen/1', 'statustype' => $zgw->statustype], 200);
        }

        if ($path === '/zaken/api/v1/resultaten' && $request->method() === 'POST') {
            if ($zgw->resultaatAfterPost !== null) {
                $zgw->resultaattype = $zgw->resultaatAfterPost;
            }

            return $zgw->resultaatPost;
        }

        if ($path === '/zaken/api/v1/statussen' && $request->method() === 'POST') {
            return $zgw->statusPost;
        }

        if (str_starts_with($path, '/catalogi/api/v1/resultaattypen/')) {
            $url = $base.$path;

            return Http::response(['url' => $url, 'omschrijving' => $zgw->omschrijvingen[$url] ?? 'Onbekend'], 200);
        }

        if ($path === '/catalogi/api/v1/statustypen') {
            return Http::response(ZgwHttpFake::envelope([
                ['url' => FINISH_OPEN_STATUSTYPE, 'zaaktype' => $base.'/catalogi/api/v1/zaaktypen/1', 'omschrijving' => 'In behandeling', 'volgnummer' => 2, 'isEindstatus' => false],
                ['url' => FINISH_EIND_STATUSTYPE, 'zaaktype' => $base.'/catalogi/api/v1/zaaktypen/1', 'omschrijving' => 'Afgehandeld', 'volgnummer' => 3, 'isEindstatus' => true],
            ]), 200);
        }

        return Http::response([], 200);
    });
}

function finishResultaatPostsSent(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/zaken/api/v1/resultaten'))->count();
}

function finishStatusPostsSent(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/zaken/api/v1/statussen'))->count();
}

function uniqueResultaatRefusal(string $name): Response|PromiseInterface
{
    return Http::response([
        'type' => 'https://example.com/ref/fouten/ValidationError/',
        'code' => 'invalid',
        'title' => 'Invalid input.',
        'status' => 400,
        'invalidParams' => [['name' => $name, 'code' => 'unique', 'reason' => 'A resultaat for this zaak already exists.']],
    ], 400);
}

beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');

    $municipality = Municipality::factory()->create();
    $zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $municipality->id,
        'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
    ]);

    $this->zaak = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => Organisation::factory()->create()->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->user = MunicipalityUser::query()->findOrFail($reviewer->id);

    $this->zgw = (object) [
        'resultaattype' => null,
        'expand' => true,
        'einddatum' => null,
        'statustype' => FINISH_OPEN_STATUSTYPE,
        'resultaatAfterPost' => null,
        'resultaatPost' => Http::response(['url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/resultaten/9'], 201),
        'statusPost' => Http::response(['url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/statussen/9'], 201),
        'omschrijvingen' => [
            FINISH_REQUESTED_TYPE => 'Verleend',
            FINISH_OTHER_TYPE => 'Ingetrokken',
        ],
    ];

    fakeClosingZaaksysteem($this->zgw);
});

function finishObject(Zaak $zaak, MunicipalityUser $user, string $resultaattype = FINISH_REQUESTED_TYPE): FinishZaakObject
{
    return new FinishZaakObject(
        zaak: $zaak,
        user: $user,
        resultaattype: $resultaattype,
        message_title: 'Afgerond',
        message_content: 'De aanvraag is afgerond.',
        besluittype: null,
        datum_besluit: null,
    );
}

function runFinishJob(AddResultaatZGW|AddFinalStatusZGW $job): AddResultaatZGW|AddFinalStatusZGW
{
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

describe('recording the resultaat', function () {
    it('records the resultaat of a zaak that has none', function () {
        $job = runFinishJob(new AddResultaatZGW(finishObject($this->zaak, $this->user)));

        expect(finishResultaatPostsSent())->toBe(1);
        $job->assertNotFailed();
    });

    it('does not record a resultaat the zaak already has', function (string $existing) {
        $this->zgw->resultaattype = $existing;

        $job = runFinishJob(new AddResultaatZGW(finishObject($this->zaak, $this->user)));

        expect(finishResultaatPostsSent())->toBe(0);
        $job->assertNotFailed();
    })->with([
        'the same url' => FINISH_REQUESTED_TYPE,
        'another case in the host and a trailing slash' => 'https://ZGW.example.com/catalogi/api/v1/resultaattypen/1/',
    ]);

    it('reads the resultaat on its own when the zaaksysteem does not expand it', function () {
        $this->zgw->expand = false;
        $this->zgw->resultaattype = FINISH_REQUESTED_TYPE;

        $job = runFinishJob(new AddResultaatZGW(finishObject($this->zaak, $this->user)));

        expect(finishResultaatPostsSent())->toBe(0);
        $job->assertNotFailed();
    });

    it('fails without retrying when the zaak has a resultaat of another type', function () {
        Exceptions::fake();
        $this->zgw->resultaattype = FINISH_OTHER_TYPE;

        $job = runFinishJob(new AddResultaatZGW(finishObject($this->zaak, $this->user)));

        expect(finishResultaatPostsSent())->toBe(0);
        $job->assertFailedWith(ResultaatConflictException::class);
        Exceptions::assertReported(fn (ResultaatConflictException $e): bool => str_contains($e->getMessage(), '"Ingetrokken"')
            && str_contains($e->getMessage(), '"Verleend"'));
    });

    it('goes on when another chain recorded the same resultaat between the read and the write', function (string $name) {
        $this->zgw->resultaatPost = uniqueResultaatRefusal($name);
        $this->zgw->resultaatAfterPost = FINISH_REQUESTED_TYPE;

        $job = runFinishJob(new AddResultaatZGW(finishObject($this->zaak, $this->user)));

        expect(finishResultaatPostsSent())->toBe(1);
        $job->assertNotFailed();
    })->with(['field error' => 'zaak', 'non-field error' => 'nonFieldErrors']);

    it('fails without retrying when another chain recorded another resultaat in between', function () {
        Exceptions::fake();
        $this->zgw->resultaatPost = uniqueResultaatRefusal('zaak');
        $this->zgw->resultaatAfterPost = FINISH_OTHER_TYPE;

        $job = runFinishJob(new AddResultaatZGW(finishObject($this->zaak, $this->user)));

        $job->assertFailedWith(ResultaatConflictException::class);
    });

    it('fails without retrying on any other refusal of the resultaat', function () {
        Exceptions::fake();
        $this->zgw->resultaatPost = Http::response([
            'code' => 'invalid',
            'title' => 'Invalid input.',
            'status' => 400,
            'invalidParams' => [['name' => 'resultaattype', 'code' => 'invalid', 'reason' => 'Not allowed.']],
        ], 400);

        $job = runFinishJob(new AddResultaatZGW(finishObject($this->zaak, $this->user)));

        expect(finishResultaatPostsSent())->toBe(1);
        $job->assertFailedWith(ValidationException::class);
        Exceptions::assertReported(ValidationException::class);
    });

    it('leaves a server error to the retries', function () {
        $this->zgw->resultaatPost = Http::response([
            'code' => 'error',
            'status' => 503,
            'invalidParams' => [],
        ], 503);

        $job = new AddResultaatZGW(finishObject($this->zaak, $this->user));
        $job->withFakeQueueInteractions();

        expect(fn () => app()->call([$job, 'handle']))->toThrow(ValidationException::class);
        $job->assertNotFailed();
    });
});

describe('setting the final status', function () {
    it('sets the final status of a zaak that does not have it', function () {
        $this->zgw->resultaattype = FINISH_REQUESTED_TYPE;

        runFinishJob(new AddFinalStatusZGW(finishObject($this->zaak, $this->user)))->assertNotFailed();

        expect(finishStatusPostsSent())->toBe(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/zaken/api/v1/statussen')
            && $request->data()['statustype'] === FINISH_EIND_STATUSTYPE);
    });

    it('does not set a second final status', function (?string $einddatum, string $statustype, bool $expand) {
        $this->zgw->resultaattype = FINISH_REQUESTED_TYPE;
        $this->zgw->einddatum = $einddatum;
        $this->zgw->statustype = $statustype;
        $this->zgw->expand = $expand;

        runFinishJob(new AddFinalStatusZGW(finishObject($this->zaak, $this->user)))->assertNotFailed();

        expect(finishStatusPostsSent())->toBe(0);
    })->with([
        'the zaak has an einddatum' => ['2026-12-14', FINISH_EIND_STATUSTYPE, true],
        'the current status is the final one' => [null, FINISH_EIND_STATUSTYPE, true],
        'the final status read on its own' => [null, FINISH_EIND_STATUSTYPE, false],
    ]);
});

describe('the chain', function () {
    it('runs on to the final status and the steps after it when the resultaat is already there', function () {
        $this->zgw->resultaattype = FINISH_REQUESTED_TYPE;
        $finishZaakObject = finishObject($this->zaak, $this->user);
        cache()->forget('finish-chain-test-done');

        Bus::chain([
            new AddResultaatZGW($finishZaakObject),
            new AddFinalStatusZGW($finishZaakObject),
            fn () => cache()->forever('finish-chain-test-done', true),
        ])->dispatch();

        expect(finishResultaatPostsSent())->toBe(0)
            ->and(finishStatusPostsSent())->toBe(1)
            ->and(cache()->get('finish-chain-test-done'))->toBeTrue();
    });

    it('stops before the final status and the steps after it on a resultaat of another type', function () {
        Exceptions::fake();
        $this->zgw->resultaattype = FINISH_OTHER_TYPE;
        $finishZaakObject = finishObject($this->zaak, $this->user);
        cache()->forget('finish-chain-test-done');

        Bus::chain([
            new AddResultaatZGW($finishZaakObject),
            new AddFinalStatusZGW($finishZaakObject),
            fn () => cache()->forever('finish-chain-test-done', true),
        ])->dispatch();

        expect(finishResultaatPostsSent())->toBe(0)
            ->and(finishStatusPostsSent())->toBe(0)
            ->and(cache()->get('finish-chain-test-done'))->toBeNull();
    });
});
