<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Models\MunicipalityZgwConnection;
use App\Models\ZgwApiVersion;
use App\Services\Zgw\ZgwConnectionResolver;
use Carbon\CarbonInterface;

/**
 * The expected and the observed version of a ZGW API per connection. The
 * expected version follows the ZGW release of the connection (a municipality
 * connection without a release of its own follows the main connection); the
 * observed version is the last API-version header the API sent on that
 * connection.
 */
final class ObservedVersions
{
    /**
     * Versions per connection name, the main connection first.
     *
     * @return array<string, array{expected: string|null, observed: string|null, observed_at: CarbonInterface|null, differs: bool}>
     */
    public function forIntegration(Integration $integration): array
    {
        if ($integration->zgwApi === null) {
            return [];
        }

        $observed = ZgwApiVersion::forApi($integration->zgwApi);
        $mainRelease = (string) config('zgw.connections.main.version');

        $releases = [ZgwConnectionResolver::DEFAULT_CONNECTION => $mainRelease];

        foreach (MunicipalityZgwConnection::query()->orderBy('municipality_id')->get(['id', 'municipality_id', 'version']) as $connection) {
            $own = $connection->getAttribute('version');
            $releases["gemeente_{$connection->municipality_id}"] = is_string($own) && $own !== '' ? $own : $mainRelease;
        }

        $versions = [];

        foreach ($releases as $connection => $release) {
            $expected = $integration->expectedVersion($release);
            $row = $observed[$connection] ?? null;

            $versions[$connection] = [
                'expected' => $expected,
                'observed' => $row?->version,
                'observed_at' => $row?->observed_at,
                'differs' => ApiVersion::differs($expected, $row?->version),
            ];
        }

        return $versions;
    }

    /**
     * The versions of the main connection.
     *
     * @return array{expected: string|null, observed: string|null, observed_at: CarbonInterface|null, differs: bool}|null
     */
    public function main(Integration $integration): ?array
    {
        return $this->forIntegration($integration)[ZgwConnectionResolver::DEFAULT_CONNECTION] ?? null;
    }
}
