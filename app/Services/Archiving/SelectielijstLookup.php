<?php

namespace App\Services\Archiving;

use App\ValueObjects\Archiving\SelectielijstReference;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Looks up the readable number and name of a selectielijst class in the
 * public Selectielijst API, for the snapshot stored with a destruction list
 * item.
 *
 * The lookup is a nicety, never a requirement: whatever goes wrong (the API is
 * down or slow, a URL points somewhere unexpected, an answer has an unexpected
 * shape) it returns null and the item is stored without the readable
 * reference. The report then shows the selectielijst URL, as it always did.
 *
 * Only URLs under the configured base URL are requested, over HTTPS and
 * without following redirects. The URL comes from ZGW data, and a lookup that
 * fetched whatever URL it was handed would let that data make this server
 * send requests to any host.
 */
class SelectielijstLookup
{
    /** Fallbacks mirroring the defaults in config/services.php. */
    private const DEFAULT_CONNECT_TIMEOUT = 2.0;

    private const DEFAULT_TIMEOUT = 5.0;

    private const DEFAULT_CACHE_TTL = 86400;

    private const DEFAULT_FAILURE_CACHE_TTL = 600;

    /**
     * A configured timeout below this floor is raised to it: an empty
     * environment variable casts to 0, which Guzzle reads as "wait forever".
     */
    private const MINIMUM_TIMEOUT = 0.5;

    /** The snapshot columns are plain strings. */
    private const MAX_TEXT_LENGTH = 255;

    private const CACHE_PREFIX = 'selectielijst-lookup:';

    private const UUID_PATTERN = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /**
     * Set after a transport failure, so the remaining lookups of this
     * instance do not each wait out the full timeout again.
     */
    private bool $unreachable = false;

    /**
     * Lookups already done by this instance, keyed by URL; false for a lookup
     * that failed.
     *
     * @var array<string, array<string, mixed>|false>
     */
    private array $resolved = [];

    /** @var array<string, mixed> */
    private array $config;

    public function __construct()
    {
        $this->config = (array) config('services.selectielijst', []);
    }

    /**
     * The readable reference for the URL of a selectielijst resultaat, or null
     * when there is no URL or the lookup did not give a usable answer.
     */
    public function resolve(?string $resultaatUrl): ?SelectielijstReference
    {
        if ($resultaatUrl === null || trim($resultaatUrl) === '') {
            return null;
        }

        try {
            $resultaat = $this->lookup($resultaatUrl, 'resultaten', $this->parseResultaat(...));

            if ($resultaat === null) {
                return null;
            }

            $procestype = $resultaat['procestype_url'] !== null
                ? $this->lookup($resultaat['procestype_url'], 'procestypen', $this->parseProcestype(...))
                : null;

            return new SelectielijstReference(
                resultaatNummer: $resultaat['nummer'],
                resultaatNaam: $resultaat['naam'],
                procestypeNummer: $procestype['nummer'] ?? null,
                procestypeNaam: $procestype['naam'] ?? null,
                procestypeJaar: $procestype['jaar'] ?? null,
            );
        } catch (Throwable $exception) {
            // Anything else, such as a cache store that is down, must not
            // keep a zaak from being added to a destruction list either.
            Log::warning('Selectielijst lookup failed unexpectedly; continuing without a reference.', [
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    /**
     * One API resource, from this instance, the cache or the API. A failure
     * is cached briefly and logged once, not again for every zaak that shares
     * the same selectielijst class.
     *
     * Both keys include the resource type, so an answer for one type is never
     * served for the other. A URL outside the API is refused before the cache
     * is touched: it is neither read from nor written to the shared cache.
     *
     * @param  Closure(array<mixed>): ?array<string, mixed>  $parse
     * @return ?array<string, mixed>
     */
    private function lookup(string $url, string $resource, Closure $parse): ?array
    {
        $key = $resource.'|'.$url;

        if (array_key_exists($key, $this->resolved)) {
            return $this->resolved[$key] ?: null;
        }

        if (! $this->isAllowedUrl($url, $resource)) {
            Log::warning('Selectielijst lookup failed; continuing without a reference.', [
                'resource' => $resource,
                'reason' => 'unexpected_url',
            ]);

            $this->resolved[$key] = false;

            return null;
        }

        $cacheKey = self::CACHE_PREFIX.$resource.':'.sha1($url);
        $cached = Cache::get($cacheKey);

        if (is_array($cached) || $cached === false) {
            $this->resolved[$key] = $cached;

            return $cached ?: null;
        }

        if ($this->unreachable) {
            // Already logged for the first lookup of this instance; leave the
            // cache alone so the next request tries again.
            return null;
        }

        [$result, $reason] = $this->fetch($url, $parse);

        if ($result === null) {
            Log::warning('Selectielijst lookup failed; continuing without a reference.', [
                'resource' => $resource,
                'reason' => $reason,
            ]);

            Cache::put($cacheKey, false, $this->seconds('failure_cache_ttl', self::DEFAULT_FAILURE_CACHE_TTL));
            $this->resolved[$key] = false;

            return null;
        }

        Cache::put($cacheKey, $result, $this->seconds('cache_ttl', self::DEFAULT_CACHE_TTL));
        $this->resolved[$key] = $result;

        return $result;
    }

    /**
     * Requests a URL that lookup() has already checked against the allowlist.
     *
     * @param  Closure(array<mixed>): ?array<string, mixed>  $parse
     * @return array{0: ?array<string, mixed>, 1: string}
     */
    private function fetch(string $url, Closure $parse): array
    {
        try {
            $response = Http::connectTimeout($this->timeout('connect_timeout', self::DEFAULT_CONNECT_TIMEOUT))
                ->timeout($this->timeout('timeout', self::DEFAULT_TIMEOUT))
                ->withoutRedirecting()
                ->acceptJson()
                ->get($url);
        } catch (ConnectionException) {
            $this->unreachable = true;

            return [null, 'unreachable'];
        }

        if (! $response->successful()) {
            return [null, 'status_'.$response->status()];
        }

        $data = $response->json();

        if (! is_array($data)) {
            return [null, 'unexpected_response'];
        }

        $parsed = $parse($data);

        return $parsed === null ? [null, 'unexpected_response'] : [$parsed, 'ok'];
    }

    /**
     * Whether the URL is a resource of the given type under the configured
     * base URL: HTTPS, the same host and port, and a path of exactly
     * "<base path><resource>/<uuid>", without credentials, query or fragment.
     */
    private function isAllowedUrl(string $url, string $resource): bool
    {
        if (preg_match('/^[\x21-\x7e]+\z/', $url) !== 1) {
            return false;
        }

        $base = parse_url(rtrim((string) ($this->config['base_url'] ?? ''), '/').'/');
        $target = parse_url($url);

        if (! is_array($base) || ! is_array($target)) {
            return false;
        }

        if (($base['scheme'] ?? null) !== 'https' || strtolower($target['scheme'] ?? '') !== 'https') {
            return false;
        }

        if (isset($target['user']) || isset($target['pass']) || isset($target['query']) || isset($target['fragment'])) {
            return false;
        }

        if (strtolower($target['host'] ?? '') !== strtolower($base['host'] ?? '') || ($target['port'] ?? 443) !== ($base['port'] ?? 443)) {
            return false;
        }

        $pattern = '#^'.preg_quote($base['path'] ?? '/', '#').$resource.'/'.self::UUID_PATTERN.'/?\z#i';

        return preg_match($pattern, $target['path'] ?? '') === 1;
    }

    /**
     * @param  array<mixed>  $data
     * @return ?array{nummer: string, naam: string, procestype_url: ?string}
     */
    private function parseResultaat(array $data): ?array
    {
        $nummer = $data['volledigNummer'] ?? null;
        $naam = $this->text($data['naam'] ?? null);

        if (! is_string($nummer) || preg_match('/^\d{1,4}(\.\d{1,4}){0,3}\z/', $nummer) !== 1 || $naam === null) {
            return null;
        }

        $procestypeUrl = $data['procesType'] ?? null;

        return [
            'nummer' => $nummer,
            'naam' => $naam,
            'procestype_url' => is_string($procestypeUrl) && $procestypeUrl !== '' ? $procestypeUrl : null,
        ];
    }

    /**
     * @param  array<mixed>  $data
     * @return ?array{nummer: int, naam: string, jaar: int}
     */
    private function parseProcestype(array $data): ?array
    {
        $nummer = $data['nummer'] ?? null;
        $naam = $this->text($data['naam'] ?? null);

        $jaar = $data['jaar'] ?? null;

        if (! is_int($nummer) || $nummer < 1 || $nummer > 9999 || $naam === null) {
            return null;
        }

        // The year identifies the version of the selectielijst; a procestype
        // without a plausible one is not used.
        if (! is_int($jaar) || $jaar < 1900 || $jaar > 2999) {
            return null;
        }

        return ['nummer' => $nummer, 'naam' => $naam, 'jaar' => $jaar];
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' || mb_strlen($value) > self::MAX_TEXT_LENGTH ? null : $value;
    }

    private function timeout(string $key, float $default): float
    {
        $value = $this->config[$key] ?? null;

        return is_numeric($value) ? max(self::MINIMUM_TIMEOUT, (float) $value) : $default;
    }

    private function seconds(string $key, int $default): int
    {
        $value = $this->config[$key] ?? null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }
}
