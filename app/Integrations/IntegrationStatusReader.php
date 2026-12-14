<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Models\IntegrationRequestLog;
use App\Models\MunicipalityZgwConnection;
use App\Models\ZgwRequestLog;
use App\Services\Zgw\ZgwConnectionResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Reads the status of an integration from the log that belongs to it: the ZGW
 * request log for the ZGW APIs and the incoming notification webhook, the
 * integration request log for the other logged integrations. Integrations
 * without a log (informational entries, map tiles) are reported as not
 * logged.
 *
 * The ZGW request log stores the path of a request, not its host, so a row is
 * assigned to an API by its connection and the base path of that API on that
 * connection. Two APIs of one connection with the same base path on different
 * hosts can therefore not be told apart; their figures are then combined.
 */
final class IntegrationStatusReader
{
    /**
     * The status window, in hours.
     */
    public const WINDOW_HOURS = 24;

    /**
     * How far back the last successful request is looked up, in days.
     */
    public const LAST_SUCCESS_DAYS = 30;

    /**
     * Client errors that count as a failure: they point at the credential or
     * at throttling, not at an answer of the domain. See IntegrationStatus.
     *
     * @var list<int>
     */
    public const FAILURE_CLIENT_STATUSES = [401, 403, 429];

    public function status(Integration $integration): IntegrationStatus
    {
        if ($integration->hasRequestLog()) {
            return $this->read(IntegrationRequestLog::query()->where('integration', $integration->key));
        }

        if ($integration->category !== IntegrationCategory::Zgw) {
            return IntegrationStatus::notLogged();
        }

        if ($integration->direction === IntegrationDirection::Incoming) {
            return $this->read(ZgwRequestLog::query()->where('method', 'NOTIFY'));
        }

        return $this->zgwApiStatus($integration, $this->zgwBaseUrls($integration));
    }

    /**
     * The status of one ZGW API on one connection.
     */
    public function zgwConnectionStatus(Integration $integration, string $connection): IntegrationStatus
    {
        if ($integration->zgwApi === null) {
            return IntegrationStatus::notLogged();
        }

        $baseUrls = array_intersect_key($this->zgwBaseUrls($integration), [$connection => true]);

        return $this->zgwApiStatus($integration, $baseUrls);
    }

    /**
     * @param  array<string, string>  $baseUrls  connection => base URL of the API
     */
    private function zgwApiStatus(Integration $integration, array $baseUrls): IntegrationStatus
    {
        if ($integration->zgwApi === null) {
            return IntegrationStatus::notLogged();
        }

        $query = ZgwRequestLog::query()
            ->where('method', '!=', 'NOTIFY')
            ->where(function (Builder $query) use ($baseUrls): void {
                // No connection with an address for this API: match nothing.
                $query->whereRaw('1 = 0');

                foreach ($baseUrls as $connection => $baseUrl) {
                    $query->orWhere(fn (Builder $query): Builder => $this->underBasePath($query, $connection, $baseUrl));
                }
            });

        return $this->read($query);
    }

    /**
     * Rows of the connection whose path sits on or under the base path of the URL.
     *
     * @param  Builder<ZgwRequestLog>  $query
     * @return Builder<ZgwRequestLog>
     */
    private function underBasePath(Builder $query, string $connection, string $baseUrl): Builder
    {
        $query->where('connection', $connection);

        $path = trim((string) parse_url($baseUrl, PHP_URL_PATH), '/');

        if ($path === '') {
            return $query;
        }

        $path = '/'.$path;
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $path);

        return $query->where(fn (Builder $query): Builder => $query
            ->where('resource', $path)
            ->orWhere('resource', 'like', $escaped.'/%'));
    }

    /**
     * The base URL of the API per connection: the main connection from the
     * config, every municipality connection from its own column or, when that
     * is empty, the main connection's address it inherits.
     *
     * @return array<string, string> connection => base URL
     */
    private function zgwBaseUrls(Integration $integration): array
    {
        $api = (string) $integration->zgwApi;
        $main = config("zgw.connections.main.urls.{$api}");
        $main = is_string($main) && trim($main) !== '' ? $main : null;

        $baseUrls = [];

        if ($main !== null) {
            $baseUrls[ZgwConnectionResolver::DEFAULT_CONNECTION] = $main;
        }

        $column = "{$api}_url";

        foreach (MunicipalityZgwConnection::query()->get(['id', 'municipality_id', $column]) as $connection) {
            $own = $connection->getAttribute($column);
            $baseUrl = is_string($own) && trim($own) !== '' ? $own : $main;

            if ($baseUrl !== null) {
                $baseUrls["gemeente_{$connection->municipality_id}"] = $baseUrl;
            }
        }

        return $baseUrls;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function read(Builder $query): IntegrationStatus
    {
        $since = now()->subHours(self::WINDOW_HOURS);

        $problems = implode(', ', self::FAILURE_CLIENT_STATUSES);

        $counts = (clone $query)
            ->toBase()
            ->where('created_at', '>=', $since)
            ->selectRaw('count(*) as requests')
            ->selectRaw("sum(case when status_code is null or status_code >= 500 or status_code in ({$problems}) then 1 else 0 end) as failures")
            ->selectRaw('sum(case when status_code is null then 1 else 0 end) as connection_failures')
            ->selectRaw("sum(case when status_code >= 400 and status_code < 500 and status_code not in ({$problems}) then 1 else 0 end) as other_client_errors")
            ->first();

        // A response below 400, within a bounded window so the lookup stays
        // on the created_at index even when nothing succeeded.
        $lastSuccess = (clone $query)
            ->where('created_at', '>=', now()->subDays(self::LAST_SUCCESS_DAYS))
            ->where('status_code', '<', 400)
            ->latest()
            ->limit(1)
            ->value('created_at');

        return new IntegrationStatus(
            logged: true,
            requests: (int) ($counts->requests ?? 0),
            failures: (int) ($counts->failures ?? 0),
            lastSuccessAt: $lastSuccess !== null ? Carbon::parse($lastSuccess) : null,
            connectionFailures: (int) ($counts->connection_failures ?? 0),
            otherClientErrors: (int) ($counts->other_client_errors ?? 0),
        );
    }
}
