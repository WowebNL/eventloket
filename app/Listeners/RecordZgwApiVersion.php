<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Integrations\IntegrationCatalog;
use App\Integrations\IntegrationRequestMatcher;
use App\Models\ZgwApiVersion;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records the API version a ZGW API reports in its API-version response
 * header, per ZGW connection and API.
 *
 * The ZGW client builds its requests with Laravel's HTTP client, so
 * ResponseReceived carries every ZGW response with its headers. The connection
 * and API are found by matching the request URL against the configured base
 * URLs of every ZGW connection (`zgw.connections.*.urls.*`); the closest base
 * wins. Connections that share that base URL talk to the same server, so each
 * of them gets the observation.
 *
 * A response without the header (an error page of a proxy in front of the
 * API, a file download) records nothing, and neither does a value that is not
 * a plain version number. The same observation is written at most once per
 * interval per connection and API, so busy traffic costs no extra write per
 * request. Recording must never break the originating request: failures are
 * logged and swallowed, and the write runs in its own (nested) transaction.
 *
 * Registered through Laravel's event discovery.
 */
class RecordZgwApiVersion
{
    /**
     * Seconds during which the same version for the same connection and API is
     * not written again.
     */
    public const WRITE_INTERVAL = 600;

    private const VERSION_PATTERN = '/^\d{1,4}\.\d{1,4}(\.\d{1,4})?$/';

    public function __construct(private readonly IntegrationCatalog $catalog) {}

    public function handle(ResponseReceived $event): void
    {
        try {
            $version = trim($event->response->header('API-version'));

            if ($version === '' || preg_match(self::VERSION_PATTERN, $version) !== 1) {
                return;
            }

            foreach ($this->connectionApis($event->request->url()) as [$connection, $api]) {
                $this->record($connection, $api, $version);
            }
        } catch (Throwable $e) {
            Log::warning('Failed to record a ZGW API version.', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * The connection and API pairs whose configured base URL is the closest
     * match for the URL.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function connectionApis(string $url): array
    {
        $apis = $this->trackedApis();
        $bestDepth = -1;
        $best = [];

        foreach ((array) config('zgw.connections', []) as $name => $connection) {
            foreach ((array) ($connection['urls'] ?? []) as $api => $baseUrl) {
                if (! in_array($api, $apis, true) || ! is_string($baseUrl) || trim($baseUrl) === '') {
                    continue;
                }

                $depth = IntegrationRequestMatcher::depthUnder($baseUrl, $url);

                if ($depth === null || $depth < $bestDepth) {
                    continue;
                }

                if ($depth > $bestDepth) {
                    $bestDepth = $depth;
                    $best = [];
                }

                $best[] = [(string) $name, (string) $api];
            }
        }

        return $best;
    }

    /**
     * The ZGW APIs the catalog describes.
     *
     * @return list<string>
     */
    private function trackedApis(): array
    {
        $apis = [];

        foreach ($this->catalog->all() as $integration) {
            if ($integration->zgwApi !== null) {
                $apis[] = $integration->zgwApi;
            }
        }

        return $apis;
    }

    private function record(string $connection, string $api, string $version): void
    {
        $key = 'zgw-api-version:'.hash('sha256', "{$connection}|{$api}|{$version}");

        if (! Cache::add($key, true, self::WRITE_INTERVAL)) {
            return;
        }

        try {
            ZgwApiVersion::query()->getConnection()->transaction(fn (): int => ZgwApiVersion::query()->upsert(
                [[
                    'connection' => $connection,
                    'api' => $api,
                    'version' => $version,
                    'observed_at' => now(),
                ]],
                ['connection', 'api'],
                ['version', 'observed_at'],
            ));
        } catch (Throwable $e) {
            // Let the next response try again instead of waiting out the interval.
            Cache::forget($key);

            throw $e;
        }
    }
}
