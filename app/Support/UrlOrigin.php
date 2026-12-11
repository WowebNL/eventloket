<?php

declare(strict_types=1);

namespace App\Support;

final class UrlOrigin
{
    /**
     * The origin (scheme, host and optional port) of a URL, as used in a
     * Content-Security-Policy source list. An unparsable URL yields an empty
     * string, so a caller widens nothing rather than falling back to a
     * permissive wildcard.
     */
    public static function of(string $url): string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($scheme) || ! is_string($host) || $scheme === '' || $host === '') {
            return '';
        }

        $origin = $scheme.'://'.$host;

        $port = parse_url($url, PHP_URL_PORT);

        return is_int($port) ? $origin.':'.$port : $origin;
    }
}
