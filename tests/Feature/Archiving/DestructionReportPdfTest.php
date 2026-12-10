<?php

use App\Enums\DestructionReportType;
use App\Models\Archiving\DestructionReport;
use App\Models\Municipality;
use App\Services\Archiving\DestructionReportPdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Canvas;
use Dompdf\Frame;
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

test('a stored selectielijst reference is shown instead of the url', function () {
    $report = zakenReport($this->municipality, [zakenReportItem([
        'selectielijst_resultaat_nummer' => '11.1',
        'selectielijst_resultaat_naam' => 'Verleend',
        'selectielijst_procestype_nummer' => 11,
        'selectielijst_procestype_naam' => 'Verlenen vergunning',
        'selectielijst_procestype_jaar' => 2020,
    ])]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain('Vergunning verleend')
        ->toContain('Resultaat 11.1 Verleend')
        ->toContain('Procestype 11 Verlenen vergunning (selectielijst 2020)')
        ->not->toContain('<span class="reference">')
        ->not->toContain('selectielijst.example.com');
});

test('a stored procestype without a year is shown without one', function () {
    $report = zakenReport($this->municipality, [zakenReportItem([
        'selectielijst_resultaat_nummer' => '11.1',
        'selectielijst_resultaat_naam' => 'Verleend',
        'selectielijst_procestype_nummer' => 11,
        'selectielijst_procestype_naam' => 'Verlenen vergunning',
    ])]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain('Procestype 11 Verlenen vergunning')
        ->not->toContain('Verlenen vergunning (selectielijst');
});

test('a stored reference without a procestype shows only the resultaat', function () {
    $report = zakenReport($this->municipality, [zakenReportItem([
        'selectielijst_resultaat_nummer' => '11.1',
        'selectielijst_resultaat_naam' => 'Verleend',
        'selectielijst_procestype_nummer' => null,
        'selectielijst_procestype_naam' => null,
    ])]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain('Resultaat 11.1 Verleend')
        ->not->toContain('Procestype')
        ->not->toContain('<span class="reference">');
});

test('items with and without a stored reference can share a report', function () {
    $report = zakenReport($this->municipality, [
        zakenReportItem(['selectielijst_resultaat_nummer' => '11.1', 'selectielijst_resultaat_naam' => 'Verleend']),
        // A report written before references were stored has no such keys.
        zakenReportItem(['zaaknummer' => 'ZAAK-2024-000124']),
    ]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain('Resultaat 11.1 Verleend')
        ->toContain('<span class="reference">https://selectielijst.example.com/api/v1/resultaten/8af64c99-a168-40dd-8afd-9fbe0597b6dc</span>');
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

/**
 * Renders the report with dompdf and returns, for every text fragment, how far
 * it sticks out past the right edge of the page and past its own table cell.
 *
 * @return array{page: list<string>, cell: list<string>, fragments: int}
 */
function measureReportOverflow(DestructionReport $report): array
{
    $overflow = ['page' => [], 'cell' => [], 'fragments' => 0];
    $tolerance = 0.5;

    $dompdf = Pdf::loadView('pdf.destruction-report', ['report' => $report])
        // The paper of the stored PDF is covered by the MediaBox test; this one
        // checks that the table fits on that paper.
        ->setPaper('a4', 'landscape')
        ->getDomPDF();

    $dompdf->setCallbacks([[
        'event' => 'end_frame',
        'f' => function (Frame $frame, Canvas $canvas) use (&$overflow, $tolerance): void {
            if (! $frame->is_text_node() || trim($frame->get_text()) === '') {
                return;
            }

            $overflow['fragments']++;
            $text = trim($frame->get_text());
            $right = $frame->get_position('x') + $frame->get_margin_width();

            if ($right > $canvas->get_width() + $tolerance) {
                $overflow['page'][] = sprintf('%s (right %.2f, page %.2f)', $text, $right, $canvas->get_width());
            }

            $cell = $frame->get_parent();
            while ($cell && ! in_array($cell->get_node()->nodeName, ['td', 'th'], true)) {
                $cell = $cell->get_parent();
            }

            if (! $cell) {
                return;
            }

            $box = $cell->get_padding_box();

            if ($frame->get_position('x') < $box['x'] - $tolerance || $right > $box['x'] + $box['w'] + $tolerance) {
                $overflow['cell'][] = sprintf('%s (right %.2f, cell %.2f)', $text, $right, $box['x'] + $box['w']);
            }
        },
    ]]);

    $dompdf->render();

    return $overflow;
}

test('long values stay within the page and within their own cell', function (DestructionReportType $type) {
    $longWord = str_repeat('Zonderspatie', 6);

    $report = DestructionReport::factory()->create([
        'municipality_id' => $this->municipality->id,
        'type' => $type,
        'items' => [
            zakenReportItem([
                'zaaknummer' => 'ZAAK-2024-0000000000123456789',
                'zaaktype' => 'Zaaktype'.$longWord,
                'naam_evenement' => 'Evenement'.$longWord,
                'zgw_connection' => 'Koppeling'.$longWord,
                'selectielijstklasse' => 'https://selectielijst.example.com/api/v1/resultaten/8af64c99-a168-40dd-8afd-9fbe0597b6dc',
            ]),
            zakenReportItem(),
            zakenReportItem([
                'zaaknummer' => 'ZAAK-2024-000125',
                'selectielijst_resultaat_nummer' => '11.1.10',
                'selectielijst_resultaat_naam' => 'Resultaat'.$longWord,
                'selectielijst_procestype_nummer' => 11,
                'selectielijst_procestype_naam' => 'Procestype'.$longWord,
                'selectielijst_procestype_jaar' => 2020,
            ]),
        ],
        'total_count' => 3,
        'deleted_count' => 3,
    ]);

    $overflow = measureReportOverflow($report);

    expect($overflow['fragments'])->toBeGreaterThan(0)
        ->and($overflow['page'])->toBe([])
        ->and($overflow['cell'])->toBe([]);
})->with([
    'zaken' => DestructionReportType::Zaakdata,
    'eventloket data' => DestructionReportType::EventloketData,
]);

test('the archiefactiedatum and bewaartermijn are shown in a readable form', function () {
    $report = zakenReport($this->municipality, [
        zakenReportItem(['archiefactiedatum' => '2024-01-31', 'bewaartermijn' => 'P1Y6M']),
        zakenReportItem(['zaaknummer' => 'ZAAK-2024-000124', 'archiefactiedatum' => '2024-02-30', 'bewaartermijn' => 'P1DT12H']),
        zakenReportItem(['zaaknummer' => 'ZAAK-2024-000125', 'archiefactiedatum' => null, 'bewaartermijn' => null]),
    ]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    expect($html)->toContain('<td>31-01-2024</td>')
        ->toContain('<td>1 jaar en 6 maanden</td>')
        ->not->toContain('<td>2024-01-31</td>')
        ->not->toContain('<td>P1Y6M</td>')
        // Values that cannot be read are shown as they were stored.
        ->toContain('<td>2024-02-30</td>')
        ->toContain('<td>P1DT12H</td>');
});

test('the destroyed at moment of eventloket data is shown with its time, or as stored', function () {
    $report = DestructionReport::factory()->create([
        'municipality_id' => $this->municipality->id,
        'type' => DestructionReportType::EventloketData,
        'items' => [
            zakenReportItem(['destroyed_at' => '2026-03-05T14:07:00+01:00']),
            zakenReportItem(['zaaknummer' => 'ZAAK-2024-000124', 'destroyed_at' => null]),
        ],
        'total_count' => 2,
        'destruction_date' => '2025-01-01 09:00:00',
    ]);

    $html = view('pdf.destruction-report', ['report' => $report])->render();

    // A missing moment stays empty instead of becoming the current time.
    expect($html)->toContain('<td>05-03-2026 14:07</td>')
        ->not->toContain('<td>'.now()->format('d-m-Y H:i').'</td>');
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
