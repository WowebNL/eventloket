<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Integrations\IntegrationRequestMatcher;
use App\Integrations\RequestTarget;
use App\Models\ZgwRequestLog;
use App\Services\Zgw\ZgwConnectionResolver;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes a ZGW request log row when a ZGW API could not be reached at all.
 *
 * The ZGW client reports every response it receives (see {@see LogZgwRequest}),
 * but a request that never gets a response (DNS failure, refused connection,
 * timeout) produces no such event, so an unreachable backend would be invisible
 * in the log. Laravel's ConnectionFailed event covers that case. The row has no
 * status code and is marked as failed.
 *
 * The connection is the configured ZGW connection whose base URL matches the
 * request best; when none does, the shared "main" connection. A logging
 * failure must never break the originating request.
 */
class LogZgwConnectionFailure
{
    public function __construct(private readonly IntegrationRequestMatcher $matcher) {}

    public function handle(ConnectionFailed $event): void
    {
        try {
            $url = $event->request->url();
            $target = $this->matcher->match($url);

            if (! $target instanceof RequestTarget || ! $target->zgw) {
                return;
            }

            $connection = $this->connectionFor($url);

            ZgwRequestLog::create([
                'connection' => $connection,
                'municipality_id' => ZgwRequestLog::municipalityIdFromConnection($connection),
                'user_id' => auth()->id(),
                'method' => strtoupper($event->request->method()),
                'resource' => IntegrationRequestMatcher::path($url) ?? '/',
                'status_code' => null,
                'failed' => true,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to record a ZGW connection failure.', ['exception' => $e->getMessage()]);
        }
    }

    private function connectionFor(string $url): string
    {
        $best = ZgwConnectionResolver::DEFAULT_CONNECTION;
        $bestLength = -1;
        $candidate = rtrim($url, '/').'/';

        foreach ((array) config('zgw.connections', []) as $name => $connection) {
            foreach ((array) ($connection['urls'] ?? []) as $baseUrl) {
                if (! is_string($baseUrl) || trim($baseUrl) === '') {
                    continue;
                }

                $baseUrl = rtrim(trim($baseUrl), '/').'/';

                // Strictly longer only: on a tie the earlier connection (main
                // comes first) keeps it.
                if (str_starts_with($candidate, $baseUrl) && strlen($baseUrl) > $bestLength) {
                    $best = (string) $name;
                    $bestLength = strlen($baseUrl);
                }
            }
        }

        return $best;
    }
}
