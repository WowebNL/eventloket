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
 * request best. When none does, or when several connections share that best
 * base URL (so it cannot be told which one sent the request), the row goes to
 * the shared "main" connection, which only platform administrators see. A
 * logging failure must never break the originating request. The insert runs in
 * its own (nested) transaction, so inside an open transaction it is a
 * savepoint and a failed insert leaves the surrounding work intact. A rollback
 * of the surrounding work still drops the row.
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

            $attributes = [
                'connection' => $connection,
                'municipality_id' => ZgwRequestLog::municipalityIdFromConnection($connection),
                'user_id' => auth()->id(),
                'method' => strtoupper($event->request->method()),
                'resource' => IntegrationRequestMatcher::path($url) ?? '/',
                'status_code' => null,
                'failed' => true,
                'created_at' => now(),
            ];

            ZgwRequestLog::query()->getConnection()
                ->transaction(fn (): ZgwRequestLog => ZgwRequestLog::create($attributes));
        } catch (Throwable $e) {
            Log::warning('Failed to record a ZGW connection failure.', ['exception' => $e->getMessage()]);
        }
    }

    private function connectionFor(string $url): string
    {
        $bestLength = -1;
        $bestNames = [];
        $candidate = rtrim($url, '/').'/';

        foreach ((array) config('zgw.connections', []) as $name => $connection) {
            foreach ((array) ($connection['urls'] ?? []) as $baseUrl) {
                if (! is_string($baseUrl) || trim($baseUrl) === '') {
                    continue;
                }

                $baseUrl = rtrim(trim($baseUrl), '/').'/';

                if (! str_starts_with($candidate, $baseUrl)) {
                    continue;
                }

                $length = strlen($baseUrl);

                if ($length > $bestLength) {
                    $bestLength = $length;
                    $bestNames = [(string) $name];
                } elseif ($length === $bestLength) {
                    $bestNames[] = (string) $name;
                }
            }
        }

        $bestNames = array_values(array_unique($bestNames));

        // Ambiguous or unknown: never attribute the row to one municipality.
        return count($bestNames) === 1 ? $bestNames[0] : ZgwConnectionResolver::DEFAULT_CONNECTION;
    }
}
