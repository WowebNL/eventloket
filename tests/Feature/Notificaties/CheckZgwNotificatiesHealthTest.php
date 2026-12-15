<?php

declare(strict_types=1);

use App\Exceptions\NotificatiesHealthException;
use App\Models\MunicipalityZgwConnection;
use App\Models\ZgwAbonnement;
use App\Models\ZgwRequestLog;
use App\Models\ZgwWebhookIngressState;
use App\Services\Notificaties\AbonnementRegistrar;
use App\Services\Notificaties\ConnectionSilenceCheck;
use App\Services\Notificaties\ConnectionSilenceResult;
use App\Services\Notificaties\WebhookIngressHealthCheck;
use App\Services\Notificaties\WebhookTokenIssuer;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Passport\Token;

const HEALTHCHECK_ABO_URL = 'https://nc.example.com/api/v1/abonnement/abc';

beforeEach(function () {
    Exceptions::fake();
    config()->set('zgw.connections.main.urls.notificaties', 'https://nc.example.com/api/v1/');
});

function fakeNotificatiesRemote(): void
{
    Http::fake([
        HEALTHCHECK_ABO_URL => Http::response([
            'url' => HEALTHCHECK_ABO_URL,
            'kanalen' => collect(AbonnementRegistrar::KANALEN)
                ->map(fn (string $naam): array => ['naam' => $naam, 'filters' => []])
                ->all(),
        ], 200),
    ]);
}

function registeredAbonnement(array $attributes = []): ZgwAbonnement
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

    return ZgwAbonnement::factory()->create(array_merge([
        'connection' => 'main',
        'municipality_id' => null,
        'notificaties_base_url' => 'https://nc.example.com/api/v1/',
        'abonnement_url' => HEALTHCHECK_ABO_URL,
        'token_id' => $token->getKey(),
        'expires_at' => now()->addYear(),
    ], $attributes));
}

it('reports nothing when the koppeling is in order', function () {
    registeredAbonnement();
    fakeNotificatiesRemote();

    $this->artisan('app:check-zgw-notificaties')->assertSuccessful();

    Exceptions::assertNothingReported();
});

it('reports the shared connection when no abonnement has ever been registered', function () {
    // Nothing was ever registered for "main", so nothing ever arrives and nothing
    // is ever refused. Without an explicit check this state raises no signal at
    // all, which is the whole reason the command exists.
    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReported(NotificatiesHealthException::class);
});

it('reports a connection whose notificaties url is not configured', function () {
    config()->set('zgw.connections.main.urls.notificaties', '');

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReported(
        fn (NotificatiesHealthException $e): bool => str_contains($e->getMessage(), 'no_notificaties_url'),
    );
});

it('reports a credential that cannot pass the webhook route', function () {
    $token = Token::create([
        'id' => (string) Str::uuid(),
        'user_id' => null,
        'client_id' => (string) Str::uuid(),
        'name' => WebhookTokenIssuer::APPLICATION_NAME,
        'scopes' => ['api:access'],
        'revoked' => false,
        'expires_at' => now()->addYear(),
    ]);

    registeredAbonnement(['token_id' => $token->getKey()]);
    fakeNotificatiesRemote();

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReported(
        fn (NotificatiesHealthException $e): bool => str_contains($e->getMessage(), 'token_not_usable'),
    );
});

it('stays silent about a token inside its renewal window', function () {
    // The renewal job rotates this by itself, so reporting it would be noise, and
    // noise is what taught everyone to ignore the previous signal.
    registeredAbonnement(['expires_at' => now()->addDays(3)]);
    fakeNotificatiesRemote();

    $this->artisan('app:check-zgw-notificaties')->assertSuccessful();

    Exceptions::assertNothingReported();
});

it('reports a webhook that has been refusing deliveries', function () {
    registeredAbonnement();
    fakeNotificatiesRemote();

    $state = new ZgwWebhookIngressState;
    $state->forceFill([
        'id' => ZgwWebhookIngressState::SINGLETON_ID,
        'consecutive_rejections' => WebhookIngressHealthCheck::REJECTION_THRESHOLD,
        'rejection_streak_started_at' => now()->subDays(8),
    ])->save();

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(
        fn (NotificatiesHealthException $e): bool => str_contains($e->getMessage(), 'aanhoudend af'),
    );
});

it('reports a registered abonnement that has stopped delivering', function () {
    registeredAbonnement();
    fakeNotificatiesRemote();

    $state = new ZgwWebhookIngressState;
    $state->forceFill([
        'id' => ZgwWebhookIngressState::SINGLETON_ID,
        'last_accepted_at' => now()->subHours(WebhookIngressHealthCheck::SILENCE_HOURS + 1),
    ])->save();

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReportedCount(1);
});

it('reports a remote abonnement that can no longer be read', function () {
    registeredAbonnement();
    Http::fake([HEALTHCHECK_ABO_URL => Http::response(['detail' => 'not found'], 404)]);

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReported(
        fn (NotificatiesHealthException $e): bool => str_contains($e->getMessage(), 'remote_missing'),
    );
});

/**
 * A municipality connection on main's Notificaties API, either by leaving its
 * notificaties url empty or by naming main's url.
 */
function municipalityOnMainInstance(?string $notificatiesUrl): void
{
    MunicipalityZgwConnection::factory()->active()->create(['notificaties_url' => $notificatiesUrl]);
}

it('stays silent about a municipality that receives its notifications through main', function (?string $notificatiesUrl) {
    registeredAbonnement();
    fakeNotificatiesRemote();
    municipalityOnMainInstance($notificatiesUrl);

    $this->artisan('app:check-zgw-notificaties')->assertSuccessful();

    Exceptions::assertNothingReported();
})->with([
    'inherited url' => [null],
    'main url named explicitly' => ['https://nc.example.com/api/v1/'],
]);

it('still reports two connections that store the same abonnement', function () {
    $main = registeredAbonnement();
    fakeNotificatiesRemote();

    ZgwAbonnement::factory()->create([
        'connection' => 'gemeente_999',
        'notificaties_base_url' => 'https://nc.example.com/api/v1/',
        'abonnement_url' => $main->abonnement_url,
    ]);

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReported(
        fn (NotificatiesHealthException $e): bool => str_contains($e->getMessage(), 'shared_abonnement'),
    );
});

/**
 * The shared webhook keeps accepting deliveries, as it does while any other
 * connection delivers.
 */
function ingressStillAccepting(): void
{
    $state = new ZgwWebhookIngressState;
    $state->forceFill([
        'id' => ZgwWebhookIngressState::SINGLETON_ID,
        'last_accepted_at' => now()->subMinutes(5),
    ])->save();
}

it('reports a connection that never delivered while the shared webhook keeps accepting', function () {
    // The abonnement is correct and the shared ingress is busy, so both older
    // checks say ok. Only the per-connection silence shows that this sender
    // never delivered a single notification.
    registeredAbonnement(['created_at' => now()->subDays(8)]);
    fakeNotificatiesRemote();
    ingressStillAccepting();

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(
        fn (NotificatiesHealthException $e): bool => $e->getMessage() === '[main] Open Notificaties: geen enkele notificatie ontvangen sinds de registratie',
    );
});

it('reports a connection whose notifications stopped, with a message that stays the same every day', function () {
    registeredAbonnement(['registered_at' => now()->subDays(30), 'last_notification_at' => now()->subDays(8)]);
    fakeNotificatiesRemote();
    ingressStillAccepting();

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    // No date in the message: the error tracker groups the daily reports of one
    // fault into one issue only while the message does not change.
    Exceptions::assertReported(
        fn (NotificatiesHealthException $e): bool => $e->getMessage() === '[main] Open Notificaties: al langere tijd geen notificatie ontvangen'
            && preg_match('/\d{4}-\d{2}-\d{2}/', $e->getMessage()) === 0,
    );
});

it('gives the early signal for a write that got no notification back', function () {
    registeredAbonnement(['registered_at' => now()->subDays(2), 'last_notification_at' => now()->subHours(10)]);
    fakeNotificatiesRemote();

    ZgwRequestLog::create([
        'connection' => 'main',
        'method' => 'POST',
        'resource' => '/zaken/api/v1/resultaten',
        'status_code' => 201,
        'failed' => false,
        'created_at' => now()->subHours(7),
    ]);

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReported(
        fn (NotificatiesHealthException $e): bool => $e->getMessage() === '[main] Open Notificaties: geen notificatie ontvangen na geslaagde schrijfacties van Eventloket',
    );
});

it('does not raise an alarm for a connection whose token cannot be traced back to it', function () {
    registeredAbonnement(['client_id' => null, 'created_at' => now()->subDays(30)]);
    fakeNotificatiesRemote();

    $this->artisan('app:check-zgw-notificaties')
        ->expectsOutputToContain('[main] stilte niet meetbaar')
        ->assertSuccessful();

    Exceptions::assertNothingReported();
});

it('reports a failing silence check with a fixed message and the exception in the context', function () {
    registeredAbonnement();
    fakeNotificatiesRemote();
    Log::spy();

    app()->instance(ConnectionSilenceCheck::class, new class extends ConnectionSilenceCheck
    {
        public function run(ZgwAbonnement $abonnement): ConnectionSilenceResult
        {
            throw new RuntimeException('query failed at 2026-01-02 03:04:05');
        }
    });

    $this->artisan('app:check-zgw-notificaties')->assertFailed();

    Exceptions::assertReported(
        fn (NotificatiesHealthException $e): bool => $e->getMessage() === '[main] Controle op ontvangen notificaties mislukt',
    );
    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message, array $context = []): bool => $message === '[main] Controle op ontvangen notificaties mislukt'
            && ($context['exception_class'] ?? null) === RuntimeException::class
            && ($context['exception'] ?? null) === 'query failed at 2026-01-02 03:04:05',
    )->once();
});
