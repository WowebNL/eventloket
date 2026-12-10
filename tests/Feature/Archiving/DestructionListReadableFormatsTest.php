<?php

use App\Enums\ArchiveRole;
use App\Enums\DestructionReportType;
use App\Enums\Role;
use App\Filament\Municipality\Clusters\Archiving\Resources\DestructionListResource\Pages\EditDestructionList;
use App\Filament\Municipality\Clusters\Archiving\Resources\DestructionListResource\Pages\ListDestructionLists;
use App\Filament\Municipality\Clusters\Archiving\Resources\DestructionListResource\Pages\ViewDestructionList;
use App\Filament\Municipality\Clusters\Archiving\Resources\DestructionListResource\RelationManagers\ItemsRelationManager;
use App\Filament\Municipality\Clusters\Archiving\Resources\DestructionReportResource\Pages\ListDestructionReports;
use App\Filament\Municipality\Clusters\Archiving\Resources\DestructionReportResource\Pages\ViewDestructionReport;
use App\Models\Archiving\DestructionList;
use App\Models\Archiving\DestructionListItem;
use App\Models\Archiving\DestructionReport;
use App\Models\Municipality;
use App\Models\User;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

/**
 * The archive screens show the archiefactiedatum, the bewaartermijn and the
 * archive moments in the same readable form as the destruction report.
 */
beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('municipality'));

    $this->municipality = Municipality::factory()->create();

    $this->coordinator = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($this->coordinator, ['archive_role' => ArchiveRole::Coordinator->value]);

    $this->actingAs($this->coordinator);
    Filament::setTenant($this->municipality);
    Filament::bootCurrentPanel();
});

test('list items show the archiefactiedatum as a date and the bewaartermijn in words', function () {
    $list = DestructionList::factory()->create(['municipality_id' => $this->municipality->id]);

    $readable = DestructionListItem::factory()->create([
        'destruction_list_id' => $list->id,
        'archiefactiedatum' => '2024-01-31',
        'bewaartermijn' => 'P1Y6M',
    ]);
    $unreadable = DestructionListItem::factory()->create([
        'destruction_list_id' => $list->id,
        'archiefactiedatum' => '2024-06-15',
        'bewaartermijn' => 'P1DT12H',
    ]);

    livewire(ItemsRelationManager::class, [
        'ownerRecord' => $list,
        'pageClass' => EditDestructionList::class,
    ])
        ->assertTableColumnFormattedStateSet('archiefactiedatum', '31-01-2024', $readable)
        ->assertTableColumnFormattedStateSet('bewaartermijn', '1 jaar en 6 maanden', $readable)
        ->assertTableColumnFormattedStateSet('archiefactiedatum', '15-06-2024', $unreadable)
        // A value that cannot be read is shown as stored.
        ->assertTableColumnFormattedStateSet('bewaartermijn', 'P1DT12H', $unreadable);
});

test('the bewaartermijn column is shown by default and can still be hidden', function () {
    $list = DestructionList::factory()->create(['municipality_id' => $this->municipality->id]);
    DestructionListItem::factory()->create([
        'destruction_list_id' => $list->id,
        'bewaartermijn' => 'P10Y',
    ]);

    $component = livewire(ItemsRelationManager::class, [
        'ownerRecord' => $list,
        'pageClass' => EditDestructionList::class,
    ])
        ->assertCanRenderTableColumn('bewaartermijn')
        ->assertSee('10 jaar');

    $column = $component->instance()->getTable()->getColumn('bewaartermijn');

    expect($column->isToggleable())->toBeTrue()
        ->and($column->isToggledHiddenByDefault())->toBeFalse();
});

test('destruction list moments use the application date-time format', function () {
    $list = DestructionList::factory()->create([
        'municipality_id' => $this->municipality->id,
        'created_by_user_id' => $this->coordinator->id,
        'created_at' => '2026-03-05 14:07:00',
    ]);

    livewire(ListDestructionLists::class)
        ->assertTableColumnFormattedStateSet('created_at', '05-03-2026 14:07', $list);

    livewire(ViewDestructionList::class, ['record' => $list->getRouteKey()])
        ->assertSee('05-03-2026 14:07')
        ->assertDontSee('Mar 5, 2026');
});

test('destruction list review and confirmation moments use the application date-time format', function () {
    $list = DestructionList::factory()->create([
        'municipality_id' => $this->municipality->id,
        'created_by_user_id' => $this->coordinator->id,
        'reviewed_at' => '2026-03-06 09:15:00',
        'confirmed_at' => '2026-03-07 16:42:00',
    ]);

    livewire(ViewDestructionList::class, ['record' => $list->getRouteKey()])
        ->assertSee('06-03-2026 09:15')
        ->assertSee('07-03-2026 16:42')
        ->assertDontSee('Mar 6, 2026')
        ->assertDontSee('Mar 7, 2026');
});

test('destruction report moments use the application date-time format', function () {
    $report = DestructionReport::factory()->create([
        'municipality_id' => $this->municipality->id,
        'type' => DestructionReportType::EventloketData,
        'destruction_date' => '2026-03-05 14:07:00',
        'items' => [],
        'total_count' => 0,
    ]);

    livewire(ListDestructionReports::class)
        ->assertTableColumnFormattedStateSet('destruction_date', '05-03-2026 14:07', $report);

    livewire(ViewDestructionReport::class, ['record' => $report->getRouteKey()])
        ->assertSee('05-03-2026 14:07')
        ->assertDontSee('Mar 5, 2026');
});
