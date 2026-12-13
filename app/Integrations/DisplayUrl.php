<?php

declare(strict_types=1);

namespace App\Integrations;

/**
 * Reduces a configured address to what may be shown on screen: user info,
 * query string and fragment are dropped, because those are the parts of a URL
 * that can carry a credential.
 */
final class DisplayUrl
{
    public static function from(?string $value): ?string
    {
        $value = trim((string) $value);

        // A backslash or a control character makes parse_url read a different
        // host than a browser or HTTP client would, so the shown address could
        // point somewhere else than the one in use. Show nothing instead.
        if ($value === '' || preg_match('/[\x00-\x1f\x7f\\\\]/', $value) === 1) {
            return null;
        }

        $parts = parse_url($value);

        // Not a URL with a host (a bare host name, or something unparsable):
        // show it as is when it has no URL syntax at all, otherwise nothing.
        if ($parts === false || ! isset($parts['host'])) {
            return preg_match('/^[A-Za-z0-9.\-]+$/', $value) === 1 ? $value : null;
        }

        $display = isset($parts['scheme']) ? $parts['scheme'].'://' : '//';
        $display .= $parts['host'];

        if (isset($parts['port'])) {
            $display .= ':'.$parts['port'];
        }

        return $display.($parts['path'] ?? '');
    }
}
