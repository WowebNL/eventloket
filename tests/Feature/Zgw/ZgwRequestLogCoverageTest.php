<?php

use App\Listeners\LogZgwConnectionFailure;
use App\Models\IntegrationRequestLog;
use App\Models\Municipality;
use App\Models\User;
use App\Models\ZgwRequestLog;
use App\Services\Notificaties\NotificatiesApi;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Fakes\ZgwHttpFake;

covers(LogZgwConnectionFailure::class, NotificatiesApi::class);

beforeEach(function () {
    config()->set('zgw.connections.main.urls.notificaties', 'https://nc.example.com/api/v1/');
});

it('logs abonnement management on the Notificaties API in the ZGW log', function () {
    Http::fake([
        'https://nc.example.com/api/v1/abonnement' => Http::sequence()
            ->push(['results' => []], 200)
            ->push(['url' => 'https://nc.example.com/api/v1/abonnement/abc'], 201),
        'https://nc.example.com/api/v1/abonnement/abc' => Http::response(null, 204),
    ]);

    $api = new NotificatiesApi('main');
    $api->abonnementen();
    $api->createAbonnement(['callbackUrl' => 'https://app.example.test/api/open-notifications/listen']);
    $api->deleteAbonnement('https://nc.example.com/api/v1/abonnement/abc');

    $rows = ZgwRequestLog::query()->orderBy('id')->get(['connection', 'method', 'resource', 'status_code']);

    expect($rows->map(fn (ZgwRequestLog $row): array => [$row->connection, $row->method, $row->resource, $row->status_code])->all())
        ->toBe([
            ['main', 'GET', '/api/v1/abonnement', 200],
            ['main', 'POST', '/api/v1/abonnement', 201],
            ['main', 'DELETE', '/api/v1/abonnement/abc', 204],
        ]);
});

it('logs the catalogus reads of the doorkomst import in the ZGW log', function () {
    Http::fake([
        ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen*' => Http::response(ZgwHttpFake::envelope([]), 200),
    ]);

    $this->artisan('app:import-doorkomst-zaaktypen --dry-run')->assertSuccessful();

    $log = ZgwRequestLog::sole();

    expect($log->connection)->toBe('main')
        ->and($log->method)->toBe('GET')
        // Query string dropped, as for every other ZGW call.
        ->and($log->resource)->toBe('/catalogi/api/v1/zaaktypen');
});

it('logs every write of the doorkomst import in the ZGW log', function () {
    Http::fake([
        ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen?*' => Http::response(ZgwHttpFake::envelope([]), 200),
        ZgwHttpFake::$baseUrl.'/*' => Http::response(['url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/00000000-0000-4000-8000-000000000001'], 201),
    ]);

    $this->artisan('app:import-doorkomst-zaaktypen');

    $sent = count(Http::recorded());
    $posts = ZgwRequestLog::query()->where('method', 'POST')->count();

    expect($sent)->toBeGreaterThan(1)
        ->and($posts)->toBeGreaterThan(0)
        ->and(ZgwRequestLog::count())->toBe($sent);
});

it('writes a ZGW log row when a ZGW API cannot be reached', function () {
    Http::fake(['*' => Http::failedConnection()]);

    expect(fn () => (new NotificatiesApi('main'))->abonnementen())
        ->toThrow(ConnectionException::class);

    $log = ZgwRequestLog::sole();

    expect($log->connection)->toBe('main')
        ->and($log->method)->toBe('GET')
        ->and($log->resource)->toBe('/api/v1/abonnement')
        ->and($log->status_code)->toBeNull()
        ->and($log->failed)->toBeTrue()
        ->and(IntegrationRequestLog::count())->toBe(0);
});

it('attributes a connection failure to the municipality connection whose base url matches best', function () {
    $municipality = Municipality::factory()->create();

    config()->set("zgw.connections.gemeente_{$municipality->id}", array_replace_recursive(config('zgw.connections.main'), [
        'urls' => ['zaken' => 'https://gemeente7.example.test/zaken/api/v1/'],
    ]));

    Http::fake(['*' => Http::failedConnection()]);

    expect(fn () => Http::get('https://gemeente7.example.test/zaken/api/v1/zaken?bsn=999990019'))
        ->toThrow(ConnectionException::class);

    $log = ZgwRequestLog::sole();

    expect($log->connection)->toBe("gemeente_{$municipality->id}")
        ->and($log->municipality_id)->toBe($municipality->id)
        ->and($log->resource)->toBe('/zaken/api/v1/zaken');
});

it('does not write a ZGW log row for a connection failure outside ZGW', function () {
    config()->set('services.selectielijst.base_url', 'https://selectielijst.example.test/api/v1/');

    Http::fake(['*' => Http::failedConnection()]);

    expect(fn () => Http::get('https://selectielijst.example.test/api/v1/resultaten'))
        ->toThrow(ConnectionException::class);
    expect(fn () => Http::get('https://unknown.example.test/x'))
        ->toThrow(ConnectionException::class);

    expect(ZgwRequestLog::count())->toBe(0)
        ->and(IntegrationRequestLog::sole()->integration)->toBe('selectielijst-api');
});

it('writes a connection failure to main when several municipality connections share the best base url', function () {
    $first = Municipality::factory()->create();
    $second = Municipality::factory()->create();

    foreach ([$first, $second] as $municipality) {
        config()->set("zgw.connections.gemeente_{$municipality->id}", array_replace_recursive(config('zgw.connections.main'), [
            'urls' => ['zaken' => 'https://shared.example.test/zaken/api/v1/'],
        ]));
    }

    Http::fake(['*' => Http::failedConnection()]);

    expect(fn () => Http::get('https://shared.example.test/zaken/api/v1/zaken/0b7e0a4c'))
        ->toThrow(ConnectionException::class);

    $log = ZgwRequestLog::sole();

    expect($log->connection)->toBe('main')
        ->and($log->municipality_id)->toBeNull();
});

it('leaves the surrounding transaction intact when the connection failure row cannot be written', function () {
    // A user that was never stored makes the insert fail on its foreign key, a
    // real database error. Without a savepoint that error would abort the
    // surrounding transaction, and the work after the call would fail with it.
    $this->actingAs(tap(User::factory()->make(), fn (User $user) => $user->id = 999999));
    Log::spy();
    Http::fake(['*' => Http::failedConnection()]);

    DB::transaction(function (): void {
        Municipality::factory()->create(['name' => 'Before the call']);

        try {
            (new NotificatiesApi('main'))->abonnementen();
        } catch (ConnectionException) {
            // The failure itself is what this test produces.
        }

        Municipality::factory()->create(['name' => 'After the call']);
    });

    expect(Municipality::query()->whereIn('name', ['Before the call', 'After the call'])->count())->toBe(2)
        ->and(ZgwRequestLog::count())->toBe(0);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => $message === 'Failed to record a ZGW connection failure.')
        ->once();
});
