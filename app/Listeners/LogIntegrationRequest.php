<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Integrations\IntegrationRequestMatcher;
use App\Integrations\RequestTarget;
use App\Models\IntegrationRequestLog;
use App\Models\Municipality;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Persists a metadata row for every outgoing call to an integration outside
 * ZGW, from Laravel's HTTP client events.
 *
 * Only URLs that {@see IntegrationRequestMatcher} places under a logged
 * integration of the catalog are written; ZGW traffic, map tiles and anything
 * unknown are skipped. Stored are the method, host, path without query string
 * (no path at all for an integration with a secret in its URL), status,
 * duration, and the user and municipality when known. Bodies, headers and query
 * strings are never stored.
 *
 * A logging failure must never break the originating request.
 *
 * Registered through Laravel's event discovery (both handle methods).
 */
class LogIntegrationRequest
{
    public function __construct(private readonly IntegrationRequestMatcher $matcher) {}

    public function handleResponseReceived(ResponseReceived $event): void
    {
        try {
            $transferTime = $event->response->transferStats?->getTransferTime();

            $this->record($event->request, [
                'status_code' => $event->response->status(),
                'failed' => $event->response->failed(),
                'connection_failed' => false,
                'duration_ms' => is_numeric($transferTime) ? (int) round(((float) $transferTime) * 1000) : null,
            ]);
        } catch (Throwable $e) {
            $this->warn($e);
        }
    }

    public function handleConnectionFailed(ConnectionFailed $event): void
    {
        try {
            $this->record($event->request, [
                'status_code' => null,
                'failed' => true,
                'connection_failed' => true,
                'duration_ms' => null,
            ]);
        } catch (Throwable $e) {
            $this->warn($e);
        }
    }

    /**
     * @param  array{status_code: int|null, failed: bool, connection_failed: bool, duration_ms: int|null}  $outcome
     */
    private function record(Request $request, array $outcome): void
    {
        $url = $request->url();
        $target = $this->matcher->match($url);

        if (! $target instanceof RequestTarget || $target->zgw || $target->integration === null) {
            return;
        }

        IntegrationRequestLog::create([
            'integration' => $target->integration->key,
            'method' => strtoupper($request->method()),
            'host' => (string) IntegrationRequestMatcher::host($url),
            'path' => $target->hidePath ? null : IntegrationRequestMatcher::path($url),
            // Present for panel-initiated calls; null for queued and console traffic.
            'user_id' => auth()->id(),
            'municipality_id' => $this->municipalityId(),
            'created_at' => now(),
        ] + $outcome);
    }

    /**
     * The municipality whose panel the call was made from, when there is one.
     */
    private function municipalityId(): ?int
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Municipality ? $tenant->getKey() : null;
    }

    private function warn(Throwable $e): void
    {
        Log::warning('Failed to record an integration request log.', ['exception' => $e->getMessage()]);
    }
}
