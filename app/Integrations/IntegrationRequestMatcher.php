<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Support\Zgw\ZgwEndpoints;

/**
 * Decides which integration an outgoing request URL belongs to.
 *
 * The decision is made against an explicit list: the configured base URLs of
 * the catalog's logged integrations, the configured ZGW base URLs, and the map
 * tile template. A URL that matches none of them is not ours to log, so a new
 * outgoing call is never logged by accident (a webhook URL, for example, can
 * carry its credential in the path).
 *
 * A base URL matches when scheme, host and port are equal and the request path
 * sits under the base path on a segment boundary. A secret URL (a webhook with
 * its credential in the path) wins whenever it matches, so its path is never
 * kept anywhere. Otherwise the base with the longest path wins; on a tie ZGW
 * wins, so ZGW traffic is never logged twice.
 */
final class IntegrationRequestMatcher
{
    private const KIND_INTEGRATION = 'integration';

    private const KIND_ZGW = 'zgw';

    private const KIND_MAP_TILES = 'map_tiles';

    public function __construct(private readonly IntegrationCatalog $catalog) {}

    /**
     * The integration the URL belongs to, or null when it is not ours to log.
     */
    public function match(string $url): ?RequestTarget
    {
        $request = self::parts($url);

        if ($request === null) {
            return null;
        }

        $best = null;

        foreach ($this->candidates() as $candidate) {
            if (! self::matches($candidate['base'], $request)) {
                continue;
            }

            if ($candidate['secret']) {
                return new RequestTarget(
                    integration: $this->catalog->get((string) $candidate['integration']),
                    zgw: false,
                    hidePath: true,
                );
            }

            $length = strlen($candidate['base']['path']);

            if ($best === null
                || $length > $best['length']
                || ($length === $best['length'] && $candidate['kind'] === self::KIND_ZGW)) {
                $best = $candidate + ['length' => $length];
            }
        }

        if ($best === null) {
            return null;
        }

        return match ($best['kind']) {
            self::KIND_ZGW => new RequestTarget(integration: null, zgw: true, hidePath: false),
            self::KIND_INTEGRATION => new RequestTarget(
                integration: $this->catalog->get((string) $best['integration']),
                zgw: false,
                hidePath: $best['secret'],
            ),
            default => null,
        };
    }

    /**
     * The host, port included when it is not the default for the scheme.
     */
    public static function host(string $url): ?string
    {
        $parts = self::parts($url);

        if ($parts === null) {
            return null;
        }

        $default = $parts['scheme'] === 'https' ? 443 : 80;

        return $parts['port'] === $default ? $parts['host'] : "{$parts['host']}:{$parts['port']}";
    }

    /**
     * The path without query string or fragment.
     */
    public static function path(string $url): ?string
    {
        return self::parts($url)['path'] ?? null;
    }

    /**
     * Whether the URL sits under the base URL: equal scheme, host and port, and
     * a path on or below the base path on a segment boundary. Returns the
     * length of the base path on a match (a longer base is a closer match), or
     * null when the URL is not under the base.
     */
    public static function depthUnder(string $baseUrl, string $url): ?int
    {
        $base = self::parts($baseUrl);
        $request = self::parts($url);

        if ($base === null || $request === null || ! self::matches($base, $request)) {
            return null;
        }

        return strlen($base['path']);
    }

    /**
     * @return list<array{kind: string, base: array{scheme: string, host: string, port: int, path: string}, integration: string|null, secret: bool}>
     */
    private function candidates(): array
    {
        $candidates = [];

        foreach ($this->catalog->all() as $integration) {
            if ($integration->mapTiles) {
                foreach ($integration->addressKeys as $configKey) {
                    $base = self::parts(self::beforePlaceholder((string) self::configString($configKey)));

                    if ($base !== null) {
                        $candidates[] = ['kind' => self::KIND_MAP_TILES, 'base' => $base, 'integration' => null, 'secret' => false];
                    }
                }

                continue;
            }

            if (! $integration->hasRequestLog()) {
                continue;
            }

            foreach ($integration->addressKeys as $configKey) {
                $value = self::configString($configKey);
                $base = $value === null ? null : self::parts($value);

                if ($base !== null) {
                    $candidates[] = ['kind' => self::KIND_INTEGRATION, 'base' => $base, 'integration' => $integration->key, 'secret' => false];
                }
            }

            // A secret URL carries its credential in the path, so it matches on
            // its origin only and the path of the request is never kept.
            foreach ($integration->secretKeys as $configKey) {
                $value = self::configString($configKey);
                $base = $value === null ? null : self::parts($value);

                if ($base !== null) {
                    $candidates[] = ['kind' => self::KIND_INTEGRATION, 'base' => ['path' => '/'] + $base, 'integration' => $integration->key, 'secret' => true];
                }
            }
        }

        $objectsApiBase = self::normalisedBase(self::configString('openzaak.objectsapi.url'));
        $connectionBases = [];

        foreach ((array) config('zgw.connections', []) as $connection) {
            foreach ((array) ($connection['urls'] ?? []) as $url) {
                $connectionBases[] = self::normalisedBase(is_string($url) ? $url : null);
            }
        }

        foreach (ZgwEndpoints::baseUrls() as $zgwBase) {
            // ZgwEndpoints also lists the Objects API for its own purpose; that
            // one is an integration of its own here. Only that base is left
            // out, and only when no ZGW connection uses the same URL.
            if ($zgwBase === $objectsApiBase && ! in_array($zgwBase, $connectionBases, true)) {
                continue;
            }

            $base = self::parts($zgwBase);

            if ($base !== null) {
                $candidates[] = ['kind' => self::KIND_ZGW, 'base' => $base, 'integration' => null, 'secret' => false];
            }
        }

        return $candidates;
    }

    /**
     * @param  array{scheme: string, host: string, port: int, path: string}  $base
     * @param  array{scheme: string, host: string, port: int, path: string}  $request
     */
    private static function matches(array $base, array $request): bool
    {
        if ($base['scheme'] !== $request['scheme'] || $base['host'] !== $request['host'] || $base['port'] !== $request['port']) {
            return false;
        }

        return $base['path'] === '/'
            || $request['path'] === $base['path']
            || str_starts_with($request['path'], $base['path'].'/');
    }

    /**
     * @return array{scheme: string, host: string, port: int, path: string}|null
     */
    private static function parts(string $url): ?array
    {
        $url = trim($url);

        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return [
            'scheme' => $scheme,
            'host' => strtolower($parts['host']),
            'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80),
            'path' => '/'.trim($parts['path'] ?? '', '/'),
        ];
    }

    /**
     * The fixed part of a URL template such as ".../{z}/{x}/{y}.png".
     */
    private static function beforePlaceholder(string $template): string
    {
        $position = strpos($template, '{');

        if ($position === false) {
            return $template;
        }

        $fixed = substr($template, 0, $position);

        return substr($fixed, 0, (int) strrpos($fixed, '/') + 1);
    }

    /**
     * A base URL in the form ZgwEndpoints uses: trimmed, one trailing slash.
     */
    private static function normalisedBase(?string $url): ?string
    {
        return $url === null || trim($url) === '' ? null : rtrim(trim($url), '/').'/';
    }

    private static function configString(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
