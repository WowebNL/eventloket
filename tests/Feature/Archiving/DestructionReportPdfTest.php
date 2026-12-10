<?php

use App\Enums\DestructionReportType;
use App\Models\Archiving\DestructionReport;
use App\Models\Municipality;
use App\Services\Archiving\DestructionReportPdf;
use Illuminate\Support\Facades\Storage;

/**
 * The destruction report is permanent evidence, so its PDF has to show every
 * column in full: landscape paper, a fixed table layout and values that wrap
 * inside their own column.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->municipality = Municipality::factory()->create(['brk_identification' => 'GM0935']);
});

function zakenReportItem(array $overrides = []): array
{
    return array_merge([
        'zaaknummer' => 'ZAAK-2024-000123',
        'zaaktype' => 'Evenementenvergunning groot evenement met verkeersmaatregelen',
        'naam_evenement' => 'Testevenement met een opvallend lange naam voor de kolombreedte',
        'zgw_zaak_url' => 'https://zaken.example.com/zaken/api/v1/zaken/0b7c7a5e-2f7d-4b8e-9a51-6c1d2f3e4a5b',
        'zgw_connection' => 'main',
        'archiefnominatie' => 'vernietigen',
        'archiefactiedatum' => '2024-01-31',
        'selectielijstklasse' => 'https://selectielijst.example.com/api/v1/resultaten/8af64c99-a168-40dd-8afd-9fbe0597b6dc',
        'selectielijst_categorie' => 'Vergunning verleend',
        'bewaartermijn' => 'P10Y',
        'brondatum_archiefprocedure' => 'afgehandeld',
        'status' => 'deleted',
        'failure_reason' => null,
        'destroyed_at' => now()->toIso8601String(),
    ], $overrides);
}

function zakenReport(Municipality $municipality, array $items): DestructionReport
{
    return DestructionReport::factory()->create([
        'municipality_id' => $municipality->id,
        'type' => DestructionReportType::Zaakdata,
        'items' => $items,
        'total_count' => count($items),
        'deleted_count' => count($items),
    ]);
}

test('the pdf is rendered on landscape a4', function (DestructionReportType $type) {
    $report = DestructionReport::factory()->create([
        'municipality_id' => $this->municipality->id,
        'type' => $type,
        'items' => [zakenReportItem()],
        'total_count' => 1,
        'deleted_count' => 1,
    ]);

    app(DestructionReportPdf::class)->store($report);

    $pdf = Storage::disk('local')->get($report->refresh()->pdf_path);

    // A4 landscape in points: 841.89 wide, 595.28 high.
    expect($pdf)->toMatch('/\/MediaBox \[0\.000 0\.000 841\.890 595\.280\]/');
})->with([
    'zaken' => DestructionReportType::Zaakdata,
    'eventloket data' => DestructionReportType::EventloketData,
]);

test('both item tables use a fixed layout with wrapping cells', function (DestructionReportType $type) {
    $report = DestructionReport::factory()->create([
        'municipality_id' => $this->municipality->id,
        'type' => $type,
        'items' => [zakenReportItem()],
        'total_count' => 1,
    ]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain('table-layout: fixed')
        ->toContain('overflow-wrap: break-word')
        ->toContain('<table class="items">')
        ->toContain('<th style="width: ');
})->with([
    'zaken' => DestructionReportType::Zaakdata,
    'eventloket data' => DestructionReportType::EventloketData,
]);

test('a selectielijst url is shown as a small reference that may break anywhere', function () {
    $report = zakenReport($this->municipality, [zakenReportItem()]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain('Vergunning verleend')
        ->toContain('<span class="reference">https://selectielijst.example.com/api/v1/resultaten/8af64c99-a168-40dd-8afd-9fbe0597b6dc</span>')
        ->toContain('word-break: break-all');
});

test('a zaak without a selectielijst reference shows only the category', function () {
    $item = zakenReportItem(['selectielijstklasse' => null]);
    $legacyItem = zakenReportItem(['zaaknummer' => 'ZAAK-2024-000124']);
    unset($legacyItem['selectielijstklasse']);

    $report = zakenReport($this->municipality, [$item, $legacyItem]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain('ZAAK-2024-000123')
        ->toContain('ZAAK-2024-000124')
        ->toContain('Vergunning verleend')
        ->not->toContain('<span class="reference">');
});

test('a report with long values still renders to a pdf', function () {
    $report = zakenReport($this->municipality, [
        zakenReportItem([
            'naam_evenement' => str_repeat('Evenementnaamzonderspaties', 6),
            'selectielijstklasse' => 'https://selectielijst.example.com/api/v1/resultaten/'.str_repeat('0123456789abcdef', 8),
        ]),
    ]);

    app(DestructionReportPdf::class)->store($report);

    expect(Storage::disk('local')->get($report->refresh()->pdf_path))->toStartWith('%PDF-');
});

test('the counts line uses singular and plural forms', function (int $total, string $expected) {
    $report = zakenReport($this->municipality, array_fill(0, $total, zakenReportItem()));

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain($expected);
})->with([
    'one' => [1, '1 zaak totaal, 1 vernietigd'],
    'several' => [3, '3 zaken totaal, 3 vernietigd'],
    'none' => [0, '0 zaken totaal, 0 vernietigd'],
]);

test('the eventloket data counts line uses singular and plural forms', function (int $total, string $expected) {
    $report = DestructionReport::factory()->create([
        'municipality_id' => $this->municipality->id,
        'type' => DestructionReportType::EventloketData,
        'items' => [],
        'total_count' => $total,
    ]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain($expected)
        ->not->toContain($total === 1 ? '1 zaken' : 'zaak<');
})->with([
    'one' => [1, '1 zaak'],
    'several' => [4, '4 zaken'],
]);
