<?php

declare(strict_types=1);

namespace App\Integrations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A light, read-only reachability check for an integration outside ZGW.
 *
 * Each probe is one GET on a fixed, harmless address of the integration: a
 * landing page, an API root, a single place-name search or the top map tile.
 * No probe carries personal data, redirects are not followed, and the timeouts
 * are short. Integrations that would send a real message when called (a chat
 * webhook, mail, error tracking) have no probe; for those only whether they
 * are configured is shown.
 *
 * The result holds only the outcome, the HTTP status and the duration. The
 * address and any error text stay in the application log.
 */
final class ConnectionProbe
{
    public const CONNECT_TIMEOUT = 3;

    public const TIMEOUT = 5;

    /**
     * Whether the integration has a probe.
     */
    public function supports(Integration $integration): bool
    {
        return in_array($integration->key, [
            'pdok-locatieserver',
            'kadaster-bestuurlijke-gebieden',
            'brt-achtergrondkaart',
            'objects-api',
            'selectielijst-api',
        ], true);
    }

    public function probe(Integration $integration): ProbeResult
    {
        $url = $this->url($integration);

        if ($url === null) {
            return ProbeResult::notConfigured();
        }

        $started = hrtime(true);

        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->withoutRedirecting()
                ->withHeaders($this->headers($integration))
                ->get($url);
        } catch (ConnectionException $e) {
            $this->logFailure($integration, $e);

            return ProbeResult::unreachable();
        } catch (Throwable $e) {
            $this->logFailure($integration, $e);

            return ProbeResult::error();
        }

        return ProbeResult::fromStatus($response->status(), (int) round((hrtime(true) - $started) / 1_000_000));
    }

    /**
     * The address of the probe, or null when the integration is not configured.
     */
    private function url(Integration $integration): ?string
    {
        $base = match ($integration->key) {
            'pdok-locatieserver' => config('services.locatieserver.base_url'),
            'kadaster-bestuurlijke-gebieden' => config('services.kadaster.base_url'),
            'brt-achtergrondkaart' => config('maps.tiles.url'),
            'objects-api' => config('openzaak.objectsapi.url'),
            'selectielijst-api' => config('services.selectielijst.base_url'),
            default => null,
        };

        if (! is_string($base) || trim($base) === '') {
            return null;
        }

        $base = rtrim(trim($base), '/');

        return match ($integration->key) {
            // A search on a place name: public data, no personal data in the query.
            'pdok-locatieserver' => $base.'/search/v3_1/free?q=Utrecht&rows=1&fl=id',
            // The landing page of the OGC API the application reads from.
            'kadaster-bestuurlijke-gebieden' => $base.'/bestuurlijkegebieden/ogc/v1?f=json',
            'brt-achtergrondkaart' => $this->topTile($base),
            // The API roots: they list the resources and hold no data.
            'objects-api', 'selectielijst-api' => $base.'/',
            default => null,
        };
    }

    /**
     * The single tile at zoom level 0, or null when the template has
     * placeholders other than {z}, {x} and {y}.
     */
    private function topTile(string $template): ?string
    {
        $url = str_replace(['{z}', '{x}', '{y}'], '0', $template);

        return str_contains($url, '{') ? null : $url;
    }

    /**
     * @return array<string, string>
     */
    private function headers(Integration $integration): array
    {
        if ($integration->key !== 'objects-api') {
            return [];
        }

        // The configured Objects API gets its own token, so a refused
        // credential shows as such instead of as a reachable host.
        $token = config('openzaak.objectsapi.api_token');

        return is_string($token) && $token !== '' ? ['Authorization' => 'Token '.$token] : [];
    }

    private function logFailure(Integration $integration, Throwable $e): void
    {
        Log::warning('Integration connection test failed.', [
            'integration' => $integration->key,
            'exception' => $e::class,
        ]);
    }
}
