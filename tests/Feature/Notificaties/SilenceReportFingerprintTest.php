<?php

declare(strict_types=1);

/**
 * Every silence report must become its own issue in the error tracker, per
 * connection and status. These tests capture the events the Sentry SDK would
 * send, through a client whose before_send hook keeps them and sends nothing,
 * and read the fingerprint, tag and context off them.
 */

use App\Models\ZgwAbonnement;
use App\Models\ZgwRequestLog;
use App\Models\ZgwWebhookIngressState;
use App\Services\Notificaties\AbonnementRegistrar;
use App\Services\Notificaties\ConnectionSilenceCheck;
use App\Services\Notificaties\ConnectionSilenceResult;
use App\Services\Notificaties\WebhookTokenIssuer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\Token;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;

const FINGERPRINT_NC = 'https://nc.example.com/api/v1/';

beforeEach(function () {
    config()->set('zgw.connections.main.urls.notificaties', FINGERPRINT_NC);

    $this->events = new ArrayObject;
    $events = $this->events;

    $client = ClientBuilder::create([
        'dsn' => 'https://public@sentry.example.com/1',
        'before_send' => function (Event $event) use ($events): ?Event {
            $events[] = $event;

            return null;
        },
    ])->getClient();

    $this->previousHub = SentrySdk::getCurrentHub();
    SentrySdk::setCurrentHub(new Hub($client));

    // The shared webhook keeps accepting, as it does while others deliver, so
    // only the per-connection silence reports.
    $state = new ZgwWebhookIngressState;
    $state->forceFill([
        'id' => ZgwWebhookIngressState::SINGLETON_ID,
        'last_accepted_at' => now()->subMinutes(5),
    ])->save();
});

afterEach(function () {
    SentrySdk::setCurrentHub($this->previousHub);
});

/**
 * A correctly registered abonnement for main whose remote side answers, so the
 * abonnement check is silent and only the silence check can report.
 */
function fingerprintAbonnement(array $attributes): ZgwAbonnement
{
    $token = Token::create([
        'id' => (string) Str::uuid(),
        'user_id' => null,
        'client_id' => (string) Str::uuid(),
        'name' => WebhookTokenIssuer::APPLICATION_NAME,
        'scopes' => [WebhookTokenIssuer::SCOPE],
        'revoked' => false,
        'expires_at' => now()->addYear(),
    ]);

    $aboUrl = FINGERPRINT_NC.'abonnement/abc';

    Http::fake([
        $aboUrl => Http::response([
            'url' => $aboUrl,
            'kanalen' => collect(AbonnementRegistrar::KANALEN)
                ->map(fn (string $naam): array => ['naam' => $naam, 'filters' => []])
                ->all(),
        ], 200),
    ]);

    return ZgwAbonnement::factory()->create(array_merge([
        'connection' => 'main',
        'municipality_id' => null,
        'notificaties_base_url' => FINGERPRINT_NC,
        'abonnement_url' => $aboUrl,
        'token_id' => $token->getKey(),
        'expires_at' => now()->addYear(),
    ], $attributes));
}

/**
 * @return list<Event>
 */
function silenceEvents(ArrayObject $events): array
{
    return array_values(array_filter(
        $events->getArrayCopy(),
        fn (Event $event): bool => ($event->getFingerprint()[0] ?? null) === 'zgw-notificaties-silence',
    ));
}

it('fingerprints a silence report by status and connection', function (array $attributes, string $status) {
    fingerprintAbonnement($attributes);

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    $events = silenceEvents($this->events);

    expect($events)->toHaveCount(1)
        ->and($events[0]->getFingerprint())->toBe(['zgw-notificaties-silence', $status, 'main'])
        ->and($events[0]->getTags())->toMatchArray(['zgw_connection' => 'main'])
        ->and($events[0]->getContexts()['zgw_notificaties']['connection'] ?? null)->toBe('main')
        ->and($events[0]->getContexts()['zgw_notificaties']['status'] ?? null)->toBe($status);

    // The message names neither the connection nor a date, so it is the same
    // for every connection and every day.
    $message = $events[0]->getExceptions()[0]->getValue();
    expect($message)->not->toContain('main')
        ->and(preg_match('/\d{4}-\d{2}-\d{2}/', $message))->toBe(0);
})->with([
    'never delivered' => [['created_at' => now()->subDays(8)], 'never_delivered'],
    'silent' => [['registered_at' => now()->subDays(30), 'last_notification_at' => now()->subDays(8)], 'silent'],
]);

it('fingerprints the early signal by status and connection', function () {
    fingerprintAbonnement(['registered_at' => now()->subDays(2), 'last_notification_at' => now()->subHours(10)]);

    ZgwRequestLog::create([
        'connection' => 'main',
        'method' => 'POST',
        'resource' => '/zaken/api/v1/resultaten',
        'status_code' => 201,
        'failed' => false,
        'created_at' => now()->subHours(7),
    ]);

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    $events = silenceEvents($this->events);

    expect($events)->toHaveCount(1)
        ->and($events[0]->getFingerprint())->toBe(['zgw-notificaties-silence', 'silent_after_writes', 'main']);
});

it('gives two silent connections two different fingerprints with the same message', function () {
    fingerprintAbonnement(['created_at' => now()->subDays(8)]);

    // A second connection, checked on its own: same status, other connection.
    fingerprintAbonnement([
        'connection' => 'gemeente_other',
        'abonnement_url' => FINGERPRINT_NC.'abonnement/def',
        'created_at' => now()->subDays(8),
    ]);

    $this->artisan('app:check-zgw-notificaties')->assertFailed();
    $this->artisan('app:check-zgw-notificaties', ['--connection' => 'gemeente_other']);

    $events = silenceEvents($this->events);
    $fingerprints = array_map(fn (Event $event): array => $event->getFingerprint(), $events);
    $messages = array_unique(array_map(fn (Event $event): string => $event->getExceptions()[0]->getValue(), $events));

    expect($fingerprints)->toContain(['zgw-notificaties-silence', 'never_delivered', 'main'])
        ->and($fingerprints)->toContain(['zgw-notificaties-silence', 'never_delivered', 'gemeente_other'])
        ->and($messages)->toHaveCount(1);
});

it('reports a failing silence check as its own group per connection', function () {
    fingerprintAbonnement([]);

    app()->instance(ConnectionSilenceCheck::class, new class extends ConnectionSilenceCheck
    {
        public function run(ZgwAbonnement $abonnement): ConnectionSilenceResult
        {
            throw new RuntimeException('query failed at 2026-01-02 03:04:05');
        }
    });

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    $events = silenceEvents($this->events);

    expect($events)->toHaveCount(1)
        ->and($events[0]->getFingerprint())->toBe(['zgw-notificaties-silence', 'check_failed', 'main'])
        ->and($events[0]->getExceptions()[0]->getValue())->toBe('Controle op ontvangen notificaties mislukt')
        ->and($events[0]->getContexts()['zgw_notificaties']['exception'] ?? null)->toBe('query failed at 2026-01-02 03:04:05');
});

it('leaves no fingerprint behind for the next report', function () {
    fingerprintAbonnement(['created_at' => now()->subDays(8)]);

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    report(new RuntimeException('an unrelated fault'));

    $unrelated = array_values(array_filter(
        $this->events->getArrayCopy(),
        fn (Event $event): bool => ($event->getExceptions()[0] ?? null)?->getValue() === 'an unrelated fault',
    ));

    expect($unrelated)->toHaveCount(1)
        ->and($unrelated[0]->getFingerprint())->toBe([]);
});
