<?php

declare(strict_types=1);

namespace App\Services\Notificaties;

use App\Models\ZgwAbonnement;
use App\Models\ZgwRequestLog;
use Illuminate\Support\Carbon;

/**
 * Judges one connection by whether notifications still arrive with its own
 * webhook credential.
 *
 * {@see AbonnementHealthCheck} asks whether the abonnement is registered
 * correctly, and {@see WebhookIngressHealthCheck} whether the shared webhook as a
 * whole still accepts deliveries. Neither notices one connection that never
 * delivers while another keeps the webhook busy: the abonnement looks perfect
 * and the shared ingress state stays fresh. This check closes that gap with the
 * stamp the webhook writes per sender ({@see ZgwAbonnement::recordNotificationFrom()}).
 *
 * The stamp follows the verified credential, not the URL in the notification.
 * A URL on a host that several connections share is attributed to the shared
 * connection, which would credit one connection with another's traffic.
 */
class ConnectionSilenceCheck
{
    /**
     * Methods that change a ZGW resource and so make the component send a
     * notification.
     *
     * @var list<string>
     */
    public const WRITE_METHODS = ['POST', 'PUT', 'PATCH'];

    /**
     * Writes this soon after the last stamp count as answered. The stamp is only
     * refreshed once per {@see ZgwAbonnement::NOTIFICATION_STAMP_WINDOW_SECONDS},
     * so the notification for a write made inside that window does not move it,
     * and the log row of a write can be written just after its notification
     * arrived. The grace covers both with room to spare.
     */
    public const WRITE_GRACE_MINUTES = 5;

    /**
     * A write counts for the early signal only when it targets a resource that
     * the subscribed channels announce: a collection, or one item of it by
     * uuid. That leaves out searches (`_zoek`), document locks, file parts and
     * the abonnement calls on the Notificaties API itself, none of which is
     * announced.
     */
    private const ANNOUNCED_RESOURCE_PATTERN = '~/(zaken|statussen|resultaten|rollen|zaakeigenschappen|zaakobjecten|zaakinformatieobjecten|klantcontacten|zaakcontactmomenten|zaakverzoeken|enkelvoudiginformatieobjecten|gebruiksrechten|objectinformatieobjecten|verzendingen|besluiten|besluitinformatieobjecten)(/[0-9a-f-]{32,36})?/?$~i';

    public function run(ZgwAbonnement $abonnement): ConnectionSilenceResult
    {
        $lastNotificationAt = $abonnement->last_notification_at;
        $measuredSince = $abonnement->measuredSince();

        if (! self::isMeasurable($abonnement)) {
            return new ConnectionSilenceResult(ConnectionSilenceStatus::NotMeasurable, $lastNotificationAt, $measuredSince);
        }

        $silenceCutoff = now()->subDays(self::silenceDays());

        // A stamp from before the current measuring period belongs to the
        // previous registration. A connection registered again after a stretch
        // of silence starts over: it is judged as one that has not delivered yet
        // in this period, not as one that has been silent all along.
        $deliveredInPeriod = $lastNotificationAt !== null
            && ($measuredSince === null || $lastNotificationAt->gte($measuredSince));

        if (! $deliveredInPeriod) {
            if ($measuredSince !== null && $measuredSince->lt($silenceCutoff)) {
                return new ConnectionSilenceResult(ConnectionSilenceStatus::NeverDelivered, $lastNotificationAt, $measuredSince);
            }
        } elseif ($lastNotificationAt !== null && $lastNotificationAt->lt($silenceCutoff)) {
            return new ConnectionSilenceResult(ConnectionSilenceStatus::Silent, $lastNotificationAt, $measuredSince);
        }

        $unansweredWrite = $this->oldestUnansweredWrite($abonnement->connection, $lastNotificationAt, $measuredSince);

        if ($unansweredWrite !== null) {
            return new ConnectionSilenceResult(ConnectionSilenceStatus::SilentAfterWrites, $lastNotificationAt, $measuredSince, $unansweredWrite);
        }

        return new ConnectionSilenceResult(ConnectionSilenceStatus::Healthy, $lastNotificationAt, $measuredSince);
    }

    /**
     * Whether a delivery with this connection's credential can be traced back to
     * it. A static token row names its connection; a Passport token is traced
     * through the client stored on the abonnement, so without one nothing is
     * ever stamped.
     */
    public static function isMeasurable(ZgwAbonnement $abonnement): bool
    {
        if (WebhookAuthType::ofAbonnement($abonnement) === WebhookAuthType::Static) {
            return true;
        }

        return is_string($abonnement->client_id) && $abonnement->client_id !== '';
    }

    public static function silenceDays(): int
    {
        return max(1, (int) config('zgw.notificaties.silence_days', 7));
    }

    public static function silenceAfterWriteHours(): int
    {
        return max(1, (int) config('zgw.notificaties.silence_after_write_hours', 6));
    }

    /**
     * The oldest successful write to an announced resource on this connection
     * that is older than the early-signal window and that no notification has
     * followed. Writes from before the measuring period do not count: there was
     * no abonnement to announce them to.
     */
    private function oldestUnansweredWrite(string $connection, ?Carbon $lastNotificationAt, ?Carbon $measuredSince): ?Carbon
    {
        $after = $lastNotificationAt?->copy()->addMinutes(self::WRITE_GRACE_MINUTES);

        if ($measuredSince !== null && ($after === null || $measuredSince->gt($after))) {
            $after = $measuredSince;
        }

        $write = ZgwRequestLog::query()
            ->where('connection', $connection)
            ->whereIn('method', self::WRITE_METHODS)
            ->where('failed', false)
            ->where('status_code', '<', 400)
            ->when($after !== null, fn ($query) => $query->where('created_at', '>', $after))
            ->where('created_at', '<=', now()->subHours(self::silenceAfterWriteHours()))
            ->orderBy('created_at')
            ->orderBy('id')
            ->select(['id', 'resource', 'created_at'])
            ->lazy(200)
            ->first(fn (ZgwRequestLog $row): bool => preg_match(self::ANNOUNCED_RESOURCE_PATTERN, $row->resource) === 1);

        return $write?->created_at;
    }
}
