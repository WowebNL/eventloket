<?php

declare(strict_types=1);

/**
 * The form saves the draft at most once per ten seconds for ordinary input,
 * because typed input sends an update per keystroke. A map change has to be
 * saved right away: a point erased or moved within that window was otherwise
 * back at its old state after a reload. The location and route maps already
 * were; the point maps sit inside a Repeater item and fell under the
 * throttle.
 */

use App\Enums\Role;
use App\EventForm\Persistence\Draft;
use App\EventForm\Schema\Steps\VergunningaanvraagVervolgvragenStep;
use App\EventForm\State\FormState;
use App\Filament\Organiser\Pages\EventFormPage;
use App\Models\Organisation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

const SAVED_POINT_ITEM = '3f1c2b9e-0000-4000-8000-00000000b001';

beforeEach(function () {
    Http::fake();

    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    Filament::setTenant($this->organisation);

    $this->draft = Draft::create([
        'user_id' => $this->user->id,
        'organisation_id' => $this->organisation->id,
        'state' => (new FormState(values: [
            'kruisAanWatVanToepassingIsVoorUwEvenementX' => ['A10'],
            'welkeDoorgangenWiltUAfsluiten' => [SAVED_POINT_ITEM => [
                'positieVanDeDoorgang' => savedPointMapState([[5.69, 50.85]]),
                'naamVanDeDoorgang' => 'Doorgang A',
            ]],
        ]))->toSnapshot(),
        'current_step_key' => VergunningaanvraagVervolgvragenStep::UUID,
    ]);
});

/**
 * @param  list<array{float, float}>  $points
 * @return array<string, mixed>
 */
function savedPointMapState(array $points): array
{
    return [
        'lat' => 50.85,
        'lng' => 5.69,
        'zoom' => 15,
        'geojson' => [
            'type' => 'FeatureCollection',
            'features' => array_map(fn (array $point): array => [
                'type' => 'Feature',
                'properties' => [],
                'geometry' => ['type' => 'Point', 'coordinates' => $point],
            ], $points),
        ],
    ];
}

/**
 * The coordinates of every point the stored draft holds on the map of the
 * (only) Repeater item. Filament gives Repeater items new keys when it loads
 * the state, so take the item by position.
 *
 * @return list<mixed>
 */
function storedPoints(Draft $draft): array
{
    $items = array_values($draft->refresh()->state['values']['welkeDoorgangenWiltUAfsluiten'] ?? []);
    $features = $items[0]['positieVanDeDoorgang']['geojson']['features'] ?? [];

    return array_map(fn (array $feature): mixed => $feature['geometry']['coordinates'] ?? null, $features);
}

/** The Livewire path of the item as the mounted form keyed it. */
function pointItemPath(mixed $component): string
{
    return 'data.welkeDoorgangenWiltUAfsluiten.'.array_key_first($component->get('data.welkeDoorgangenWiltUAfsluiten'));
}

/**
 * Mount the form and use up the throttle window with a typed change, so the
 * next update falls inside it, as it does right after placing a point.
 */
function formInsideThrottleWindow(Draft $draft): mixed
{
    $component = Livewire::test(EventFormPage::class, ['draft' => $draft->id]);
    $component->set(pointItemPath($component).'.naamVanDeDoorgang', 'Doorgang B');

    // The stored draft holds the original point, so a test that expects a
    // change cannot pass on a value that was never there.
    expect(storedPoints($draft))->toEqual([[5.69, 50.85]]);

    return $component;
}

test('a point erased right after the last save is saved at once', function () {
    $component = formInsideThrottleWindow($this->draft);

    $component->set(pointItemPath($component).'.positieVanDeDoorgang', savedPointMapState([]));

    expect(storedPoints($this->draft))->toBe([]);
});

test('a point erased as an update of the nested features is saved at once', function () {
    // The browser sends a changed map as updates of its nested keys
    // (Livewire diffs the object), so the update can arrive on a path
    // deeper than the map field itself.
    $component = formInsideThrottleWindow($this->draft);

    $component->set(pointItemPath($component).'.positieVanDeDoorgang.geojson.features', []);

    expect(storedPoints($this->draft))->toBe([]);
});

test('a point moved right after the last save is saved at once', function () {
    $component = formInsideThrottleWindow($this->draft);

    $component->set(pointItemPath($component).'.positieVanDeDoorgang.geojson.features.0.geometry.coordinates', [5.70, 50.86]);

    expect(storedPoints($this->draft))->toEqual([[5.70, 50.86]]);
});

test('a second point placed right after the last save is saved at once', function () {
    $component = formInsideThrottleWindow($this->draft);

    $component->set(pointItemPath($component).'.positieVanDeDoorgang', savedPointMapState([[5.69, 50.85], [5.70, 50.86]]));

    expect(storedPoints($this->draft))->toEqual([[5.69, 50.85], [5.70, 50.86]]);
});

test('typed input inside the window still waits for the throttle', function () {
    $component = formInsideThrottleWindow($this->draft);

    $component->set(pointItemPath($component).'.naamVanDeDoorgang', 'Doorgang C');

    $items = array_values($this->draft->refresh()->state['values']['welkeDoorgangenWiltUAfsluiten']);
    expect($items[0]['naamVanDeDoorgang'])->toBe('Doorgang B');
});
