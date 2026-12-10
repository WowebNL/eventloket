<?php

use App\Models\Archiving\DestructionList;
use App\Models\Archiving\DestructionListItem;
use App\Models\Archiving\DestructionReport;
use Illuminate\Support\Facades\Http;

const ENRICH_RESULTAAT = 'https://selectielijst.openzaak.nl/api/v1/resultaten/cc5ae4e3-a9e6-4386-bcee-46be4986a829';

beforeEach(function () {
    config()->set('services.selectielijst.base_url', 'https://selectielijst.openzaak.nl/api/v1/');

    Http::fake([
        ENRICH_RESULTAAT => Http::response([
            'url' => ENRICH_RESULTAAT,
            'procesType' => null,
            'volledigNummer' => '11.1',
            'naam' => 'Verleend',
        ]),
        '*' => Http::response(['detail' => 'Not found'], 404),
    ]);
});

test('items on lists without a report get the readable reference', function () {
    $item = DestructionListItem::factory()->create(['selectielijstklasse' => ENRICH_RESULTAAT]);

    $this->artisan('archiving:enrich-selectielijst-references')
        ->expectsOutputToContain('Enriched 1 item(s); 0 item(s) without an answer')
        ->assertSuccessful();

    expect($item->refresh()->selectielijst_resultaat_nummer)->toBe('11.1')
        ->and($item->selectielijst_resultaat_naam)->toBe('Verleend')
        ->and($item->selectielijst_procestype_nummer)->toBeNull();
});

test('items that are reported, already enriched or without a selectielijst class are left alone', function () {
    $reportedList = DestructionList::factory()->create();
    $report = DestructionReport::factory()->create(['municipality_id' => $reportedList->municipality_id]);
    $reportedList->update(['destruction_report_id' => $report->id]);

    $reported = DestructionListItem::factory()->create([
        'destruction_list_id' => $reportedList->id,
        'selectielijstklasse' => ENRICH_RESULTAAT,
    ]);
    $enriched = DestructionListItem::factory()->create([
        'selectielijstklasse' => ENRICH_RESULTAAT,
        'selectielijst_resultaat_nummer' => '1.1',
        'selectielijst_resultaat_naam' => 'Ingericht',
    ]);
    DestructionListItem::factory()->create(['selectielijstklasse' => null]);

    $this->artisan('archiving:enrich-selectielijst-references')
        ->expectsOutputToContain('Enriched 0 item(s)')
        ->assertSuccessful();

    expect($reported->refresh()->selectielijst_resultaat_nummer)->toBeNull()
        ->and($enriched->refresh()->selectielijst_resultaat_nummer)->toBe('1.1');

    Http::assertNothingSent();
});

test('an item without an answer stays as it is', function () {
    $item = DestructionListItem::factory()->create([
        'selectielijstklasse' => 'https://selectielijst.openzaak.nl/api/v1/resultaten/0f3b5c1d-7a8e-4f2b-9c6d-1e2f3a4b5c6d',
    ]);

    $this->artisan('archiving:enrich-selectielijst-references')
        ->expectsOutputToContain('Enriched 0 item(s); 1 item(s) without an answer')
        ->assertSuccessful();

    expect($item->refresh()->selectielijst_resultaat_nummer)->toBeNull();
});

test('a dry run only counts', function () {
    DestructionListItem::factory()->count(2)->create(['selectielijstklasse' => ENRICH_RESULTAAT]);

    $this->artisan('archiving:enrich-selectielijst-references', ['--dry-run' => true])
        ->expectsOutputToContain('2 item(s) without a selectielijst reference.')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(DestructionListItem::query()->whereNotNull('selectielijst_resultaat_nummer')->count())->toBe(0);
});
