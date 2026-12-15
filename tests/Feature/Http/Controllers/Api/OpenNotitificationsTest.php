<?php

use App\Jobs\ProcessOpenNotification;
use App\Models\MunicipalityZgwConnection;
use App\Models\ZgwAbonnement;
use App\Services\Notificaties\StaticWebhookTokenIssuer;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Passport\Client;

beforeEach(function () {
    // Bestaande tests gebruiken example.com als host; de host-validatie
    // in OpenNotificationRequest controleert tegen deze waarde.
    Config::set('openzaak.url', 'https://example.com/');

    $client = Client::factory()->asClientCredentials()->create(['secret' => '12345678']);
    $this->clientId = (string) $client->id;

    // The listen webhook requires the notifications:receive scope, so the token
    // is requested with that scope (see EnsureClientIsResourceOwner on the route).
    $response = $this->postJson(route('passport.token'), [
        'grant_type' => 'client_credentials',
        'client_id' => $client->id,
        'client_secret' => '12345678',
        'scope' => 'notifications:receive',
    ]);

    $body = $response->json();
    $this->access_token = $body['access_token'];
});

test('Open notifications endpoint is protected', function () {
    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'create',
        'kanaal' => 'zaken',
        'resource' => 'zaak',
        'hoofdObject' => 'https://example.com/zaak/123',
        'resourceUrl' => 'https://example.com/zaak/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ]);

    $response->assertStatus(401);
});

test('Open notifications endpoint is reachable with valid access key', function () {
    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'create',
        'kanaal' => 'zaken',
        'resource' => 'zaak',
        'hoofdObject' => 'https://example.com/zaak/123',
        'resourceUrl' => 'https://example.com/zaak/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(200);
});

// De `CreateZaak`-notificatie-tak is verwijderd: in de nieuwe Filament-
// submit-flow maken wij zelf de zaak aan, dus er komt geen OpenZaak-
// webhook meer binnen die een `CreateZaak`-keten hoeft te starten.
// Status-, eigenschap- en document-notificaties blijven wel werken
// omdat die ook bij onze eigen zaken kunnen voorkomen.

test('Open notifications endpoint handles update zaak eigenschap notification', function () {
    Queue::fake([
        ProcessOpenNotification::class,
    ]);

    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'partial_update',
        'kanaal' => 'zaken',
        'resource' => 'zaakeigenschap',
        'hoofdObject' => 'https://example.com/zaak/123',
        'resourceUrl' => 'https://example.com/zaakeigenschap/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(200);
    Queue::assertPushed(ProcessOpenNotification::class);

});

test('Open notifications endpoint handles zaak status changed notification', function () {
    Queue::fake([
        ProcessOpenNotification::class,
    ]);

    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'create',
        'kanaal' => 'zaken',
        'resource' => 'status',
        'hoofdObject' => 'https://example.com/zaak/123',
        'resourceUrl' => 'https://example.com/status/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(200);
    Queue::assertPushed(ProcessOpenNotification::class);

});

test('Open notifications endpoint handles document creation notification', function () {
    Queue::fake([
        ProcessOpenNotification::class,
    ]);

    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'create',
        'kanaal' => 'documenten',
        'resource' => 'enkelvoudiginformatieobject',
        'hoofdObject' => 'https://example.com/zaak/123',
        'resourceUrl' => 'https://example.com/enkelvoudiginformatieobject/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(200);
    Queue::assertPushed(ProcessOpenNotification::class);

});

test('Open notifications endpoint handles document update notification', function () {
    Queue::fake([
        ProcessOpenNotification::class,
    ]);

    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'partial_update',
        'kanaal' => 'documenten',
        'resource' => 'enkelvoudiginformatieobject',
        'hoofdObject' => 'https://example.com/zaak/123',
        'resourceUrl' => 'https://example.com/enkelvoudiginformatieobject/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(200);
    Queue::assertPushed(ProcessOpenNotification::class);

});

test('Open notifications endpoint accepts zaaktypen channel notifications', function () {
    Queue::fake([
        ProcessOpenNotification::class,
    ]);

    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'partial_update',
        'kanaal' => 'zaaktypen',
        'resource' => 'zaaktype',
        'kenmerken' => ['catalogus' => 'https://example.com/catalogi/api/v1/catalogussen/1'],
        'hoofdObject' => 'https://example.com/catalogi/api/v1/zaaktypen/123',
        'resourceUrl' => 'https://example.com/catalogi/api/v1/zaaktypen/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(200);
    Queue::assertPushed(ProcessOpenNotification::class);
});

test('Open notifications endpoint accepts the standard destroy actie', function () {
    Queue::fake([
        ProcessOpenNotification::class,
    ]);

    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'destroy',
        'kanaal' => 'zaaktypen',
        'resource' => 'zaaktype',
        'hoofdObject' => 'https://example.com/catalogi/api/v1/zaaktypen/123',
        'resourceUrl' => 'https://example.com/catalogi/api/v1/zaaktypen/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(200);
    Queue::assertPushed(ProcessOpenNotification::class);
});

test('hoofdObject met vreemde host wordt geweigerd (SSRF-bescherming)', function () {
    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'create',
        'kanaal' => 'zaken',
        'resource' => 'zaak',
        'hoofdObject' => 'http://169.254.169.254/latest/meta-data/',
        'resourceUrl' => 'https://example.com/zaak/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['hoofdObject']);
});

test('resourceUrl met vreemde host wordt geweigerd (SSRF-bescherming)', function () {
    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'create',
        'kanaal' => 'zaken',
        'resource' => 'zaak',
        'hoofdObject' => 'https://example.com/zaak/123',
        'resourceUrl' => 'http://internal.attacker.com/steal-credentials',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['resourceUrl']);
});

test('een notificatie van een eigen gemeente-host wordt geaccepteerd', function () {
    Queue::fake([ProcessOpenNotification::class]);

    // The connection's own host is not the global OpenZaak host, but it is a
    // trusted ZGW host, so its notifications must be accepted.
    MunicipalityZgwConnection::factory()->active()->create();

    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'create',
        'kanaal' => 'zaken',
        'resource' => 'zaak',
        'hoofdObject' => 'https://gemeente.example.com/zaken/api/v1/zaken/123',
        'resourceUrl' => 'https://gemeente.example.com/zaken/api/v1/zaken/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(200);
    Queue::assertPushed(ProcessOpenNotification::class);
});

test('een ontvangen notificatie landt in het ZGW-logboek van de gemeente', function () {
    Queue::fake([ProcessOpenNotification::class]);

    // A per-municipality connection whose host uniquely identifies the gemeente,
    // so the notification is attributed to that municipality's logboek.
    $connection = MunicipalityZgwConnection::factory()->active()->create();
    $name = "gemeente_{$connection->municipality_id}";

    $response = $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'create',
        'kanaal' => 'zaken',
        'resource' => 'status',
        'hoofdObject' => 'https://gemeente.example.com/zaken/api/v1/zaken/123',
        'resourceUrl' => 'https://gemeente.example.com/zaken/api/v1/statussen/456?foo=bar',
        'aanmaakdatum' => now()->toIso8601String(),
    ], [
        'Authorization' => 'Bearer '.$this->access_token,
    ]);

    $response->assertStatus(200);

    // The query string is stripped (it can carry personal data), as for outbound logs.
    $this->assertDatabaseHas('zgw_request_logs', [
        'connection' => $name,
        'municipality_id' => $connection->municipality_id,
        'method' => 'NOTIFY',
        'resource' => '/zaken/api/v1/statussen/456',
        'failed' => false,
    ]);
});

test('the sender connection is taken from the token, not from the payload', function () {
    Queue::fake();

    // The abonnement row is what ties a webhook client to its connection.
    ZgwAbonnement::factory()->create([
        'connection' => 'main',
        'client_id' => $this->clientId,
    ]);

    $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'destroy',
        'kanaal' => 'zaken',
        'resource' => 'zaak',
        'hoofdObject' => 'https://example.com/zaak/123',
        'resourceUrl' => 'https://example.com/zaak/123',
        'aanmaakdatum' => now()->toIso8601String(),
        // Ignored: a caller does not get to say who it is.
        'senderConnection' => 'gemeente_999',
    ], ['Authorization' => 'Bearer '.$this->access_token])->assertStatus(200);

    Queue::assertPushed(ProcessOpenNotification::class, function (ProcessOpenNotification $job): bool {
        return (new ReflectionProperty($job, 'notification'))
            ->getValue($job)
            ->senderConnection === 'main';
    });
});

test('a caller whose client matches no abonnement stays unattributed', function () {
    Queue::fake();

    $this->postJson(route('api.open-notifications.listen'), [
        'actie' => 'destroy',
        'kanaal' => 'zaken',
        'resource' => 'zaak',
        'hoofdObject' => 'https://example.com/zaak/123',
        'resourceUrl' => 'https://example.com/zaak/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ], ['Authorization' => 'Bearer '.$this->access_token])->assertStatus(200);

    Queue::assertPushed(ProcessOpenNotification::class, function (ProcessOpenNotification $job): bool {
        return (new ReflectionProperty($job, 'notification'))
            ->getValue($job)
            ->senderConnection === null;
    });
});

/**
 * A notification about an object whose URL does not identify a connection on
 * its own: no local zaak, and a host no municipality connection claims. By URL
 * alone it resolves to the shared "main" connection.
 *
 * @return array<string, string>
 */
function notificationOnSharedHost(): array
{
    return [
        'actie' => 'partial_update',
        'kanaal' => 'documenten',
        'resource' => 'enkelvoudiginformatieobject',
        'hoofdObject' => 'https://example.com/documenten/api/v1/enkelvoudiginformatieobjecten/123',
        'resourceUrl' => 'https://example.com/documenten/api/v1/enkelvoudiginformatieobjecten/123',
        'aanmaakdatum' => now()->toIso8601String(),
    ];
}

test('a notification lands in the logboek of the connection whose token sent it, not in main by its url', function () {
    Queue::fake();

    $connection = MunicipalityZgwConnection::factory()->active()->create();
    $name = "gemeente_{$connection->municipality_id}";

    ZgwAbonnement::factory()->create([
        'connection' => $name,
        'municipality_id' => $connection->municipality_id,
        'client_id' => $this->clientId,
    ]);

    $this->postJson(route('api.open-notifications.listen'), notificationOnSharedHost(), [
        'Authorization' => 'Bearer '.$this->access_token,
    ])->assertStatus(200);

    $this->assertDatabaseHas('zgw_request_logs', [
        'connection' => $name,
        'municipality_id' => $connection->municipality_id,
        'method' => 'NOTIFY',
        'failed' => false,
    ]);
    $this->assertDatabaseMissing('zgw_request_logs', ['connection' => 'main', 'method' => 'NOTIFY']);
});

test('a disagreement between the sender and the url is logged with connection names only', function () {
    Queue::fake();
    Log::spy();

    $connection = MunicipalityZgwConnection::factory()->active()->create();
    $name = "gemeente_{$connection->municipality_id}";

    ZgwAbonnement::factory()->create([
        'connection' => $name,
        'municipality_id' => $connection->municipality_id,
        'client_id' => $this->clientId,
    ]);

    $this->postJson(route('api.open-notifications.listen'), notificationOnSharedHost(), [
        'Authorization' => 'Bearer '.$this->access_token,
    ])->assertStatus(200);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'attributed to its sender')
        && $context === ['sender_connection' => $name, 'url_connection' => 'main', 'kanaal' => 'documenten']);
});

test('a notification stamps the abonnement of the connection whose passport token sent it', function () {
    Queue::fake();
    $this->freezeTime();

    $sender = ZgwAbonnement::factory()->create(['connection' => 'main', 'client_id' => $this->clientId]);

    $this->postJson(route('api.open-notifications.listen'), notificationOnSharedHost(), [
        'Authorization' => 'Bearer '.$this->access_token,
    ])->assertStatus(200);

    expect($sender->fresh()->last_notification_at?->toIso8601String())->toBe(now()->toIso8601String());
});

test('a notification stamps the abonnement of the connection whose static token sent it', function () {
    Queue::fake();
    $this->freezeTime();

    $issuer = app(StaticWebhookTokenIssuer::class);
    $token = $issuer->issue('main');
    $issuer->activate($token);

    $sender = ZgwAbonnement::factory()->create([
        'connection' => 'main',
        'auth_type' => 'static',
        'token_id' => null,
        'client_id' => null,
    ]);

    $this->postJson(route('api.open-notifications.listen'), notificationOnSharedHost(), [
        'Authorization' => 'Bearer '.$token->token,
    ])->assertStatus(200);

    expect($sender->fresh()->last_notification_at?->toIso8601String())->toBe(now()->toIso8601String());
});

test('a notification without a traceable sender stamps nothing and is still accepted', function () {
    Queue::fake();

    $other = ZgwAbonnement::factory()->create(['connection' => 'main', 'client_id' => (string) Str::uuid()]);

    $this->postJson(route('api.open-notifications.listen'), notificationOnSharedHost(), [
        'Authorization' => 'Bearer '.$this->access_token,
    ])->assertStatus(200);

    expect($other->fresh()->last_notification_at)->toBeNull();
});

test('a burst of notifications writes the stamp once per window', function () {
    Queue::fake();
    $this->freezeTime();

    $sender = ZgwAbonnement::factory()->create(['connection' => 'main', 'client_id' => $this->clientId]);
    $first = now()->toIso8601String();

    $this->postJson(route('api.open-notifications.listen'), notificationOnSharedHost(), [
        'Authorization' => 'Bearer '.$this->access_token,
    ])->assertStatus(200);

    $this->travel(30)->seconds();

    $this->postJson(route('api.open-notifications.listen'), notificationOnSharedHost(), [
        'Authorization' => 'Bearer '.$this->access_token,
    ])->assertStatus(200);

    expect($sender->fresh()->last_notification_at?->toIso8601String())->toBe($first);

    $this->travel(ZgwAbonnement::NOTIFICATION_STAMP_WINDOW_SECONDS)->seconds();

    $this->postJson(route('api.open-notifications.listen'), notificationOnSharedHost(), [
        'Authorization' => 'Bearer '.$this->access_token,
    ])->assertStatus(200);

    expect($sender->fresh()->last_notification_at?->toIso8601String())->toBe(now()->toIso8601String());
});

test('a database error while stamping does not break the webhook', function () {
    Queue::fake();
    Log::spy();

    ZgwAbonnement::factory()->create(['connection' => 'main', 'client_id' => $this->clientId]);

    // Fails the stamp before it reaches the database, so the test transaction
    // stays intact while the controller sees the same exception a real failure
    // would raise.
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains($query, 'last_notification_at') && str_starts_with(strtolower(ltrim($query)), 'update')) {
            throw new RuntimeException('simulated stamp failure');
        }
    });

    $this->postJson(route('api.open-notifications.listen'), notificationOnSharedHost(), [
        'Authorization' => 'Bearer '.$this->access_token,
    ])->assertStatus(200);

    Queue::assertPushed(ProcessOpenNotification::class);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'abonnement of its connection'))
        ->once();
});
