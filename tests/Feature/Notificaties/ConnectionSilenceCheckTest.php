<?php

declare(strict_types=1);

use App\Models\ZgwAbonnement;
use App\Models\ZgwRequestLog;
use App\Services\Notificaties\ConnectionSilenceCheck;
use App\Services\Notificaties\ConnectionSilenceStatus;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->freezeTime();
});

/**
 * An abonnement whose credential can be traced back to its connection (a
 * Passport abonnement with its client stored), registered at the given moment.
 */
function silenceAbonnement(array $attributes = []): ZgwAbonnement
{
    return ZgwAbonnement::factory()->create(array_merge([
        'connection' => 'main',
        'auth_type' => 'passport',
        'client_id' => (string) Str::uuid(),
        'registered_at' => now()->subDays(30),
        'last_notification_at' => now()->subHour(),
    ], $attributes));
}

function silenceWrite(array $attributes = []): ZgwRequestLog
{
    return ZgwRequestLog::create(array_merge([
        'connection' => 'main',
        'municipality_id' => null,
        'user_id' => null,
        'method' => 'POST',
        'resource' => '/zaken/api/v1/resultaten',
        'status_code' => 201,
        'failed' => false,
        'created_at' => now()->subHours(7),
    ], $attributes));
}

function silenceStatus(ZgwAbonnement $abonnement): ConnectionSilenceStatus
{
    return app(ConnectionSilenceCheck::class)->run($abonnement->fresh())->status;
}

it('is healthy when a notification arrived recently', function () {
    expect(silenceStatus(silenceAbonnement()))->toBe(ConnectionSilenceStatus::Healthy);
});

it('reports a connection that never delivered since a registration longer ago than the threshold', function () {
    $abonnement = silenceAbonnement(['registered_at' => now()->subDays(8), 'last_notification_at' => null]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::NeverDelivered);
});

it('gives a fresh registration time before it counts as never delivered', function () {
    $abonnement = silenceAbonnement(['registered_at' => now()->subDays(6), 'last_notification_at' => null]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('measures from the creation of a row registered before the registration was recorded', function () {
    $abonnement = silenceAbonnement([
        'registered_at' => null,
        'last_notification_at' => null,
        'created_at' => now()->subDays(8),
    ]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::NeverDelivered);
});

it('starts a new measuring period on a registration', function () {
    // Created long ago, but registered again two days ago: the repair resets the
    // period, so the connection is not reported for its past.
    $abonnement = silenceAbonnement([
        'created_at' => now()->subDays(60),
        'registered_at' => now()->subDays(2),
        'last_notification_at' => null,
    ]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('judges a re-registered connection from its registration, not from an old last notification', function () {
    // Repaired by registering it again two days ago, after a long silence: the
    // stamp from the previous period must not keep it reported.
    $abonnement = silenceAbonnement([
        'registered_at' => now()->subDays(2),
        'last_notification_at' => now()->subDays(10),
    ]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('reports a re-registered connection that has not delivered since, once the period passes the threshold', function () {
    $abonnement = silenceAbonnement([
        'registered_at' => now()->subDays(8),
        'last_notification_at' => now()->subDays(10),
    ]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::NeverDelivered);
});

it('reports a connection whose last notification is older than the threshold', function () {
    $abonnement = silenceAbonnement(['last_notification_at' => now()->subDays(8)]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Silent);
});

it('takes the threshold in days from the config', function () {
    config()->set('zgw.notificaties.silence_days', 3);

    $abonnement = silenceAbonnement(['last_notification_at' => now()->subDays(4)]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Silent);

    config()->set('zgw.notificaties.silence_days', 5);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('does not measure a passport abonnement without a stored client', function () {
    $abonnement = silenceAbonnement([
        'client_id' => null,
        'registered_at' => now()->subDays(30),
        'last_notification_at' => null,
    ]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::NotMeasurable);
});

it('measures a static abonnement, whose token row names its connection', function () {
    $abonnement = silenceAbonnement([
        'auth_type' => 'static',
        'client_id' => null,
        'registered_at' => now()->subDays(8),
        'last_notification_at' => null,
    ]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::NeverDelivered);
});

it('gives the early signal for a successful write that got no notification back', function () {
    $abonnement = silenceAbonnement(['last_notification_at' => now()->subHours(10)]);
    silenceWrite(['created_at' => now()->subHours(7)]);

    $result = app(ConnectionSilenceCheck::class)->run($abonnement->fresh());

    expect($result->status)->toBe(ConnectionSilenceStatus::SilentAfterWrites)
        ->and($result->oldestUnansweredWriteAt?->toIso8601String())->toBe(now()->subHours(7)->toIso8601String());
});

it('gives the early signal on a connection that never delivered within the day threshold', function () {
    $abonnement = silenceAbonnement(['registered_at' => now()->subDays(2), 'last_notification_at' => null]);
    silenceWrite(['created_at' => now()->subDay()]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::SilentAfterWrites);
});

it('waits for the early-signal window before reporting a write', function () {
    $abonnement = silenceAbonnement(['last_notification_at' => now()->subHours(10)]);
    silenceWrite(['created_at' => now()->subHour()]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('takes the early-signal window from the config', function () {
    config()->set('zgw.notificaties.silence_after_write_hours', 12);

    $abonnement = silenceAbonnement(['last_notification_at' => now()->subHours(20)]);
    silenceWrite(['created_at' => now()->subHours(7)]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('ignores a failed write', function () {
    $abonnement = silenceAbonnement(['last_notification_at' => now()->subHours(10)]);
    silenceWrite(['status_code' => 400, 'failed' => true]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('ignores a write a notification has followed', function () {
    $abonnement = silenceAbonnement(['last_notification_at' => now()->subHours(6)]);
    silenceWrite(['created_at' => now()->subHours(7)]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('ignores a write inside the stamp window of the last notification', function () {
    // The stamp is refreshed at most once a minute, so the notification for this
    // write may not have moved it; and the write's own log row can land just
    // after its notification.
    $abonnement = silenceAbonnement(['last_notification_at' => now()->subHours(8)]);
    silenceWrite(['created_at' => now()->subHours(8)->addMinutes(2)]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('ignores a write from before the registration', function () {
    $abonnement = silenceAbonnement(['registered_at' => now()->subHours(8), 'last_notification_at' => null]);
    silenceWrite(['created_at' => now()->subHours(9)]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('ignores a write on another connection', function () {
    $abonnement = silenceAbonnement(['last_notification_at' => now()->subHours(10)]);
    silenceWrite(['connection' => 'gemeente_1']);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
});

it('ignores writes that are not announced', function (string $method, string $resource) {
    $abonnement = silenceAbonnement(['last_notification_at' => now()->subHours(10)]);
    silenceWrite(['method' => $method, 'resource' => $resource]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::Healthy);
})->with([
    'a search' => ['POST', '/zaken/api/v1/zaken/_zoek'],
    'a document lock' => ['POST', '/documenten/api/v1/enkelvoudiginformatieobjecten/7c4f3a52-0f8e-4d3b-9a1d-2f6c1e5b8a90/lock'],
    'a file part' => ['PUT', '/documenten/api/v1/bestandsdelen/7c4f3a52-0f8e-4d3b-9a1d-2f6c1e5b8a90'],
    'the abonnement itself' => ['PATCH', '/api/v1/abonnement/7c4f3a52-0f8e-4d3b-9a1d-2f6c1e5b8a90'],
    'a read' => ['GET', '/zaken/api/v1/zaken/7c4f3a52-0f8e-4d3b-9a1d-2f6c1e5b8a90'],
]);

it('counts writes to announced resources', function (string $method, string $resource) {
    $abonnement = silenceAbonnement(['last_notification_at' => now()->subHours(10)]);
    silenceWrite(['method' => $method, 'resource' => $resource]);

    expect(silenceStatus($abonnement))->toBe(ConnectionSilenceStatus::SilentAfterWrites);
})->with([
    'a new zaak' => ['POST', '/zaken/api/v1/zaken'],
    'a zaak update' => ['PATCH', '/zaken/api/v1/zaken/7c4f3a52-0f8e-4d3b-9a1d-2f6c1e5b8a90'],
    'a zaakeigenschap' => ['PATCH', '/zaken/api/v1/zaken/7c4f3a52-0f8e-4d3b-9a1d-2f6c1e5b8a90/zaakeigenschappen/0b9e8f71-3c2d-4e5f-8a7b-6c5d4e3f2a1b'],
    'a document' => ['POST', '/documenten/api/v1/enkelvoudiginformatieobjecten'],
    'a besluit' => ['POST', '/besluiten/api/v1/besluiten/'],
]);
