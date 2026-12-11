<?php

use App\Integrations\ApiVersion;
use App\Integrations\IntegrationCatalog;
use App\Integrations\IntegrationHealth;
use App\Integrations\IntegrationRequestMatcher;
use App\Integrations\IntegrationStatus;
use App\Integrations\IntegrationStatusReader;
use App\Integrations\ObservedVersions;
use App\Listeners\RecordZgwApiVersion;
use App\Models\IntegrationRequestLog;
use App\Models\MunicipalityZgwConnection;
use App\Models\ZgwApiVersion;
use App\Models\ZgwRequestLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Woweb\Zgw\Facades\Zgw;

covers(
    RecordZgwApiVersion::class,
    ApiVersion::class,
    IntegrationStatus::class,
    IntegrationStatusReader::class,
    ObservedVersions::class,
);

beforeEach(function () {
    Cache::flush();
});

function statusZakenUrl(): string
{
    return rtrim((string) config('zgw.connections.main.urls.zaken'), '/').'/zaken';
}

/**
 * @param  array<string, mixed>  $attributes
 */
function statusZgwRow(array $attributes): ZgwRequestLog
{
    return ZgwRequestLog::create($attributes + [
        'connection' => 'main',
        'method' => 'GET',
        'resource' => '/zaken/api/v1/zaken',
        'status_code' => 200,
        'failed' => false,
        'created_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function statusIntegrationRow(array $attributes): IntegrationRequestLog
{
    return IntegrationRequestLog::create($attributes + [
        'integration' => 'selectielijst-api',
        'method' => 'GET',
        'host' => 'selectielijst.example.test',
        'path' => '/api/v1/',
        'status_code' => 200,
        'failed' => false,
        'connection_failed' => false,
        'created_at' => now(),
    ]);
}

describe('recording the API version', function () {
    it('records the API-version header of a response through the ZGW client', function () {
        Http::fake([statusZakenUrl().'*' => Http::response(['results' => []], 200, ['API-version' => '1.5.1'])]);

        Zgw::connection('main')->request()->get(statusZakenUrl());

        $row = ZgwApiVersion::sole();

        expect($row->connection)->toBe('main')
            ->and($row->api)->toBe('zaken')
            ->and($row->version)->toBe('1.5.1')
            ->and($row->observed_at)->not->toBeNull();
    });

    it('reads the header case-insensitively and also from an error response', function () {
        Http::fake([statusZakenUrl().'*' => Http::response(['detail' => 'nope'], 404, ['api-version' => '1.6.0'])]);

        Zgw::connection('main')->request()->get(statusZakenUrl());

        expect(ZgwApiVersion::sole()->version)->toBe('1.6.0');
    });

    it('records nothing when the header is missing', function () {
        Http::fake([statusZakenUrl().'*' => Http::response(['results' => []], 200)]);

        Zgw::connection('main')->request()->get(statusZakenUrl());

        expect(ZgwApiVersion::count())->toBe(0);
    });

    it('records nothing for a value that is not a version number', function (string $value) {
        Http::fake([statusZakenUrl().'*' => Http::response([], 200, ['API-version' => $value])]);

        Zgw::connection('main')->request()->get(statusZakenUrl());

        expect(ZgwApiVersion::count())->toBe(0);
    })->with(['latest', '1', '1.5.1-beta', str_repeat('1', 40).'.0', '<script>']);

    it('records nothing for an integration outside ZGW', function () {
        config(['services.selectielijst.base_url' => 'https://selectielijst.example.test/api/v1/']);
        Http::fake(['*' => Http::response([], 200, ['API-version' => '1.0.0'])]);

        Http::get('https://selectielijst.example.test/api/v1/procestypen');

        expect(ZgwApiVersion::count())->toBe(0);
    });

    it('assigns the version to the API whose base URL matches', function () {
        $url = rtrim((string) config('zgw.connections.main.urls.catalogi'), '/').'/zaaktypen';
        Http::fake(['*' => Http::response([], 200, ['API-version' => '1.3.1'])]);

        Http::get($url);

        expect(ZgwApiVersion::sole()->only(['connection', 'api', 'version']))
            ->toBe(['connection' => 'main', 'api' => 'catalogi', 'version' => '1.3.1']);
    });

    it('records the version for a municipality connection on its own host', function () {
        $connection = MunicipalityZgwConnection::factory()->create([
            'zaken_url' => 'https://own.example.test/zaken/api/v1/',
        ]);
        $name = "gemeente_{$connection->municipality_id}";
        config(["zgw.connections.{$name}" => $connection->buildConfig()]);
        Http::fake(['*' => Http::response([], 200, ['API-version' => '1.6.0'])]);

        Http::get('https://own.example.test/zaken/api/v1/zaken');

        expect(ZgwApiVersion::sole()->only(['connection', 'api', 'version']))
            ->toBe(['connection' => $name, 'api' => 'zaken', 'version' => '1.6.0']);
    });

    it('records the version for every connection on the same base URL', function () {
        $connection = MunicipalityZgwConnection::factory()->create(['zaken_url' => null]);
        $name = "gemeente_{$connection->municipality_id}";
        config(["zgw.connections.{$name}" => $connection->buildConfig()]);
        Http::fake(['*' => Http::response([], 200, ['API-version' => '1.5.1'])]);

        Http::get(statusZakenUrl());

        expect(ZgwApiVersion::query()->where('api', 'zaken')->orderBy('connection')->pluck('connection')->all())
            ->toEqualCanonicalizing(['main', $name]);
    });

    it('writes the same observation once per interval and a new version at once', function () {
        Http::fake(['*' => Http::sequence()
            ->push([], 200, ['API-version' => '1.5.1'])
            ->push([], 200, ['API-version' => '1.5.1'])
            ->push([], 200, ['API-version' => '1.5.2'])]);

        $this->travelTo(now()->setTime(10, 0));
        Http::get(statusZakenUrl());
        $first = ZgwApiVersion::sole()->observed_at;

        $this->travel(5)->minutes();
        Http::get(statusZakenUrl());
        expect(ZgwApiVersion::sole()->observed_at->equalTo($first))->toBeTrue();

        Http::get(statusZakenUrl());
        $row = ZgwApiVersion::sole();
        expect($row->version)->toBe('1.5.2')
            ->and($row->observed_at->greaterThan($first))->toBeTrue();
    });

    it('never breaks the request when recording fails', function () {
        Schema::drop('zgw_api_versions');
        Log::spy();
        Http::fake(['*' => Http::response(['ok' => true], 200, ['API-version' => '1.5.1'])]);

        $response = Http::get(statusZakenUrl());

        expect($response->json('ok'))->toBeTrue();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'Failed to record a ZGW API version.')->once();
    });
});

describe('comparing versions', function () {
    it('warns only on a different major or minor version', function (?string $expected, ?string $observed, bool $differs) {
        expect(ApiVersion::differs($expected, $observed))->toBe($differs);
    })->with([
        'same' => ['1.5.1', '1.5.1', false],
        'other patch' => ['1.5.1', '1.5.3', false],
        'notificaties patch above the catalog' => ['1.0.0', '1.0.1', false],
        'notificaties minor above the catalog' => ['1.0.0', '1.1.0', true],
        'two-part observed' => ['1.5.1', '1.5', false],
        'other minor' => ['1.5.1', '1.6.0', true],
        'other major' => ['1.5.1', '2.5.1', true],
        'v prefix' => ['v1', '1.0', false],
        'no expected' => [null, '1.6.0', false],
        'no observed' => ['1.5.1', null, false],
        'not a version' => ['1.5.1', 'latest', false],
    ]);

    it('compares the observed version per connection with the release of that connection', function () {
        config(['zgw.connections.main.version' => '1.5']);
        $own = MunicipalityZgwConnection::factory()->create(['version' => '1.6']);
        $ownName = "gemeente_{$own->municipality_id}";

        ZgwApiVersion::create(['connection' => 'main', 'api' => 'zaken', 'version' => '1.6.0', 'observed_at' => now()]);
        ZgwApiVersion::create(['connection' => $ownName, 'api' => 'zaken', 'version' => '1.6.0', 'observed_at' => now()]);

        $versions = app(ObservedVersions::class)->forIntegration(app(IntegrationCatalog::class)->get('zgw-zaken'));

        expect($versions['main'])->toMatchArray(['expected' => '1.5.1', 'observed' => '1.6.0', 'differs' => true])
            ->and($versions[$ownName])->toMatchArray(['expected' => '1.6.0', 'observed' => '1.6.0', 'differs' => false])
            ->and(array_key_first($versions))->toBe('main');
    });

    it('has no observed versions for an integration outside ZGW', function () {
        expect(app(ObservedVersions::class)->forIntegration(app(IntegrationCatalog::class)->get('slack')))->toBe([]);
    });
});

describe('reading the status', function () {
    it('counts requests and failures over the last 24 hours from the integration log', function () {
        $this->travelTo(now()->setTime(12, 0));
        $integration = app(IntegrationCatalog::class)->get('selectielijst-api');

        statusIntegrationRow(['created_at' => now()->subHours(2)]);
        statusIntegrationRow(['created_at' => now()->subHour()]);
        statusIntegrationRow(['created_at' => now()->subMinutes(30), 'status_code' => 503, 'failed' => true]);
        statusIntegrationRow(['created_at' => now()->subMinutes(10), 'status_code' => null, 'failed' => true, 'connection_failed' => true]);
        // Outside the window: not counted, but still the last success when it is the latest.
        statusIntegrationRow(['created_at' => now()->subHours(30), 'status_code' => 500, 'failed' => true]);
        // Another integration: not counted.
        statusIntegrationRow(['integration' => 'objects-api', 'status_code' => 500, 'failed' => true]);

        $status = app(IntegrationStatusReader::class)->status($integration);

        expect($status->requests)->toBe(4)
            ->and($status->failures)->toBe(2)
            ->and($status->errorRate())->toBe(50.0)
            ->and($status->health())->toBe(IntegrationHealth::Degraded)
            ->and($status->lastSuccessAt?->equalTo(now()->subHour()))->toBeTrue();
    });

    it('reports no traffic when the window is empty and keeps the last success', function () {
        $this->travelTo(now()->setTime(12, 0));
        statusIntegrationRow(['created_at' => now()->subDays(3)]);

        $status = app(IntegrationStatusReader::class)->status(app(IntegrationCatalog::class)->get('selectielijst-api'));

        expect($status->health())->toBe(IntegrationHealth::NoTraffic)
            ->and($status->errorRate())->toBeNull()
            ->and($status->lastSuccessAt?->equalTo(now()->subDays(3)))->toBeTrue()
            ->and($status->summary())->toContain('laatst geslaagd');
    });

    it('reports no traffic and no success for an integration that was never called', function () {
        $status = app(IntegrationStatusReader::class)->status(app(IntegrationCatalog::class)->get('objects-api'));

        expect($status->health())->toBe(IntegrationHealth::NoTraffic)
            ->and($status->lastSuccessAt)->toBeNull()
            ->and($status->summary())->toBe('geen geslaagde aanvraag in de afgelopen 30 dagen');
    });

    it('only looks back 30 days for the last successful request', function () {
        $this->travelTo(now()->setTime(12, 0));
        statusIntegrationRow(['created_at' => now()->subDays(31)]);
        statusIntegrationRow(['created_at' => now()->subHour(), 'status_code' => 503, 'failed' => true]);

        $reader = app(IntegrationStatusReader::class);
        $integration = app(IntegrationCatalog::class)->get('selectielijst-api');

        expect($reader->status($integration)->lastSuccessAt)->toBeNull()
            ->and($reader->status($integration)->summary())->toContain('geen geslaagde aanvraag in de afgelopen 30 dagen');

        statusIntegrationRow(['created_at' => now()->subDays(29)]);

        expect($reader->status($integration)->lastSuccessAt?->equalTo(now()->subDays(29)))->toBeTrue();
    });

    it('does not count a 404 or another domain 4xx as a failure', function (string $log) {
        $row = $log === 'zgw' ? 'statusZgwRow' : 'statusIntegrationRow';
        $integration = app(IntegrationCatalog::class)->get($log === 'zgw' ? 'zgw-zaken' : 'selectielijst-api');

        $row(['status_code' => 200, 'failed' => false]);
        $row(['status_code' => 404, 'failed' => true]);
        $row(['status_code' => 409, 'failed' => true]);
        $row(['status_code' => 422, 'failed' => true]);

        $status = app(IntegrationStatusReader::class)->status($integration);

        expect($status->requests)->toBe(4)
            ->and($status->failures)->toBe(0)
            ->and($status->otherClientErrors)->toBe(3)
            ->and($status->health())->toBe(IntegrationHealth::Healthy);
    })->with(['zgw', 'integration']);

    it('counts 401, 403, 429 and 5xx as failures', function (string $log) {
        $row = $log === 'zgw' ? 'statusZgwRow' : 'statusIntegrationRow';
        $integration = app(IntegrationCatalog::class)->get($log === 'zgw' ? 'zgw-zaken' : 'selectielijst-api');

        foreach ([401, 403, 429, 500, 502] as $code) {
            $row(['status_code' => $code, 'failed' => true]);
        }

        $status = app(IntegrationStatusReader::class)->status($integration);

        expect($status->failures)->toBe(5)
            ->and($status->otherClientErrors)->toBe(0)
            ->and($status->health())->toBe(IntegrationHealth::Failing);
    })->with(['zgw', 'integration']);

    it('marks degraded from a 5% failure share, and healthy just below it', function (string $log, int $successes, IntegrationHealth $health) {
        $row = $log === 'zgw' ? 'statusZgwRow' : 'statusIntegrationRow';
        $integration = app(IntegrationCatalog::class)->get($log === 'zgw' ? 'zgw-zaken' : 'selectielijst-api');

        $row(['status_code' => 503, 'failed' => true]);
        foreach (range(1, $successes) as $i) {
            $row(['status_code' => 200, 'failed' => false]);
        }

        $status = app(IntegrationStatusReader::class)->status($integration);

        expect($status->failures)->toBe(1)
            ->and($status->health())->toBe($health);
    })->with([
        'zgw 1 of 20 is 5%' => ['zgw', 19, IntegrationHealth::Degraded],
        'zgw 1 of 21 is 4.8%' => ['zgw', 20, IntegrationHealth::Healthy],
        'integration 1 of 20 is 5%' => ['integration', 19, IntegrationHealth::Degraded],
        'integration 1 of 21 is 4.8%' => ['integration', 20, IntegrationHealth::Healthy],
    ]);

    it('takes the threshold from config', function () {
        config(['integrations.status_degraded_percentage' => 50]);

        expect((new IntegrationStatus(logged: true, requests: 3, failures: 1))->health())->toBe(IntegrationHealth::Healthy)
            ->and((new IntegrationStatus(logged: true, requests: 2, failures: 1))->health())->toBe(IntegrationHealth::Degraded);
    });

    it('marks degraded on a single connection failure, also below the threshold', function (string $log) {
        $row = $log === 'zgw' ? 'statusZgwRow' : 'statusIntegrationRow';
        $integration = app(IntegrationCatalog::class)->get($log === 'zgw' ? 'zgw-zaken' : 'selectielijst-api');

        $row(['status_code' => null, 'failed' => true] + ($log === 'zgw' ? [] : ['connection_failed' => true]));
        foreach (range(1, 40) as $i) {
            $row(['status_code' => 200, 'failed' => false]);
        }

        $status = app(IntegrationStatusReader::class)->status($integration);

        expect($status->connectionFailures)->toBe(1)
            ->and($status->failures)->toBe(1)
            ->and($status->health())->toBe(IntegrationHealth::Degraded);
    })->with(['zgw', 'integration']);

    it('reports healthy and failing', function () {
        statusIntegrationRow([]);
        statusIntegrationRow(['integration' => 'objects-api', 'status_code' => 500, 'failed' => true]);

        $reader = app(IntegrationStatusReader::class);
        $catalog = app(IntegrationCatalog::class);

        expect($reader->status($catalog->get('selectielijst-api'))->health())->toBe(IntegrationHealth::Healthy)
            ->and($reader->status($catalog->get('objects-api'))->health())->toBe(IntegrationHealth::Failing)
            ->and($reader->status($catalog->get('objects-api'))->errorRate())->toBe(100.0);
    });

    it('reports integrations without a log as not logged', function (string $key) {
        $status = app(IntegrationStatusReader::class)->status(app(IntegrationCatalog::class)->get($key));

        expect($status->health())->toBe(IntegrationHealth::NotLogged)
            ->and($status->summary())->toBeNull();
    })->with(['mail', 'sentry', 'brt-achtergrondkaart']);

    it('reads a ZGW API from the ZGW log by connection and base path', function () {
        $integration = app(IntegrationCatalog::class)->get('zgw-zaken');

        statusZgwRow(['resource' => '/zaken/api/v1/zaken']);
        statusZgwRow(['resource' => '/zaken/api/v1/zaken/1', 'status_code' => 500, 'failed' => true]);
        // Another API, the incoming webhook, a look-alike path and an unknown connection.
        statusZgwRow(['resource' => '/catalogi/api/v1/zaaktypen', 'status_code' => 500, 'failed' => true]);
        statusZgwRow(['method' => 'NOTIFY', 'resource' => '/zaken/api/v1/zaken', 'status_code' => 401, 'failed' => true]);
        statusZgwRow(['resource' => '/zaken/api/v1x/zaken', 'status_code' => 500, 'failed' => true]);
        statusZgwRow(['connection' => 'gemeente_999999', 'status_code' => 500, 'failed' => true]);

        $status = app(IntegrationStatusReader::class)->status($integration);

        expect($status->requests)->toBe(2)
            ->and($status->failures)->toBe(1);
    });

    it('reads a ZGW API per municipality connection on its own base path', function () {
        $connection = MunicipalityZgwConnection::factory()->create([
            'zaken_url' => 'https://own.example.test/eigen/zaken/api/v1/',
        ]);
        $name = "gemeente_{$connection->municipality_id}";
        $integration = app(IntegrationCatalog::class)->get('zgw-zaken');

        statusZgwRow(['connection' => $name, 'resource' => '/eigen/zaken/api/v1/zaken', 'status_code' => 502, 'failed' => true]);
        statusZgwRow(['connection' => $name, 'resource' => '/zaken/api/v1/zaken']);
        statusZgwRow(['resource' => '/zaken/api/v1/zaken']);

        $reader = app(IntegrationStatusReader::class);
        $own = $reader->zgwConnectionStatus($integration, $name);
        $all = $reader->status($integration);

        expect($own->requests)->toBe(1)
            ->and($own->health())->toBe(IntegrationHealth::Failing)
            ->and($all->requests)->toBe(2)
            ->and($all->failures)->toBe(1);
    });

    it('treats a LIKE wildcard in a base path literally', function () {
        config(['zgw.connections.main.urls.zaken' => 'https://zgw.example.com/za_en/api/v1/']);

        statusZgwRow(['resource' => '/zaXen/api/v1/zaken']);

        expect(app(IntegrationStatusReader::class)->status(app(IntegrationCatalog::class)->get('zgw-zaken'))->requests)->toBe(0);
    });

    it('reads the incoming webhook from the notification rows of the ZGW log', function () {
        statusZgwRow(['method' => 'NOTIFY', 'resource' => '/api/open-notifications/listen', 'status_code' => 204]);
        statusZgwRow(['method' => 'NOTIFY', 'resource' => '/api/open-notifications/listen', 'status_code' => 401, 'failed' => true]);
        statusZgwRow([]);

        $status = app(IntegrationStatusReader::class)->status(app(IntegrationCatalog::class)->get('zgw-notificaties-webhook'));

        expect($status->requests)->toBe(2)
            ->and($status->failures)->toBe(1);
    });
});

it('places a URL under a base on a segment boundary only', function () {
    expect(IntegrationRequestMatcher::depthUnder('https://a.example.test/zaken/api/v1/', 'https://a.example.test/zaken/api/v1/zaken'))->toBe(strlen('/zaken/api/v1'))
        ->and(IntegrationRequestMatcher::depthUnder('https://a.example.test/zaken/api/v1/', 'https://a.example.test/zaken/api/v1x'))->toBeNull()
        ->and(IntegrationRequestMatcher::depthUnder('https://a.example.test/zaken/api/v1/', 'https://b.example.test/zaken/api/v1/zaken'))->toBeNull()
        ->and(IntegrationRequestMatcher::depthUnder('https://a.example.test/', 'http://a.example.test/x'))->toBeNull();
});
