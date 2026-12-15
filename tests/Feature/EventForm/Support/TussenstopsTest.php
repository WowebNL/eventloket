<?php

declare(strict_types=1);

/**
 * Intermediate stops on a route: the municipality of each stop is determined
 * from its point with the same intersect lookup that resolves a route, the
 * outcome is stored at submission, and a doorkomst deelzaak gets the stops in
 * its own municipality.
 */

use App\EventForm\State\FormState;
use App\EventForm\Support\Tussenstops;
use App\Models\Municipality;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    if (config('database.default') === 'pgsql') {
        try {
            DB::statement('CREATE EXTENSION IF NOT EXISTS postgis;');
        } catch (Exception $e) {
            // PostGIS is available in the Docker container.
        }
    }
});

function tussenstopsSquare(float $from, float $to): string
{
    return json_encode(['type' => 'MultiPolygon', 'coordinates' => [[[[$from, $from], [$from, $to], [$to, $to], [$to, $from], [$from, $from]]]]]);
}

/**
 * Two neighbouring municipalities that overlap in a narrow strip (x from 0.9
 * to 1), plus a third one further away. The strip stands in for a point on a
 * shared border: whether a point exactly on an edge intersects both shapes
 * differs between the database engines, a point inside both does not.
 */
function tussenstopsGemeenten(): void
{
    Municipality::factory()->create(['name' => 'Westgemeente', 'brk_identification' => 'GM9001', 'geometry' => json_encode(['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0], [0, 2], [1, 2], [1, 0], [0, 0]]]]])]);
    Municipality::factory()->create(['name' => 'Oostgemeente', 'brk_identification' => 'GM9002', 'geometry' => json_encode(['type' => 'MultiPolygon', 'coordinates' => [[[[0.9, 0], [0.9, 2], [2, 2], [2, 0], [0.9, 0]]]]])]);
    Municipality::factory()->create(['name' => 'Verregemeente', 'brk_identification' => 'GM9003', 'geometry' => tussenstopsSquare(5, 6)]);
}

/** @return array<string, mixed> */
function tussenstopPunt(float $lng, float $lat): array
{
    return [
        'lat' => $lat,
        'lng' => $lng,
        'zoom' => 15,
        'geojson' => [
            'type' => 'FeatureCollection',
            'features' => [['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => [$lng, $lat]]]],
        ],
    ];
}

/**
 * @param  list<array{0: string, 1: array<string, mixed>|null, 2: string}>  $stops  naam, kaart, omschrijving
 */
function tussenstopsState(array $stops, array $kinds = ['route']): FormState
{
    $rows = [];
    foreach ($stops as $i => [$naam, $kaart, $omschrijving]) {
        $rows["row-{$i}"] = [
            Tussenstops::NAAM_FIELD => $naam,
            Tussenstops::LOCATIE_FIELD => $kaart,
            Tussenstops::OMSCHRIJVING_FIELD => $omschrijving,
        ];
    }

    return new FormState(values: [
        'waarVindtHetEvenementPlaats' => $kinds,
        Tussenstops::FIELD => $rows,
    ]);
}

test('the municipality of a stop is determined from its point', function () {
    tussenstopsGemeenten();

    $stops = Tussenstops::determine(tussenstopsState([
        ['Rustpunt', tussenstopPunt(0.5, 0.5), 'Twintig lopers, water en fruit.'],
        ['Verzorgingspost', tussenstopPunt(5.5, 5.5), 'Een tafel met drinken.'],
    ]));

    expect($stops)->toHaveCount(2)
        ->and($stops[0]['naam'])->toBe('Rustpunt')
        ->and($stops[0]['omschrijving'])->toBe('Twintig lopers, water en fruit.')
        ->and($stops[0]['gemeenten'])->toBe([['brk_identification' => 'GM9001', 'name' => 'Westgemeente']])
        ->and($stops[1]['gemeenten'])->toBe([['brk_identification' => 'GM9003', 'name' => 'Verregemeente']]);
});

test('a stop that lies in two municipalities lists both', function () {
    tussenstopsGemeenten();

    $stops = Tussenstops::determine(tussenstopsState([['Grens', tussenstopPunt(0.95, 1), 'Op de grens.']]));

    expect(array_column($stops[0]['gemeenten'], 'brk_identification'))->toBe(['GM9002', 'GM9001']);
});

test('a stop outside every municipality has no municipality', function () {
    tussenstopsGemeenten();

    $stops = Tussenstops::determine(tussenstopsState([['Buiten', tussenstopPunt(10, 10), 'Ver weg.']]));

    expect($stops[0]['gemeenten'])->toBe([])
        ->and(Tussenstops::gemeenteNamen($stops[0]))->toBe('Niet bepaald (buiten de gemeenten die Eventloket gebruiken)');
});

test('a stop without a point is kept, without a municipality', function () {
    tussenstopsGemeenten();

    $stops = Tussenstops::determine(tussenstopsState([['Zonder punt', null, 'Nog geen punt.']]));

    expect($stops)->toHaveCount(1)
        ->and($stops[0]['lng'])->toBeNull()
        ->and($stops[0]['gemeenten'])->toBe([]);
});

test('stops of a route that is no longer ticked are left out', function () {
    tussenstopsGemeenten();

    $state = tussenstopsState([['Rustpunt', tussenstopPunt(0.5, 0.5), 'Water.']], kinds: ['buiten']);

    expect(Tussenstops::rows($state))->toBe([])
        ->and(Tussenstops::determine($state))->toBe([]);
});

test('storing replaces whatever the state held, and the stored outcome is read back', function () {
    tussenstopsGemeenten();

    $state = tussenstopsState([['Rustpunt', tussenstopPunt(0.5, 0.5), 'Water.']]);
    $state->setVariable(Tussenstops::BEPAALD_VARIABLE, [[
        'naam' => 'Rustpunt',
        'omschrijving' => 'Water.',
        'lng' => 0.5,
        'lat' => 0.5,
        'gemeenten' => [['brk_identification' => 'GM9003', 'name' => 'Verregemeente']],
    ]]);

    Tussenstops::storeDetermined($state);

    $stored = $state->get(Tussenstops::BEPAALD_VARIABLE);
    expect($stored[0]['gemeenten'])->toBe([['brk_identification' => 'GM9001', 'name' => 'Westgemeente']])
        ->and(Tussenstops::submitted($state))->toEqual($stored);
});

test('a submitted snapshot is read from the stored outcome, not determined again', function () {
    // No municipalities exist, so determining again would find none.
    $state = new FormState(values: [Tussenstops::BEPAALD_VARIABLE => [[
        'naam' => 'Rustpunt',
        'omschrijving' => 'Water.',
        'lng' => 0.5,
        'lat' => 0.5,
        'gemeenten' => [['brk_identification' => 'GM9001', 'name' => 'Westgemeente']],
    ]]]);

    expect(Tussenstops::submitted($state)[0]['gemeenten'])
        ->toBe([['brk_identification' => 'GM9001', 'name' => 'Westgemeente']]);
});

test('only the stops in a municipality are selected for it', function () {
    tussenstopsGemeenten();

    $stops = Tussenstops::determine(tussenstopsState([
        ['West', tussenstopPunt(0.5, 0.5), 'In het westen.'],
        ['Oost', tussenstopPunt(1.5, 0.5), 'In het oosten.'],
        ['Grens', tussenstopPunt(0.95, 1), 'Op de grens.'],
    ]));

    expect(array_column(Tussenstops::inMunicipality($stops, 'GM9002'), 'naam'))->toBe(['Oost', 'Grens'])
        ->and(Tussenstops::inMunicipality($stops, 'GM9003'))->toBe([])
        ->and(Tussenstops::inMunicipality($stops, null))->toBe([]);
});

test('a state with more stops than the form allows is cut off at the maximum', function () {
    $stops = array_fill(0, Tussenstops::MAX + 5, ['Rustpunt', null, 'Water.']);

    expect(Tussenstops::rows(tussenstopsState($stops)))->toHaveCount(Tussenstops::MAX);
});

test('the toelichting keeps the name of a stop on one line', function () {
    $toelichting = Tussenstops::toelichting([
        ['naam' => "Rustpunt\nbij de   molen ", 'omschrijving' => "Water\r\nen fruit.", 'lng' => 0.5, 'lat' => 0.5, 'gemeenten' => []],
    ]);

    expect($toelichting)->toBe("Tussenstops van de route in deze gemeente:\n- Rustpunt bij de molen: Water en fruit.");
});

test('a point that the map cannot show gives no coordinates', function (mixed $coordinates) {
    $kaart = ['geojson' => ['type' => 'FeatureCollection', 'features' => [
        ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => $coordinates]],
    ]]];

    expect(Tussenstops::point($kaart))->toBeNull();
})->with([
    'no coordinates' => [null],
    'text instead of numbers' => [['0.5', '0.5']],
    'longitude beyond 180' => [[181.0, 0.5]],
    'latitude of a pole' => [[0.5, -90.0]],
]);

test('the toelichting lists the stops and stays within the ZGW limit', function () {
    $stop = fn (string $naam, string $omschrijving): array => ['naam' => $naam, 'omschrijving' => $omschrijving, 'lng' => 1.0, 'lat' => 1.0, 'gemeenten' => []];

    expect(Tussenstops::toelichting([]))->toBeNull()
        ->and(Tussenstops::toelichting([$stop('Rustpunt', "Water\nen fruit.")]))
        ->toBe("Tussenstops van de route in deze gemeente:\n- Rustpunt: Water en fruit.");

    $long = Tussenstops::toelichting([$stop('Rustpunt', str_repeat('lange omschrijving ', 100))]);
    expect(mb_strlen($long))->toBeLessThanOrEqual(Tussenstops::TOELICHTING_MAX)
        ->and($long)->toEndWith('(ingekort, zie de aanvraag voor de volledige omschrijving)');
});

test('the point is the first point feature on the map', function () {
    expect(Tussenstops::point(tussenstopPunt(5.69, 50.85)))->toBe([5.69, 50.85])
        ->and(Tussenstops::point(json_encode(tussenstopPunt(5.69, 50.85))))->toBe([5.69, 50.85])
        ->and(Tussenstops::point(['lat' => 50.85, 'lng' => 5.69, 'zoom' => 11]))->toBeNull()
        ->and(Tussenstops::point(null))->toBeNull();
});
