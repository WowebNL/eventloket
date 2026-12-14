<?php

declare(strict_types=1);

namespace App\Integrations;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Limits how often one user can run a connection test against one target, so
 * the test cannot be used to flood an integration from the application.
 */
final class ConnectionTestLimiter
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 60;

    /**
     * Counts an attempt and tells whether it is allowed.
     */
    public static function attempt(string $target): bool
    {
        $key = self::key($target);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return false;
        }

        RateLimiter::hit($key, self::DECAY_SECONDS);

        return true;
    }

    public static function availableIn(string $target): int
    {
        return RateLimiter::availableIn(self::key($target));
    }

    private static function key(string $target): string
    {
        return 'integration-connection-test:'.(auth()->id() ?? 'guest').':'.$target;
    }
}
