<?php

declare(strict_types=1);

/**
 * The intermediate stops in the form summary and the submission PDF: every
 * stop as its own block with its name, its point, its description and the
 * municipality determined from the point.
 */

use App\EventForm\Reporting\SubmissionReport;
use App\EventForm\Schema\Steps\LocatieVanHetEvenement2Step;
use App\EventForm\State\FormState;
use App\EventForm\Support\Tussenstops;
use App\Jobs\Submit\GenerateSubmissionPdf;
use App\Models\Municipality;
use App\Models\Zaak;
use App\Models\Zaaktype;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    if (config('database.default') === 'pgsql') {
        try {
            DB::statement('CREATE EXTENSION IF NOT EXISTS postgis;');
        } catch (Exception $e) {
            // PostGIS is available in the Docker container.
        }
    }

    // No basemap tiles in a test run.
    Http::fake(['*' => Http::response('', 404)]);
});

/** @return array<string, mixed> */
function tussenstopRapportKaart(float $lng, float $lat): array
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

/** @return array<string, mixed> */
function tussenstopRapportWaarden(): array
{
    return [
        'waarVindtHetEvenementPlaats' => ['route'],
        Tussenstops::FIELD => [
            'a1' => [
                Tussenstops::NAAM_FIELD => 'Rustpunt Molenweg',
                Tussenstops::LOCATIE_FIELD => tussenstopRapportKaart(0.5, 0.5),
                Tussenstops::OMSCHRIJVING_FIELD => 'Veertig wandelaars, water en fruit.',
            ],
            'a2' => [
                Tussenstops::NAAM_FIELD => 'Verzorgingspost Kerkplein',
                Tussenstops::LOCATIE_FIELD => tussenstopRapportKaart(2.5, 2.5),
                Tussenstops::OMSCHRIJVING_FIELD => 'Een tent van drie bij drie meter.',
            ],
        ],
    ];
}

/**
 * @return list<array{label: string, value: string, sub?: list<array{label: string, value: string}>}>
 */
function tussenstopRapportRijen(FormState $state): array
{
    $sections = app(SubmissionReport::class)->build($state, [LocatieVanHetEvenement2Step::make()]);

    return array_values(array_filter(
        $sections[0]['entries'] ?? [],
        fn (array $entry): bool => str_starts_with($entry['label'], 'Tussenstops — tussenstop'),
    ));
}

test('the summary shows every stop with the municipality determined from its point', function () {
    Municipality::factory()->create(['name' => 'Molengemeente', 'geometry' => json_encode(['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0], [0, 1], [1, 1], [1, 0], [0, 0]]]]])]);
    Municipality::factory()->create(['name' => 'Kerkgemeente', 'geometry' => json_encode(['type' => 'MultiPolygon', 'coordinates' => [[[[2, 2], [2, 3], [3, 3], [3, 2], [2, 2]]]]])]);

    $rijen = tussenstopRapportRijen(new FormState(values: tussenstopRapportWaarden()));

    expect(array_column($rijen, 'label'))->toBe(['Tussenstops — tussenstop 1', 'Tussenstops — tussenstop 2']);

    $eerste = collect($rijen[0]['sub'])->pluck('value', 'label')->all();
    expect($eerste['Naam van de tussenstop'])->toBe('Rustpunt Molenweg')
        ->and($eerste['Omschrijving van de tussenstop'])->toBe('Veertig wandelaars, water en fruit.')
        ->and($eerste['Gemeente van de tussenstop'])->toBe('Molengemeente')
        ->and(collect($rijen[1]['sub'])->pluck('value', 'label')->get('Gemeente van de tussenstop'))->toBe('Kerkgemeente');
});

test('the summary leaves the stops out once the event is no longer on a route', function () {
    $state = new FormState(values: ['waarVindtHetEvenementPlaats' => ['buiten']] + tussenstopRapportWaarden());

    expect(tussenstopRapportRijen($state))->toBe([]);
});

test('a stop whose point the map cannot show still reports, without a broken map', function () {
    $waarden = tussenstopRapportWaarden();
    $waarden[Tussenstops::FIELD]['a1'][Tussenstops::LOCATIE_FIELD]['geojson']['features'][0]['geometry']['coordinates'] = [0.5, 90.0];
    $waarden[Tussenstops::FIELD]['a2'][Tussenstops::LOCATIE_FIELD]['geojson']['features'][0]['geometry']['coordinates'] = [2.5];

    $rijen = tussenstopRapportRijen(new FormState(values: $waarden));

    expect(array_column($rijen, 'label'))->toBe(['Tussenstops — tussenstop 1', 'Tussenstops — tussenstop 2'])
        ->and(collect($rijen[0]['sub'])->pluck('value', 'label')->get('Naam van de tussenstop'))->toBe('Rustpunt Molenweg');
});

test('the submission PDF shows the stops with the municipality stored at submission', function () {
    Bus::fake();
    Storage::fake('local');

    // The municipalities were determined at submission and stored in the
    // snapshot; none exist now, so only the stored outcome can name them.
    $state = new FormState(values: tussenstopRapportWaarden());
    $state->setVariable(Tussenstops::BEPAALD_VARIABLE, [
        ['naam' => 'Rustpunt Molenweg', 'omschrijving' => 'Veertig wandelaars, water en fruit.', 'lng' => 0.5, 'lat' => 0.5, 'gemeenten' => [['brk_identification' => 'GM9101', 'name' => 'Molengemeente']]],
        ['naam' => 'Verzorgingspost Kerkplein', 'omschrijving' => 'Een tent van drie bij drie meter.', 'lng' => 2.5, 'lat' => 2.5, 'gemeenten' => [['brk_identification' => 'GM9102', 'name' => 'Kerkgemeente']]],
    ]);

    $zaak = Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create()->id,
        'form_state_snapshot' => $state->toSnapshot(),
    ]);

    (new GenerateSubmissionPdf($zaak))->handle();

    $pdfBytes = Storage::disk('local')->get(sprintf('zaken/%s/aanvraagformulier.pdf', $zaak->id));

    $tekst = '';
    if (preg_match_all('/stream\s*\n(.*?)\nendstream/s', $pdfBytes, $matches)) {
        foreach ($matches[1] as $stream) {
            $decompressed = @gzuncompress($stream);
            if ($decompressed !== false) {
                $tekst .= str_replace("\x00", '', $decompressed);
            }
        }
    }

    foreach (['Rustpunt Molenweg', 'Verzorgingspost Kerkplein', 'Molengemeente', 'Kerkgemeente', 'Gemeente van de tussenstop'] as $waarde) {
        expect(str_contains($tekst, $waarde))->toBeTrue("verwacht '{$waarde}' in de PDF");
    }
});
