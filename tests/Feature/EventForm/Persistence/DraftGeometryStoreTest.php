<?php

declare(strict_types=1);

/**
 * Large map geometries of a draft travel as a reference instead of in the
 * Livewire snapshot, and come back as the full geometry on the server.
 */

use App\Enums\Role;
use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftGeometryStore;
use App\EventForm\Persistence\DraftStore;
use App\EventForm\State\FormState;
use App\Jobs\CleanupExpiredEventFormDrafts;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\SyntheticRoute;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);

    $this->makeDraft = fn (array $values = []): Draft => Draft::create([
        'user_id' => $this->user->id,
        'organisation_id' => $this->organisation->id,
        'state' => (new FormState(values: $values))->toSnapshot(),
    ]);

    $this->draft = ($this->makeDraft)();
});

/** A fresh store, as a new request would get it. */
function freshGeometryStore(): DraftGeometryStore
{
    app()->forgetScopedInstances();

    return app(DraftGeometryStore::class);
}

/**
 * A route map value with a large GPX line and a small hand-drawn line.
 *
 * @return array<string, mixed>
 */
function routeWithLargeAndSmallLine(int $points = 2000): array
{
    $map = SyntheticRoute::mapState($points);
    $map['geojson']['features'][0]['properties'] = ['source' => 'gpx'];
    $map['geojson']['features'][] = [
        'type' => 'Feature',
        'properties' => [],
        'geometry' => ['type' => 'LineString', 'coordinates' => [[5.70, 50.86], [5.71, 50.87]]],
    ];

    return $map;
}

test('a feature above the vertex cap goes out as a reference and its geometry is stored', function () {
    $route = routeWithLargeAndSmallLine();
    $geometry = $route['geojson']['features'][0]['geometry'];

    $wire = freshGeometryStore()->toWire(['routesOpKaart' => $route, 'naam' => 'x'], $this->draft->id);

    $large = $wire['routesOpKaart']['geojson']['features'][0];
    $small = $wire['routesOpKaart']['geojson']['features'][1];
    $ref = DraftGeometryStore::referenceOf($geometry);

    expect($large['geometry'])->toBeNull()
        ->and($large['properties'])->toBe(['source' => 'gpx', 'wireRef' => $ref, 'wirePositions' => 2000])
        ->and($small)->toBe($route['geojson']['features'][1])
        ->and($wire['naam'])->toBe('x')
        ->and(strlen((string) json_encode($wire)))->toBeLessThan(1000);

    Storage::disk('local')->assertExists("event-form-geometry/{$this->draft->id}/{$ref}.json");
});

test('a feature at the vertex cap stays in the state', function () {
    $route = SyntheticRoute::mapState((int) config('maps.editing.max_points'));

    $wire = freshGeometryStore()->toWire(['routesOpKaart' => $route], $this->draft->id);

    expect($wire['routesOpKaart'])->toBe($route);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('the area map field is handled the same way', function () {
    $polygon = SyntheticRoute::coordinates(800);
    $polygon[] = $polygon[0];
    $area = ['lat' => 50.85, 'lng' => 5.69, 'geojson' => ['type' => 'FeatureCollection', 'features' => [
        ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Polygon', 'coordinates' => [$polygon]]],
    ]]];

    $store = freshGeometryStore();
    $wire = $store->toWire(['locatieSOpKaart' => $area], $this->draft->id);

    $back = freshGeometryStore()->fromWire($wire, $this->draft->id);

    expect($wire['locatieSOpKaart']['geojson']['features'][0]['geometry'])->toBeNull()
        ->and($back['locatieSOpKaart']['geojson']['features'][0]['geometry'])->toBe($area['geojson']['features'][0]['geometry'])
        // Empty properties come back as a GeoJSON object.
        ->and($back['locatieSOpKaart']['geojson']['features'][0]['properties'])->toEqual(new stdClass);
});

test('a reference comes back as the full, unchanged geometry in a later request', function () {
    $values = ['routesOpKaart' => routeWithLargeAndSmallLine(5000)];

    $wire = freshGeometryStore()->toWire($values, $this->draft->id);
    $back = freshGeometryStore()->fromWire($wire, $this->draft->id);

    expect($back)->toBe($values);
});

test('a reference that does not belong to this draft drops its feature', function (string $ref) {
    $other = ($this->makeDraft)();
    $route = routeWithLargeAndSmallLine();
    $otherWire = freshGeometryStore()->toWire(['routesOpKaart' => $route], $other->id);
    $otherRef = $otherWire['routesOpKaart']['geojson']['features'][0]['properties']['wireRef'];

    // Something the attacker can read that is not a geometry of this draft.
    Storage::disk('local')->put('secret.json', '{"type":"Point","coordinates":[1,2]}');

    $ref = str_replace('{other}', $otherRef, $ref);
    $tampered = ['routesOpKaart' => ['geojson' => ['type' => 'FeatureCollection', 'features' => [
        ['type' => 'Feature', 'properties' => ['wireRef' => $ref, 'wirePositions' => 2000], 'geometry' => null],
        $route['geojson']['features'][1],
    ]]]];

    $back = freshGeometryStore()->fromWire($tampered, $this->draft->id);

    expect($back['routesOpKaart']['geojson']['features'])->toBe([$route['geojson']['features'][1]])
        ->and(freshGeometryStore()->load($this->draft->id, $ref))->toBeNull();
})->with([
    'reference of another draft' => '{other}',
    'path traversal to another draft' => '../{other}',
    'path traversal out of the directory' => '../../secret',
    'absolute path' => '/etc/passwd',
    'unknown hash' => str_repeat('a', 64),
    'upper case hash' => str_repeat('A', 64),
    'hash with trailing newline' => str_repeat('a', 64)."\n",
    'empty' => '',
]);

test('a reference that is not a string drops its feature', function () {
    $tampered = ['routesOpKaart' => ['geojson' => ['type' => 'FeatureCollection', 'features' => [
        ['type' => 'Feature', 'properties' => ['wireRef' => ['../x']], 'geometry' => null],
    ]]]];

    $back = freshGeometryStore()->fromWire($tampered, $this->draft->id);

    expect($back['routesOpKaart']['geojson']['features'])->toBe([]);
});

test('a missing file is recovered from the saved draft', function () {
    $route = routeWithLargeAndSmallLine();
    $draft = ($this->makeDraft)(['routesOpKaart' => $route]);

    $wire = freshGeometryStore()->toWire(['routesOpKaart' => $route], $draft->id);
    Storage::disk('local')->deleteDirectory("event-form-geometry/{$draft->id}");

    $back = freshGeometryStore()->fromWire($wire, $draft->id);

    expect($back['routesOpKaart'])->toBe($route);
    $ref = $wire['routesOpKaart']['geojson']['features'][0]['properties']['wireRef'];
    Storage::disk('local')->assertExists("event-form-geometry/{$draft->id}/{$ref}.json");
});

test('removing a draft removes its stored geometries', function () {
    freshGeometryStore()->toWire(['routesOpKaart' => routeWithLargeAndSmallLine()], $this->draft->id);
    Storage::disk('local')->assertExists("event-form-geometry/{$this->draft->id}");

    app(DraftStore::class)->delete($this->draft);

    Storage::disk('local')->assertMissing("event-form-geometry/{$this->draft->id}");
});

test('the cleanup removes geometries of drafts that no longer exist', function () {
    $expired = ($this->makeDraft)();
    freshGeometryStore()->toWire(['routesOpKaart' => routeWithLargeAndSmallLine()], $expired->id);
    freshGeometryStore()->toWire(['routesOpKaart' => routeWithLargeAndSmallLine()], $this->draft->id);

    // Expired drafts are removed in one query, without model events.
    Draft::query()->whereKey($expired->id)->delete();
    Storage::disk('local')->put('event-form-geometry/not-a-draft/keep.json', '{}');

    $removed = freshGeometryStore()->pruneOrphans();

    expect($removed)->toBe(1);
    Storage::disk('local')->assertMissing("event-form-geometry/{$expired->id}");
    Storage::disk('local')->assertExists("event-form-geometry/{$this->draft->id}");
    Storage::disk('local')->assertExists('event-form-geometry/not-a-draft/keep.json');
});

test('the cleanup removes a geometry the saved draft no longer holds once the grace period has passed', function () {
    $current = SyntheticRoute::mapState(1500, seed: 1);
    $replaced = SyntheticRoute::mapState(1500, seed: 2);
    $draft = ($this->makeDraft)(['routesOpKaart' => $current]);

    $currentRef = DraftGeometryStore::referenceOf($current['geojson']['features'][0]['geometry']);
    $replacedRef = DraftGeometryStore::referenceOf($replaced['geojson']['features'][0]['geometry']);

    freshGeometryStore()->toWire(['routesOpKaart' => $replaced], $draft->id);
    freshGeometryStore()->toWire(['routesOpKaart' => $current], $draft->id);
    $directory = "event-form-geometry/{$draft->id}";

    // Within the grace period an open page may still refer to it.
    expect(freshGeometryStore()->pruneOrphans())->toBe(0);

    touch(Storage::disk('local')->path("{$directory}/{$replacedRef}.json"), now()->subHours(DraftGeometryStore::UNUSED_GRACE_HOURS + 1)->getTimestamp());
    touch(Storage::disk('local')->path("{$directory}/{$currentRef}.json"), now()->subHours(DraftGeometryStore::UNUSED_GRACE_HOURS + 1)->getTimestamp());

    expect(freshGeometryStore()->pruneOrphans())->toBe(1);
    Storage::disk('local')->assertMissing("{$directory}/{$replacedRef}.json");
    Storage::disk('local')->assertExists("{$directory}/{$currentRef}.json");
});

test('the daily draft cleanup also removes orphaned geometries', function () {
    $expired = ($this->makeDraft)();
    freshGeometryStore()->toWire(['routesOpKaart' => routeWithLargeAndSmallLine()], $expired->id);
    Draft::query()->whereKey($expired->id)->update(['updated_at' => now()->subMonths(DraftStore::EXPIRY_MONTHS + 1)]);

    app()->call([new CleanupExpiredEventFormDrafts, 'handle']);

    expect(Draft::query()->find($expired->id))->toBeNull();
    Storage::disk('local')->assertMissing("event-form-geometry/{$expired->id}");
});

test('a reference repeated in one field is resolved once', function () {
    $route = SyntheticRoute::mapState(5000);
    $wire = freshGeometryStore()->toWire(['routesOpKaart' => $route], $this->draft->id);
    $reference = $wire['routesOpKaart']['geojson']['features'][0];

    // Fifty copies of one reference: a request of a few kilobytes that would
    // otherwise come back as fifty copies of the full route.
    $wire['routesOpKaart']['geojson']['features'] = array_fill(0, 50, $reference);
    expect(strlen((string) json_encode($wire)))->toBeLessThan(10 * 1024);

    $back = freshGeometryStore()->fromWire($wire, $this->draft->id);

    expect($back['routesOpKaart']['geojson']['features'])->toHaveCount(1)
        ->and($back['routesOpKaart']['geojson']['features'][0]['geometry'])->toBe($route['geojson']['features'][0]['geometry']);
});

test('no more references are resolved per field than the limit', function () {
    config(['maps.editing.max_references_per_field' => 3]);

    $features = [];
    for ($seed = 1; $seed <= 5; $seed++) {
        $features[] = SyntheticRoute::mapState(600, seed: $seed)['geojson']['features'][0];
    }
    $route = ['lat' => 50.85, 'lng' => 5.69, 'geojson' => ['type' => 'FeatureCollection', 'features' => $features]];

    $wire = freshGeometryStore()->toWire(['routesOpKaart' => $route], $this->draft->id);
    $back = freshGeometryStore()->fromWire($wire, $this->draft->id);

    expect($back['routesOpKaart']['geojson']['features'])->toHaveCount(3)
        ->and(array_column($back['routesOpKaart']['geojson']['features'], 'geometry'))->toBe(array_column(array_slice($features, 0, 3), 'geometry'));
});

test('no more geometries are kept per draft than the limit', function () {
    $limit = (int) config('maps.editing.max_stored_geometries_per_draft');
    $saved = SyntheticRoute::mapState(600, seed: 1000);
    $draft = ($this->makeDraft)(['routesOpKaart' => $saved]);
    $directory = "event-form-geometry/{$draft->id}";

    // The saved draft's geometry was written first, so it is the oldest file.
    freshGeometryStore()->toWire(['routesOpKaart' => $saved], $draft->id);
    touch(Storage::disk('local')->path($directory.'/'.DraftGeometryStore::referenceOf($saved['geojson']['features'][0]['geometry']).'.json'), now()->subHour()->getTimestamp());

    // One request after another, each with a different large geometry.
    $last = null;
    for ($seed = 1; $seed <= $limit + 5; $seed++) {
        $last = freshGeometryStore()->toWire(['routesOpKaart' => SyntheticRoute::mapState(600, seed: $seed)], $draft->id);
    }

    expect(Storage::disk('local')->files($directory))->toHaveCount($limit);

    // What the last response and the saved draft refer to still resolves.
    $back = freshGeometryStore()->fromWire($last, $draft->id);
    expect($back['routesOpKaart']['geojson']['features'][0]['geometry'])->toBe(SyntheticRoute::mapState(600, seed: $limit + 5)['geojson']['features'][0]['geometry']);

    $savedWire = freshGeometryStore()->toWire(['routesOpKaart' => $saved], $draft->id, persist: false);
    Storage::disk('local')->assertExists($directory.'/'.$savedWire['routesOpKaart']['geojson']['features'][0]['properties']['wireRef'].'.json');
});

test('a response that refers to more geometries than the limit keeps them all', function () {
    config(['maps.editing.max_stored_geometries_per_draft' => 2]);

    $features = [];
    for ($seed = 1; $seed <= 4; $seed++) {
        $features[] = SyntheticRoute::mapState(600, seed: $seed)['geojson']['features'][0];
    }
    $route = ['lat' => 50.85, 'lng' => 5.69, 'geojson' => ['type' => 'FeatureCollection', 'features' => $features]];

    $wire = freshGeometryStore()->toWire(['routesOpKaart' => $route], $this->draft->id);

    expect(Storage::disk('local')->files("event-form-geometry/{$this->draft->id}"))->toHaveCount(4)
        ->and(freshGeometryStore()->fromWire($wire, $this->draft->id)['routesOpKaart']['geojson']['features'])->toHaveCount(4);
});

test('positions counts every position of a geometry', function () {
    expect(DraftGeometryStore::positions(['type' => 'Point', 'coordinates' => [1, 2]]))->toBe(1)
        ->and(DraftGeometryStore::positions(['type' => 'LineString', 'coordinates' => [[1, 2], [3, 4], [5, 6]]]))->toBe(3)
        ->and(DraftGeometryStore::positions(['type' => 'MultiLineString', 'coordinates' => [[[1, 2], [3, 4]], [[5, 6]]]]))->toBe(3)
        ->and(DraftGeometryStore::positions(['type' => 'GeometryCollection', 'geometries' => [
            ['type' => 'Point', 'coordinates' => [1, 2]],
            ['type' => 'LineString', 'coordinates' => [[1, 2], [3, 4]]],
        ]]))->toBe(3)
        ->and(DraftGeometryStore::positions(['type' => 'LineString']))->toBe(0);
});

test('the reference does not depend on the order of the keys', function () {
    $a = ['type' => 'LineString', 'coordinates' => [[1.5, 2.25], [3, 4]]];
    $b = ['coordinates' => [[1.5, 2.25], [3, 4]], 'type' => 'LineString'];

    expect(DraftGeometryStore::referenceOf($a))->toBe(DraftGeometryStore::referenceOf($b))
        ->and(DraftGeometryStore::referenceOf($a))->toMatch('/\A[0-9a-f]{64}\z/');
});
