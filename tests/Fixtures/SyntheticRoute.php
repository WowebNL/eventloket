<?php

declare(strict_types=1);

namespace Tests\Fixtures;

/**
 * A realistic recorded route: one position per second at cycling pace, a
 * smoothly changing heading and a little GPS noise on every position.
 * Deterministic per seed, so a test sees the same route on every run.
 */
final class SyntheticRoute
{
    /**
     * @return list<array{0: float, 1: float}> positions as [longitude, latitude]
     */
    public static function coordinates(int $points, int $seed = 1): array
    {
        mt_srand($seed);

        $lat = 50.85;
        $lon = 5.69;
        $heading = 0.3;
        $turn = 0.0;
        $positions = [];

        for ($index = 0; $index < $points; $index++) {
            $turn = 0.97 * $turn + self::gauss(0.004);
            $heading += $turn;

            // Steer back gently so the route stays within a box of ~40 km.
            $dLat = 50.85 - $lat;
            $dLon = 5.69 - $lon;
            if (abs($dLat) > 0.15 || abs($dLon) > 0.25) {
                $target = atan2($dLat, $dLon * cos(deg2rad($lat)));
                $heading += 0.02 * sin($target - $heading);
            }

            $step = 4.0 * (0.9 + 0.2 * mt_rand() / mt_getrandmax());
            $lat += $step * sin($heading) / 111320.0;
            $lon += $step * cos($heading) / (111320.0 * cos(deg2rad($lat)));

            $positions[] = [
                round($lon + self::gauss(1.2) / (111320.0 * cos(deg2rad($lat))), 7),
                round($lat + self::gauss(1.2) / 111320.0, 7),
            ];
        }

        // Leave the generator unseeded again for whatever runs next.
        mt_srand();

        return $positions;
    }

    /** The route as a GPX 1.1 document with one track. */
    public static function gpx(int $points, int $seed = 1): string
    {
        $trackPoints = '';
        foreach (self::coordinates($points, $seed) as [$lon, $lat]) {
            $trackPoints .= sprintf('<trkpt lat="%.7f" lon="%.7f"/>', $lat, $lon);
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<gpx version="1.1" creator="Fixture" xmlns="http://www.topografix.com/GPX/1/1">'
            .'<trk><name>Test</name><trkseg>'.$trackPoints.'</trkseg></trk>'
            .'</gpx>';
    }

    /**
     * The value of a route map field holding this route as one line.
     *
     * @return array<string, mixed>
     */
    public static function mapState(int $points, int $seed = 1): array
    {
        return [
            'lat' => 50.85,
            'lng' => 5.69,
            'geojson' => [
                'type' => 'FeatureCollection',
                'features' => [[
                    'type' => 'Feature',
                    'properties' => [],
                    'geometry' => [
                        'type' => 'LineString',
                        'coordinates' => self::coordinates($points, $seed),
                    ],
                ]],
            ],
        ];
    }

    private static function gauss(float $sigma): float
    {
        $u1 = max(mt_rand() / mt_getrandmax(), 1e-12);
        $u2 = mt_rand() / mt_getrandmax();

        return $sigma * sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);
    }
}
