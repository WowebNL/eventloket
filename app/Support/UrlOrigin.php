<?php

declare(strict_types=1);

namespace App\Support;

final class UrlOrigin
{
    /**
     * Schemes a source in the policy may use. Plain http stays allowed for
     * local development setups (a service on localhost); any other scheme is
     * not an origin a browser should connect to or load from.
     */
    private const SCHEMES = ['http', 'https'];

    /**
     * A DNS name made of letters, digits and hyphens, or a bracketed IPv6
     * literal. Anything else, including wildcards, whitespace and separators,
     * is refused: the result goes verbatim into a Content-Security-Policy,
     * where such characters would change the policy itself.
     */
    private const HOST_PATTERN = '/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*)$/i';

    /**
     * The origin (scheme, host and optional port) of a URL, as used in a
     * Content-Security-Policy source list. A URL that does not yield a plain
     * http(s) origin gives an empty string, so a caller widens nothing rather
     * than falling back to a permissive wildcard or a malformed source.
     */
    public static function of(string $url): string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($scheme) || ! is_string($host)) {
            return '';
        }

        $scheme = strtolower($scheme);

        if (! in_array($scheme, self::SCHEMES, true) || preg_match(self::HOST_PATTERN, $host) !== 1) {
            return '';
        }

        $origin = $scheme.'://'.$host;

        $port = parse_url($url, PHP_URL_PORT);

        return is_int($port) ? $origin.':'.$port : $origin;
    }
}
