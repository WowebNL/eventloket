<?php

declare(strict_types=1);

/**
 * A long route on the map (for example from a GPX file recorded once per
 * second) must not travel in the Livewire snapshot: above the request size
 * Livewire accepts, every following action on the form fails. The form page
 * sends such a geometry as a reference and works with the full route on the
 * server.
 */

use App\Enums\Role;
use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftGeometryStore;
use App\EventForm\State\FormState;
use App\Filament\Organiser\Pages\EventFormPage;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Tests\Fixtures\SyntheticRoute;

beforeEach(function () {
    Http::fake();
    Storage::fake('local');

    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);

    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    Filament::setTenant($this->organisation);

    $this->draftWith = fn (array $values = []): Draft => Draft::create([
        'user_id' => $this->user->id,
        'organisation_id' => $this->organisation->id,
        'state' => (new FormState(values: $values))->toSnapshot(),
        'current_step_key' => null,
    ]);

    $this->draft = ($this->draftWith)(['waarVindtHetEvenementPlaats' => ['route']]);

    // The synthetic routes run around this point.
    Municipality::factory()->create([
        'brk_identification' => 'GM0935',
        'name' => 'Routegemeente',
        'geometry' => '{"type":"MultiPolygon","coordinates":[[[[5.0,50.5],[6.5,50.5],[6.5,51.2],[5.0,51.2],[5.0,50.5]]]]}',
    ]);
});

function largeRouteUpload(int $points): TemporaryUploadedFile
{
    $name = "route-{$points}.gpx";
    FileUploadConfiguration::storage()->put('livewire-tmp/'.$name, SyntheticRoute::gpx($points));

    return TemporaryUploadedFile::createFromLivewire($name);
}

/** Size in bytes of the snapshot the browser sends back with its next request. */
function snapshotBytes(mixed $component): int
{
    return strlen((string) json_encode($component->snapshot));
}

/** @return list<array<string, mixed>> */
function routeFeatures(EventFormPage $page): array
{
    return $page->state()->get('routesOpKaart.geojson.features') ?? [];
}

/**
 * The route as the draft stored it, with the keys of every JSON object
 * sorted. Some databases (MySQL's JSON column) store object keys in their own
 * order, so a comparison with the saved route only holds if the expected
 * value goes through `sortedKeys()` as well. Lists keep their order.
 *
 * @return array<string, mixed>
 */
function savedRoute(Draft $draft): array
{
    return sortedKeys($draft->refresh()->state['values']['routesOpKaart'] ?? []);
}

/**
 * The value with the keys of every associative array sorted, recursively.
 * Lists keep their order, and values keep their type.
 */
function sortedKeys(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map(sortedKeys(...), $value);

    if (! array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

test('an uploaded long route goes out as a reference while the server keeps the full route', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.gpxBestandVanDeRoute', ['upload-1' => largeRouteUpload(20000)]);

    $wire = $component->getData();
    $wireFeature = $wire['data']['routesOpKaart']['geojson']['features'][0];
    $snapshotFeature = $wire['stateSnapshot']['values']['routesOpKaart']['geojson']['features'][0];

    expect(snapshotBytes($component))->toBeLessThan(200 * 1024)
        ->and($wireFeature['geometry'])->toBeNull()
        ->and($wireFeature['properties']['wireRef'])->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($wireFeature['properties']['wirePositions'])->toBe(20000)
        ->and($snapshotFeature['geometry'])->toBeNull()
        ->and(routeFeatures($component->instance())[0]['geometry']['coordinates'])->toHaveCount(20000)
        ->and(savedRoute($this->draft)['geojson']['features'][0]['geometry']['coordinates'])->toHaveCount(20000)
        ->and(array_keys($component->instance()->state()->get('gemeenten') ?? []))->toBe(['GM0935']);
});

test('the next request works with the full route again', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.gpxBestandVanDeRoute', ['upload-1' => largeRouteUpload(20000)])
        ->set('data.naamVanDeRoute', 'Rondje')
        ->call('saveDraftNow');

    expect(routeFeatures($component->instance())[0]['geometry']['coordinates'])->toHaveCount(20000)
        ->and(savedRoute($this->draft)['geojson']['features'][0]['geometry']['coordinates'])->toHaveCount(20000)
        ->and(snapshotBytes($component))->toBeLessThan(200 * 1024);
});

test('a line drawn next to the route is saved with the full route', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.gpxBestandVanDeRoute', ['upload-1' => largeRouteUpload(20000)]);

    // What the map writes back: the route as its reference, plus the new line.
    $wireState = $component->get('data.routesOpKaart');
    $drawn = ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'LineString', 'coordinates' => [[5.70, 50.86], [5.71, 50.87]]]];
    $wireState['geojson']['features'][] = $drawn;

    $component->set('data.routesOpKaart', $wireState);

    $features = routeFeatures($component->instance());
    $saved = savedRoute($this->draft)['geojson']['features'];

    expect($features)->toHaveCount(2)
        ->and($features[0]['geometry']['coordinates'])->toHaveCount(20000)
        ->and($features[0]['properties'])->not->toHaveKey('wireRef')
        ->and($features[1]['geometry'])->toBe($drawn['geometry'])
        ->and($saved)->toHaveCount(2)
        ->and($saved[0]['geometry']['coordinates'])->toHaveCount(20000);
});

test('removing the route on the map removes it from the state', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.gpxBestandVanDeRoute', ['upload-1' => largeRouteUpload(20000)]);

    $wireState = $component->get('data.routesOpKaart');
    $drawn = ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'LineString', 'coordinates' => [[5.70, 50.86], [5.71, 50.87]]]];
    $wireState['geojson']['features'] = [$drawn];

    $component->set('data.routesOpKaart', $wireState);

    expect(routeFeatures($component->instance()))->toBe([$drawn])
        ->and(savedRoute($this->draft)['geojson']['features'])->toBe(sortedKeys([$drawn]));
});

test('a reference to a geometry of another draft is dropped from an update', function () {
    $other = ($this->draftWith)();
    $otherRoute = SyntheticRoute::mapState(3000, seed: 7);
    $otherWire = app(DraftGeometryStore::class)->toWire(['routesOpKaart' => $otherRoute], $other->id);
    $otherRef = $otherWire['routesOpKaart']['geojson']['features'][0]['properties']['wireRef'];

    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id]);

    foreach ([$otherRef, '../'.$other->id.'/'.$otherRef] as $ref) {
        $component->set('data.routesOpKaart', ['lat' => 50.85, 'lng' => 5.69, 'geojson' => ['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'properties' => ['wireRef' => $ref, 'wirePositions' => 3000], 'geometry' => null],
        ]]]);

        expect(routeFeatures($component->instance()))->toBe([])
            ->and(savedRoute($this->draft)['geojson']['features'])->toBe([]);
    }
});

test('the map gets the geometry behind a reference of its own draft only', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.gpxBestandVanDeRoute', ['upload-1' => largeRouteUpload(2000)]);
    $ref = $component->get('data.routesOpKaart.geojson.features.0.properties.wireRef');

    $other = ($this->draftWith)();
    $otherWire = app(DraftGeometryStore::class)->toWire(['routesOpKaart' => SyntheticRoute::mapState(3000, seed: 7)], $other->id);
    $otherRef = $otherWire['routesOpKaart']['geojson']['features'][0]['properties']['wireRef'];

    $component->call('loadMapGeometry', $ref);
    $own = $component->effects['returns'][0];

    $component->call('loadMapGeometry', $otherRef);
    $foreign = $component->effects['returns'][0];

    $component->call('loadMapGeometry', '../'.$other->id.'/'.$otherRef);
    $traversal = $component->effects['returns'][0];

    expect($own['type'])->toBe('LineString')
        ->and($own['coordinates'])->toHaveCount(2000)
        ->and($foreign)->toBeNull()
        ->and($traversal)->toBeNull();
});

test('the geometry is not handed out once the draft belongs to someone else', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.gpxBestandVanDeRoute', ['upload-1' => largeRouteUpload(2000)]);
    $ref = $component->get('data.routesOpKaart.geojson.features.0.properties.wireRef');

    $this->draft->update(['user_id' => User::factory()->create(['role' => Role::Organiser])->id]);

    $component->call('loadMapGeometry', $ref);

    expect($component->effects['returns'][0])->toBeNull();
});

test('removing the draft on the page leaves no stored geometry behind', function () {
    $component = Livewire::test(EventFormPage::class, ['draft' => $this->draft->id])
        ->set('data.gpxBestandVanDeRoute', ['upload-1' => largeRouteUpload(2000)]);

    Storage::disk('local')->assertExists('event-form-geometry/'.$this->draft->id);

    $component->callAction('conceptVerwijderen');

    expect(Draft::query()->find($this->draft->id))->toBeNull();
    Storage::disk('local')->assertMissing('event-form-geometry/'.$this->draft->id);
});

test('a draft with a route of 50,000 points opens again', function () {
    $draft = ($this->draftWith)([
        'waarVindtHetEvenementPlaats' => ['route'],
        'routesOpKaart' => SyntheticRoute::mapState(50000),
    ]);

    $component = Livewire::test(EventFormPage::class, ['draft' => $draft->id])
        ->assertOk();

    expect(snapshotBytes($component))->toBeLessThan((int) config('livewire.payload.max_size'))
        ->and(routeFeatures($component->instance())[0]['geometry']['coordinates'])->toHaveCount(50000);

    // The organiser can carry on.
    $component->set('data.naamVanDeRoute', 'Lange tocht')->assertOk();

    expect(routeFeatures($component->instance())[0]['geometry']['coordinates'])->toHaveCount(50000)
        ->and(snapshotBytes($component))->toBeLessThan((int) config('livewire.payload.max_size'));
});
