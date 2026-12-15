<?php

declare(strict_types=1);

use App\Models\Municipality;
use App\Models\ZgwAbonnement;
use App\Models\ZgwRequestLog;

beforeEach(function () {
    $this->freezeTime();

    $this->migration = include database_path('migrations/2026_12_15_090000_add_notification_tracking_to_zgw_abonnements.php');

    $this->notify = fn (string $connection, $at, bool $failed = false) => ZgwRequestLog::create([
        'connection' => $connection,
        'municipality_id' => ZgwRequestLog::municipalityIdFromConnection($connection),
        'method' => 'NOTIFY',
        'resource' => '/zaken/api/v1/statussen/1',
        'status_code' => $failed ? 401 : 200,
        'failed' => $failed,
        'created_at' => $at,
    ]);
});

it('sets the last notification of each connection to its latest accepted notify row', function () {
    $municipality = Municipality::factory()->create();
    $gemeente = "gemeente_{$municipality->id}";

    $main = ZgwAbonnement::factory()->create(['connection' => 'main', 'last_notification_at' => null]);
    $other = ZgwAbonnement::factory()->create([
        'connection' => $gemeente,
        'municipality_id' => $municipality->id,
        'last_notification_at' => null,
    ]);

    ($this->notify)('main', now()->subDays(3));
    ($this->notify)('main', now()->subHours(2));
    ($this->notify)($gemeente, now()->subDays(5));

    $this->migration->backfill();

    expect($main->fresh()->last_notification_at?->toIso8601String())->toBe(now()->subHours(2)->toIso8601String())
        ->and($other->fresh()->last_notification_at?->toIso8601String())->toBe(now()->subDays(5)->toIso8601String());
});

it('leaves a connection without accepted notifications empty, so it reports', function () {
    $abonnement = ZgwAbonnement::factory()->create(['connection' => 'main', 'last_notification_at' => null]);

    // A refused call is logged as NOTIFY too, but it was not a delivery.
    ($this->notify)('main', now()->subHour(), failed: true);

    $this->migration->backfill();

    expect($abonnement->fresh()->last_notification_at)->toBeNull();
});

it('does not overwrite a stamp that is already there', function () {
    $abonnement = ZgwAbonnement::factory()->create(['connection' => 'main', 'last_notification_at' => now()->subMinute()]);

    ($this->notify)('main', now()->subDays(2));

    $this->migration->backfill();

    expect($abonnement->fresh()->last_notification_at?->toIso8601String())->toBe(now()->subMinute()->toIso8601String());
});
