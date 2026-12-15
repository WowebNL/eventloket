<?php

declare(strict_types=1);

namespace App\EventForm\Support;

/**
 * One GeoJSON position that the basemap can show.
 *
 * A position is two finite numbers: a longitude within -180..180 and a
 * latitude within the Web Mercator limit. Anything else cannot be placed on
 * the basemap (a pole even divides by zero in the projection), so callers
 * refuse it rather than pass it on to a lookup or a map rendering.
 */
final class MapPosition
{
    /**
     * The latitude limit of the Web Mercator basemap.
     */
    public const MAX_LATITUDE = 85.0511287798;

    /**
     * The [lng, lat] of a position, or null when the map cannot show it.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function from(mixed $position): ?array
    {
        if (! is_array($position) || ! array_key_exists(0, $position) || ! array_key_exists(1, $position)) {
            return null;
        }

        [$lng, $lat] = [$position[0], $position[1]];
        if (! (is_int($lng) || is_float($lng)) || ! (is_int($lat) || is_float($lat))) {
            return null;
        }

        $lng = (float) $lng;
        $lat = (float) $lat;
        if (! is_finite($lng) || ! is_finite($lat) || abs($lng) > 180.0 || abs($lat) > self::MAX_LATITUDE) {
            return null;
        }

        return [$lng, $lat];
    }
}
