<?php

declare(strict_types=1);

use App\EventForm\Validation\MapHoldsShape;
use Illuminate\Support\Facades\Validator;

/** @return list<string> */
function mapHoldsShapeErrors(mixed $value): array
{
    $validator = Validator::make(['map' => $value], ['map' => [new MapHoldsShape]], [], ['map' => 'Positie']);

    return $validator->errors()->get('map');
}

test('a map with a point passes', function () {
    expect(mapHoldsShapeErrors([
        'lat' => 50.85, 'lng' => 5.69, 'zoom' => 15,
        'geojson' => ['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => [5.69, 50.85]]],
        ]],
    ]))->toBe([]);
});

test('a map that only keeps its centre and zoom counts as empty', function () {
    expect(mapHoldsShapeErrors([
        'lat' => 50.85, 'lng' => 5.69, 'zoom' => 15,
        'geojson' => ['type' => 'FeatureCollection', 'features' => []],
    ]))->toHaveCount(1);
});

test('a map without a geojson member counts as empty', function () {
    expect(mapHoldsShapeErrors(['lat' => 50.85, 'lng' => 5.69]))->toHaveCount(1);
});

test('a map state sent as a JSON string is read', function () {
    expect(mapHoldsShapeErrors(json_encode([
        'lat' => 50.85, 'lng' => 5.69,
        'geojson' => ['type' => 'FeatureCollection', 'features' => []],
    ])))->toHaveCount(1);
});

test('a genuinely empty value is left to required', function (mixed $value) {
    expect(mapHoldsShapeErrors($value))->toBe([]);
})->with([[null], [''], [[]]]);
