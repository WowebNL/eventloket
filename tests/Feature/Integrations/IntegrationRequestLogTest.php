<?php

use App\Integrations\IntegrationRequestMatcher;
use App\Listeners\LogIntegrationRequest;
use App\Models\IntegrationRequestLog;
use App\Models\Municipality;
use App\Models\User;
use App\Models\ZgwRequestLog;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

covers(LogIntegrationRequest::class, IntegrationRequestMatcher::class);

beforeEach(function () {
    config([
        'services.locatieserver.base_url' => 'https://api.pdok.example.test/bzk/locatieserver',
        'services.kadaster.base_url' => 'https://api.pdok.example.test/kadaster',
        'services.selectielijst.base_url' => 'https://selectielijst.example.test/api/v1/',
        'openzaak.objectsapi.url' => 'https://objects.example.test/',
        'services.slack.horizon_webhook_url' => 'https://hooks.chat.example.test/services/T000/B000/sentinel-webhook-secret',
        'logging.channels.slack.url' => null,
        'maps.tiles.url' => 'https://tiles.example.test/wmts/standaard/{z}/{x}/{y}.png',
        'openzaak.url' => 'https://zgw.example.test/',
        'zgw.connections.main.urls.zaken' => 'https://zgw.example.test/zaken/api/v1/',
        'zgw.connections.main.urls.catalogi' => 'https://zgw.example.test/catalogi/api/v1/',
        'app.url' => 'https://app.example.test',
    ]);
});

it('stores every field of a call to a logged integration, without the query string or body', function () {
    Http::fake(['*' => Http::response(['response' => ['docs' => []]], 200)]);

    Http::get('https://api.pdok.example.test/bzk/locatieserver/search/v3_1/free?q=1234AB%2012&fq=type:adres', ['extra' => 'value']);

    $log = IntegrationRequestLog::sole();

    expect($log->integration)->toBe('pdok-locatieserver')
        ->and($log->method)->toBe('GET')
        ->and($log->host)->toBe('api.pdok.example.test')
        ->and($log->path)->toBe('/bzk/locatieserver/search/v3_1/free')
        ->and($log->status_code)->toBe(200)
        ->and($log->failed)->toBeFalse()
        ->and($log->connection_failed)->toBeFalse()
        ->and($log->user_id)->toBeNull()
        ->and($log->municipality_id)->toBeNull()
        ->and($log->created_at)->not->toBeNull();

    $row = json_encode(IntegrationRequestLog::query()->toBase()->first());

    expect($row)->not->toContain('1234AB')
        ->and($row)->not->toContain('fq=')
        ->and($row)->not->toContain('extra');
});

it('never stores a request body', function () {
    Http::fake(['*' => Http::response(null, 204)]);

    Http::delete('https://objects.example.test/api/v2/objects/0b7e0a4c', ['bsn' => '999990019', 'name' => 'Synthetic Person']);

    $log = IntegrationRequestLog::sole();
    $row = json_encode(IntegrationRequestLog::query()->toBase()->first());

    expect($log->integration)->toBe('objects-api')
        ->and($log->method)->toBe('DELETE')
        ->and($log->path)->toBe('/api/v2/objects/0b7e0a4c')
        ->and($row)->not->toContain('999990019')
        ->and($row)->not->toContain('Synthetic Person');
});

it('stores a failed response as failed with its status', function () {
    Http::fake(['*' => Http::response('Not found', 404)]);

    Http::get('https://selectielijst.example.test/api/v1/procestypen/abc');

    $log = IntegrationRequestLog::sole();

    expect($log->integration)->toBe('selectielijst-api')
        ->and($log->status_code)->toBe(404)
        ->and($log->failed)->toBeTrue()
        ->and($log->connection_failed)->toBeFalse();
});

it('picks the integration with the longest matching base path on a shared host', function () {
    Http::fake(['*' => Http::response([], 200)]);

    Http::get('https://api.pdok.example.test/kadaster/bestuurlijkegebieden/ogc/v1/collections/gemeentegebied/items?f=json');
    Http::get('https://api.pdok.example.test/bzk/locatieserver/search/v3_1/lookup?id=adr-1');

    expect(IntegrationRequestLog::query()->orderBy('id')->pluck('integration')->all())
        ->toBe(['kadaster-bestuurlijke-gebieden', 'pdok-locatieserver']);
});

it('stores only the host of a webhook that carries its secret in the path', function () {
    Http::fake(['*' => Http::response('ok', 200)]);

    Http::post('https://hooks.chat.example.test/services/T000/B000/sentinel-webhook-secret', ['text' => 'A job failed']);

    $log = IntegrationRequestLog::sole();
    $row = json_encode(IntegrationRequestLog::query()->toBase()->first());

    expect($log->integration)->toBe('slack')
        ->and($log->host)->toBe('hooks.chat.example.test')
        ->and($log->path)->toBeNull()
        ->and($log->status_code)->toBe(200)
        ->and($row)->not->toContain('sentinel-webhook-secret')
        ->and($row)->not->toContain('/services');
});

it('does not log ZGW traffic here, so it is not logged twice', function () {
    Http::fake(['*' => Http::response(['results' => []], 200)]);

    Http::get('https://zgw.example.test/zaken/api/v1/zaken?bsn=999990019');
    Http::get('https://zgw.example.test/catalogi/api/v1/zaaktypen');

    expect(IntegrationRequestLog::count())->toBe(0);
});

it('does not log map tiles', function () {
    Http::fake(['*' => Http::response('png', 200)]);

    Http::get('https://tiles.example.test/wmts/standaard/12/2100/1350.png');

    expect(IntegrationRequestLog::count())->toBe(0);
});

it('does not log calls outside the catalog', function () {
    Http::fake(['*' => Http::response([], 200)]);

    Http::post('https://app.example.test/oauth/token', ['client_secret' => 'x']);
    Http::get('https://unknown.example.test/anything');
    Http::get('https://api.pdok.example.test/other-service/items');

    expect(IntegrationRequestLog::count())->toBe(0);
});

it('records a call that could not connect', function () {
    Http::fake(['*' => Http::failedConnection()]);

    expect(fn () => Http::get('https://api.pdok.example.test/kadaster/bestuurlijkegebieden/ogc/v1/collections?secret=1'))
        ->toThrow(ConnectionException::class);

    $log = IntegrationRequestLog::sole();

    expect($log->integration)->toBe('kadaster-bestuurlijke-gebieden')
        ->and($log->status_code)->toBeNull()
        ->and($log->failed)->toBeTrue()
        ->and($log->connection_failed)->toBeTrue()
        ->and($log->duration_ms)->toBeNull()
        ->and($log->path)->toBe('/kadaster/bestuurlijkegebieden/ogc/v1/collections');
});

it('records the duration from the transfer statistics', function () {
    $psrRequest = new PsrRequest('GET', 'https://selectielijst.example.test/api/v1/resultaten/1');
    $response = new Response(new PsrResponse(200));
    $response->transferStats = new TransferStats($psrRequest, null, 0.2345);

    event(new ResponseReceived(new Request($psrRequest), $response));

    expect(IntegrationRequestLog::sole()->duration_ms)->toBe(235);
});

it('records the authenticated user and the municipality of the panel', function () {
    $user = User::factory()->create();
    $municipality = Municipality::factory()->create();
    $this->actingAs($user);
    Filament::setTenant($municipality);

    Http::fake(['*' => Http::response([], 200)]);
    Http::get('https://api.pdok.example.test/bzk/locatieserver/search/v3_1/free?q=x');

    $log = IntegrationRequestLog::sole();

    expect($log->user_id)->toBe($user->id)
        ->and($log->municipality_id)->toBe($municipality->id);
});

it('never breaks the request when logging fails', function () {
    Schema::drop('integration_request_logs');
    Log::spy();

    Http::fake(['*' => Http::response(['ok' => true], 200)]);

    $response = Http::get('https://api.pdok.example.test/bzk/locatieserver/search/v3_1/free?q=x');

    expect($response->status())->toBe(200)
        ->and($response->json('ok'))->toBeTrue();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'Failed to record an integration request log.');
});

it('keeps the ZGW request log untouched for a non ZGW call', function () {
    Http::fake(['*' => Http::response([], 200)]);

    Http::get('https://api.pdok.example.test/bzk/locatieserver/search/v3_1/free?q=x');

    expect(ZgwRequestLog::count())->toBe(0);
});

it('prunes rows older than the configured retention window', function () {
    config()->set('integrations.request_log_retention_days', 14);

    $row = fn (int $daysAgo) => IntegrationRequestLog::create([
        'integration' => 'pdok-locatieserver',
        'method' => 'GET',
        'host' => 'api.pdok.example.test',
        'path' => "/{$daysAgo}",
        'status_code' => 200,
        'created_at' => now()->subDays($daysAgo),
    ]);

    $row(15);
    $row(13);

    $this->artisan('integrations:prune-request-logs')->assertSuccessful();

    expect(IntegrationRequestLog::pluck('path')->all())->toBe(['/13']);
});

it('prunes with a retention window set through the environment', function () {
    // Load the config file with the variable set (or unset) in every place
    // Laravel reads the environment from, independent of the local .env.
    $configWith = function (?string $value): array {
        $name = 'INTEGRATION_LOG_RETENTION_DAYS';
        $saved = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];

        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        } else {
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }

        try {
            return require config_path('integrations.php');
        } finally {
            [$env, $server, $putenv] = $saved;
            $env === null ? Arr::forget($_ENV, $name) : $_ENV[$name] = $env;
            $server === null ? Arr::forget($_SERVER, $name) : $_SERVER[$name] = $server;
            putenv($putenv === false ? $name : "{$name}={$putenv}");
        }
    };

    expect($configWith(null)['request_log_retention_days'])->toBe(14);

    $config = $configWith('3');

    expect($config['request_log_retention_days'])->toBe(3);

    config()->set('integrations', $config);

    IntegrationRequestLog::create(['integration' => 'slack', 'method' => 'POST', 'host' => 'hooks.chat.example.test', 'status_code' => 200, 'created_at' => now()->subDays(4)]);
    IntegrationRequestLog::create(['integration' => 'slack', 'method' => 'POST', 'host' => 'hooks.chat.example.test', 'status_code' => 200, 'created_at' => now()->subDays(2)]);

    $this->artisan('integrations:prune-request-logs')->assertSuccessful();

    expect(IntegrationRequestLog::count())->toBe(1);
});

it('prunes with an ad hoc window given on the command line', function () {
    IntegrationRequestLog::create(['integration' => 'slack', 'method' => 'POST', 'host' => 'hooks.chat.example.test', 'status_code' => 200, 'created_at' => now()->subDays(6)]);

    $this->artisan('integrations:prune-request-logs', ['--days' => 5])->assertSuccessful();

    expect(IntegrationRequestLog::count())->toBe(0);
});

it('schedules the pruning daily', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'integrations:prune-request-logs'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *');
});

it('treats a secret webhook on the origin of a ZGW base as the webhook and never keeps its path', function () {
    config([
        'openzaak.url' => 'https://zgw.example.test/',
        'services.slack.horizon_webhook_url' => 'https://zgw.example.test/hooks/sentinel-webhook-secret',
    ]);

    $target = app(IntegrationRequestMatcher::class)->match('https://zgw.example.test/hooks/sentinel-webhook-secret');

    expect($target?->integration?->key)->toBe('slack')
        ->and($target->zgw)->toBeFalse()
        ->and($target->hidePath)->toBeTrue();

    Http::fake(['*' => Http::failedConnection()]);

    expect(fn () => Http::post('https://zgw.example.test/hooks/sentinel-webhook-secret', ['text' => 'x']))
        ->toThrow(ConnectionException::class);

    expect(ZgwRequestLog::count())->toBe(0)
        ->and(IntegrationRequestLog::sole()->path)->toBeNull()
        ->and(json_encode(IntegrationRequestLog::query()->toBase()->get()))->not->toContain('sentinel-webhook-secret');
});

it('keeps ZGW when an Objects API base equals a ZGW connection url', function () {
    config(['openzaak.objectsapi.url' => 'https://zgw.example.test/zaken/api/v1/']);

    expect(app(IntegrationRequestMatcher::class)->match('https://zgw.example.test/zaken/api/v1/zaken/1')?->zgw)->toBeTrue();
});

it('keeps ZGW when another logged base equals a ZGW base', function () {
    config([
        'services.kadaster.base_url' => 'https://api.pdok.example.test/kadaster/',
        'zgw.connections.main.urls.notificaties' => 'https://api.pdok.example.test/kadaster/',
    ]);

    expect(app(IntegrationRequestMatcher::class)->match('https://api.pdok.example.test/kadaster/bestuurlijkegebieden/x')?->zgw)->toBeTrue();
});

it('still logs the Objects API when only the legacy ZGW list contains its base', function () {
    $target = app(IntegrationRequestMatcher::class)->match('https://objects.example.test/api/v2/objects/1');

    expect($target?->integration?->key)->toBe('objects-api')
        ->and($target->zgw)->toBeFalse();
});

it('leaves the surrounding transaction intact when the log insert fails', function () {
    // A user that was never stored makes the insert fail on its foreign key, a
    // real database error. Without a savepoint that error would abort the
    // surrounding transaction, and the work after the call would fail with it.
    $this->actingAs(tap(User::factory()->make(), fn (User $user) => $user->id = 999999));
    Log::spy();
    Http::fake(['*' => Http::response(['ok' => true], 200)]);

    DB::transaction(function (): void {
        Municipality::factory()->create(['name' => 'Before the call']);

        expect(Http::get('https://api.pdok.example.test/bzk/locatieserver/search/v3_1/free?q=x')->ok())->toBeTrue();

        Municipality::factory()->create(['name' => 'After the call']);
    });

    expect(Municipality::query()->whereIn('name', ['Before the call', 'After the call'])->count())->toBe(2)
        ->and(IntegrationRequestLog::count())->toBe(0);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => $message === 'Failed to record an integration request log.')
        ->once();
});
