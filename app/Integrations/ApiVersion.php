<?php

declare(strict_types=1);

namespace App\Integrations;

/**
 * Compares the version the code expects with the version an API reports.
 *
 * Only major and minor count: a patch release keeps the contract, while a
 * different minor (or major) version can add, change or remove fields.
 */
final class ApiVersion
{
    /**
     * Whether the observed version differs from the expected one in its major
     * or minor number. False when either is unknown or not a version number,
     * because nothing can be said then.
     */
    public static function differs(?string $expected, ?string $observed): bool
    {
        $expectedParts = self::majorMinor($expected);
        $observedParts = self::majorMinor($observed);

        if ($expectedParts === null || $observedParts === null) {
            return false;
        }

        return $expectedParts !== $observedParts;
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private static function majorMinor(?string $version): ?array
    {
        if ($version === null || preg_match('/^v?(\d+)\.(\d+)(\.\d+)?$/i', trim($version), $matches) !== 1) {
            return null;
        }

        return [(int) $matches[1], (int) $matches[2]];
    }
}
