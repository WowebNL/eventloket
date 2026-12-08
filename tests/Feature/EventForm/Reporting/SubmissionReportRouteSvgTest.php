<?php

declare(strict_types=1);

/**
 * The map in the summary and the PDF is a 512 px SVG. A route recorded once
 * per second puts many positions on the same pixel; those are left out of the
 * drawn line, which changes nothing that can be seen but keeps a route of tens
 * of thousands of positions from exhausting the memory.
 */

use App\EventForm\Reporting\SubmissionReport;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\SyntheticRoute;

beforeEach(function () {
    // No basemap: a test must never reach the tile service.
    Http::fake(['*' => Http::response('', 404)]);
});

function invokeReport(string $method, mixed ...$arguments): mixed
{
    $report = app(SubmissionReport::class);

    return (new ReflectionMethod($report, $method))->invoke($report, ...$arguments);
}

/** @return list<array{0: float, 1: float}> */
function pathPoints(string $svg): array
{
    preg_match('/<path d="([^"]+)" fill="none"/', $svg, $match);
    preg_match_all('/[ML](-?[\d.]+) (-?[\d.]+)/', $match[1] ?? '', $points, PREG_SET_ORDER);

    return array_map(fn (array $point): array => [(float) $point[1], (float) $point[2]], $points);
}

test('a line leaves out points within half a pixel of the last point drawn', function () {
    $points = [[10.0, 10.0], [10.2, 10.1], [10.4, 10.3], [10.6, 10.3], [10.7, 10.4], [20.0, 20.0], [20.1, 20.1]];

    expect(pathPoints(invokeReport('svgLine', $points)))
        ->toBe([[10.0, 10.0], [10.6, 10.3], [20.0, 20.0], [20.1, 20.1]]);
});

test('a line whose points are at least half a pixel apart is drawn unchanged', function () {
    $points = [[0.0, 0.0], [0.5, 0.0], [0.5, 0.5], [3.25, 7.75], [3.25, 8.25]];

    expect(pathPoints(invokeReport('svgLine', $points)))->toBe($points);
});

test('a route of 50,000 points is drawn from the start to the end with far fewer points', function () {
    $coordinates = SyntheticRoute::coordinates(50000);
    $geojson = ['type' => 'FeatureCollection', 'features' => [
        ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'LineString', 'coordinates' => $coordinates]],
    ]];

    $html = invokeReport('renderGeoJsonSvg', $geojson);

    preg_match('/base64,([^"]+)/', (string) $html, $match);
    $drawn = pathPoints((string) base64_decode($match[1]));

    expect(count($drawn))->toBeGreaterThan(100)
        ->and(count($drawn))->toBeLessThan(10000);

    // Consecutive points drawn are never both within half a pixel, apart from
    // the last one, which is always kept.
    $smallestStep = INF;
    for ($index = 1; $index < count($drawn) - 1; $index++) {
        $step = max(abs($drawn[$index][0] - $drawn[$index - 1][0]), abs($drawn[$index][1] - $drawn[$index - 1][1]));
        $smallestStep = min($smallestStep, $step);
    }

    expect($smallestStep)->toBeGreaterThanOrEqual(0.5);
});
