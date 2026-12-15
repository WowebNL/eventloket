<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ZgwAbonnementFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An Open Notificaties abonnement registered against a single ZGW connection.
 *
 * The token the remote Notificaties API presents on our shared webhook is a
 * scoped Passport access token or, for {@see auth_type} "static", a short
 * opaque token kept in {@see ZgwWebhookToken}; {@see expires_at} drives the
 * auto-renew job that rotates it before it lapses.
 *
 * @property string $connection
 * @property int|null $municipality_id
 * @property string $notificaties_base_url
 * @property string $callback_url
 * @property string|null $abonnement_url
 * @property string $auth_type
 * @property string|null $token_id
 * @property string|null $client_id
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_renewed_at
 * @property Carbon|null $last_notification_at
 * @property Carbon|null $registered_at
 * @property Carbon|null $created_at
 */
class ZgwAbonnement extends Model
{
    /** @use HasFactory<ZgwAbonnementFactory> */
    use HasFactory;

    /**
     * Matches the column default, so a row created in this request already
     * reports its type.
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'auth_type' => 'passport',
    ];

    protected $fillable = [
        'connection',
        'municipality_id',
        'notificaties_base_url',
        'callback_url',
        'abonnement_url',
        'auth_type',
        'token_id',
        'client_id',
        'expires_at',
        'last_renewed_at',
        'last_notification_at',
        'registered_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_renewed_at' => 'datetime',
            'last_notification_at' => 'datetime',
            'registered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Municipality, $this> */
    public function municipality(): BelongsTo
    {
        return $this->belongsTo(Municipality::class);
    }

    /**
     * Abonnementen whose token expires on or before the given moment, so the
     * auto-renew job can rotate them ahead of time. Records without an expiry
     * (or without a registered abonnement url to patch) are skipped.
     *
     * @param  Builder<ZgwAbonnement>  $query
     */
    #[Scope]
    protected function expiringBefore(Builder $query, \DateTimeInterface $moment): void
    {
        $query->whereNotNull('abonnement_url')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $moment);
    }

    /**
     * How long a stamp of {@see last_notification_at} stays good enough. A burst
     * of notifications (one per zaakeigenschap, say) then costs one write per
     * window instead of one per notification.
     */
    public const NOTIFICATION_STAMP_WINDOW_SECONDS = 60;

    /**
     * Record that a notification arrived with the credential of this connection.
     *
     * Written straight to the table, so it does not touch updated_at and does not
     * load the row. Skipped while the current stamp is younger than the window.
     * A connection without an abonnement row has nothing to stamp.
     */
    public static function recordNotificationFrom(string $connection): void
    {
        $now = now();

        static::query()
            ->where('connection', $connection)
            ->where(fn (Builder $query) => $query
                ->whereNull('last_notification_at')
                ->orWhere('last_notification_at', '<', $now->copy()->subSeconds(self::NOTIFICATION_STAMP_WINDOW_SECONDS)))
            ->toBase()
            ->update(['last_notification_at' => $now]);
    }

    /**
     * The moment the current measuring period of this abonnement started: its
     * last (re)registration, or its creation for a row registered before that
     * was recorded.
     */
    public function measuredSince(): ?Carbon
    {
        return $this->registered_at ?? $this->created_at;
    }

    /**
     * Derive the municipality id a connection name belongs to. A per-municipality
     * connection is named "gemeente_{id}"; the shared "main" connection (and any
     * other name) is not attributable to a single municipality.
     */
    public static function municipalityIdFromConnection(string $connection): ?int
    {
        return preg_match('/^gemeente_(\d+)$/', $connection, $matches) === 1
            ? (int) $matches[1]
            : null;
    }
}
