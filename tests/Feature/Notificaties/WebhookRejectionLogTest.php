<?php

use App\Http\Middleware\LogOpenNotificationRejection;
use App\Models\ZgwRequestLog;
use App\Services\Notificaties\WebhookRejectionLog;
use App\Services\Notificaties\WebhookTokenIssuer;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Client;

covers(WebhookRejectionLog::class, LogOpenNotificationRejection::class);

beforeEach(function () {
    Config::set('openzaak.url', 'https://example.com/');
    Queue::fake();
});

function rejectedWebhookToken(array $scopes): string
{
    $client = Client::factory()->asClientCredentials()->create([
        'secret' => '12345678',
        'scopes' => $scopes,
    ]);

    return (string) test()->postJson(route('passport.token'), [
        'grant_type' => 'client_credentials',
        'client_id' => $client->id,
        'client_secret' => '12345678',
        'scope' => WebhookTokenIssuer::SCOPE,
    ])->json('access_token');
}

/**
 * @return array<string, string>
 */
function rejectedWebhookPayload(string $hoofdObject = 'https://example.com/zaken/api/v1/zaken/1'): array
{
    return [
        'actie' => 'create',
        'kanaal' => 'zaken',
        'resource' => 'zaak',
        'hoofdObject' => $hoofdObject,
        'resourceUrl' => 'https://example.com/zaken/api/v1/zaken/1?bsn=999990019',
        'aanmaakdatum' => now()->toIso8601String(),
    ];
}

/**
 * @return list<array{0: string, 1: string, 2: int, 3: bool}>
 */
function rejectedWebhookLogRows(): array
{
    return ZgwRequestLog::query()->orderBy('id')->get()
        ->map(fn (ZgwRequestLog $row): array => [$row->method, $row->resource, $row->status_code, $row->failed])
        ->all();
}

it('logs a call without a valid token as a refused notification', function () {
    $this->postJson(route('api.open-notifications.listen'), rejectedWebhookPayload())->assertStatus(401);

    $log = ZgwRequestLog::sole();

    expect(rejectedWebhookLogRows())->toBe([['NOTIFY', '/api/open-notifications/listen', 401, true]])
        ->and($log->connection)->toBe('main')
        ->and($log->user_id)->toBeNull();
});

it('logs a call with a token that lacks the scope as a refused notification', function () {
    $token = rejectedWebhookToken(['api:access']);

    $this->postJson(route('api.open-notifications.listen'), rejectedWebhookPayload(), ['Authorization' => "Bearer {$token}"])
        ->assertStatus(403);

    expect(rejectedWebhookLogRows())->toBe([['NOTIFY', '/api/open-notifications/listen', 403, true]]);
});

it('logs a notification that fails validation without anything from its payload', function () {
    $token = rejectedWebhookToken([WebhookTokenIssuer::SCOPE]);

    $this->postJson(route('api.open-notifications.listen'), rejectedWebhookPayload('http://169.254.169.254/latest/meta-data/'), ['Authorization' => "Bearer {$token}"])
        ->assertStatus(422);

    $row = json_encode(ZgwRequestLog::query()->toBase()->get());

    expect(rejectedWebhookLogRows())->toBe([['NOTIFY', '/api/open-notifications/listen', 422, true]])
        ->and($row)->not->toContain('169.254')
        ->and($row)->not->toContain('999990019');
});

it('keeps logging an accepted notification as before', function () {
    $token = rejectedWebhookToken([WebhookTokenIssuer::SCOPE]);

    $this->postJson(route('api.open-notifications.listen'), rejectedWebhookPayload(), ['Authorization' => "Bearer {$token}"])
        ->assertSuccessful();

    expect(rejectedWebhookLogRows())->toBe([['NOTIFY', '/zaken/api/v1/zaken/1', 200, false]]);
});

it('logs throttling once per source per window', function () {
    // The limiter allows 120 calls per minute per address. Each refused call
    // before that is a 401 row of its own.
    for ($i = 0; $i < 120; $i++) {
        $this->postJson(route('api.open-notifications.listen'), [])->assertStatus(401);
    }

    $this->postJson(route('api.open-notifications.listen'), [])->assertStatus(429);
    $this->postJson(route('api.open-notifications.listen'), [])->assertStatus(429);
    $this->postJson(route('api.open-notifications.listen'), [])->assertStatus(429);

    expect(ZgwRequestLog::query()->where('status_code', 429)->count())->toBe(1)
        ->and(ZgwRequestLog::query()->where('status_code', 401)->count())->toBe(120)
        ->and(ZgwRequestLog::query()->where('status_code', 429)->sole()->method)->toBe('NOTIFY');
});

it('never changes the response when the log cannot be written', function () {
    Schema::drop('zgw_request_logs');

    $this->postJson(route('api.open-notifications.listen'), rejectedWebhookPayload())->assertStatus(401);
});
