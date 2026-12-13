<?php

declare(strict_types=1);

namespace App\Services\Notificaties;

use App\Http\Middleware\IdentifyWebhookClient;
use App\Models\ZgwRequestLog;
use App\Services\Zgw\ZgwConnectionResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records a refused call to the Open Notificaties webhook in the ZGW request
 * log, next to the accepted notifications (method NOTIFY), so a webhook that
 * turns deliveries away is visible in the same logboek.
 *
 * Only metadata is written: the webhook's own path and the status. Nothing
 * from the request body is used (it was not accepted), and the source address
 * is left out; it is in the application log already. The connection is the one
 * the credential was identified as, when it got that far, and otherwise the
 * shared "main" connection.
 *
 * Writing must never change the response, so a failure is logged and dropped.
 */
final class WebhookRejectionLog
{
    public const METHOD = 'NOTIFY';

    /**
     * At most one throttled row per source per window: a flood is exactly when
     * a row per refused call would turn the log itself into the load.
     */
    private const THROTTLE_WINDOW_SECONDS = 60;

    public static function rejected(Request $request, int $status): void
    {
        try {
            $connection = $request->attributes->get(IdentifyWebhookClient::CONNECTION_ATTRIBUTE);
            $connection = is_string($connection) && $connection !== '' ? $connection : ZgwConnectionResolver::DEFAULT_CONNECTION;

            ZgwRequestLog::create([
                'connection' => $connection,
                'municipality_id' => ZgwRequestLog::municipalityIdFromConnection($connection),
                'user_id' => null,
                'method' => self::METHOD,
                'resource' => '/'.ltrim($request->path(), '/'),
                'status_code' => $status,
                'failed' => true,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to record a rejected webhook call in the ZGW log.', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * A throttled call is refused ahead of the authentication, so it is checked
     * here. A call without a bearer token is dropped before anything else. The
     * window is claimed before the credential is looked up, which keeps a flood
     * to one lookup per source per minute; a window first claimed by a call with
     * an unknown credential from the same address as our sender is then left
     * without a row, which only an address shared with a prober would cause.
     */
    public static function throttled(Request $request): void
    {
        try {
            $bearer = $request->bearerToken();

            if (! is_string($bearer) || $bearer === '') {
                return;
            }

            $key = 'zgw-webhook-throttle-logged:'.hash('sha256', (string) $request->ip());

            if (! Cache::add($key, true, self::THROTTLE_WINDOW_SECONDS)) {
                return;
            }

            if (! IssuedWebhookCredential::presentedBy($request)) {
                return;
            }
        } catch (Throwable $e) {
            Log::warning('Failed to record a throttled webhook call in the ZGW log.', ['exception' => $e->getMessage()]);

            return;
        }

        self::rejected($request, 429);
    }
}
