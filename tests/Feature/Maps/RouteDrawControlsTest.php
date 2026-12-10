<?php

declare(strict_types=1);

/**
 * A map that only draws lines (the route map of the event form) is drawn
 * with its own controls under the map instead of the Geoman toolbar: draw a
 * route, finish it, undo the last point, adjust and remove. Every other map
 * keeps the toolbar.
 *
 * What the controls do in the browser is covered by the Playwright scenario
 * tests/Playwright/scenario-kaart-route-tekenen.spec.mjs. This file proves
 * which maps get them, and that the explanation next to the route map
 * matches the controls.
 */

use App\EventForm\Schema\EventFormSchema;
use App\Filament\Forms\Components\BasemapMap;
use Dotswan\MapPicker\Fields\Map;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;
use Livewire\Livewire;

/**
 * The Geoman options of a map field, read the way the map view reads them.
 *
 * @return array<string, mixed>
 */
function routeControlsGeoManOptions(Map $field): array
{
    $property = (new ReflectionClass(Map::class))->getProperty('mapConfig');
    $property->setAccessible(true);
    $config = $property->getValue($field);

    return is_array($config) && is_array($config['geoMan'] ?? null) ? $config['geoMan'] : [];
}

/**
 * Every map field in a schema tree, keyed by name.
 *
 * @param  array<string, Map>  $found
 */
function routeControlsCollectMaps(object $component, array &$found, int $depth = 0): void
{
    if ($depth > 12) {
        return;
    }

    if ($component instanceof Map) {
        $found[$component->getName()] = $component;
    }

    $reflection = new ReflectionObject($component);

    foreach (['childComponents', 'schema'] as $name) {
        if (! $reflection->hasProperty($name)) {
            continue;
        }

        $property = $reflection->getProperty($name);
        $property->setAccessible(true);

        if (! $property->isInitialized($component)) {
            continue;
        }

        $value = $property->getValue($component);
        $children = is_array($value) ? $value : [$value];

        array_walk_recursive($children, function ($item) use (&$found, $depth) {
            if (is_object($item) && ! $item instanceof Closure) {
                routeControlsCollectMaps($item, $found, $depth + 1);
            }
        });
    }
}

function routeMapField(string $name): BasemapMap
{
    return BasemapMap::make($name)
        ->geoMan(true)
        ->geoManEditable(true)
        ->drawPolygon(false)
        ->drawPolyline(true)
        ->drawMarker(false)
        ->drawCircle(false)
        ->drawCircleMarker(false)
        ->drawRectangle(false)
        ->drawText(false);
}

function polygonMapField(string $name): BasemapMap
{
    return BasemapMap::make($name)
        ->geoMan(true)
        ->drawPolygon(true)
        ->drawPolyline(false)
        ->drawMarker(false)
        ->drawCircle(false)
        ->drawCircleMarker(false)
        ->drawRectangle(false)
        ->drawText(false);
}

/**
 * A Livewire component with one map field, rendered through the map view.
 */
function renderMapField(BasemapMap $field): string
{
    $component = new class extends Component implements HasSchemas
    {
        use InteractsWithSchemas;

        public static ?BasemapMap $field = null;

        /** @var array<string, mixed> */
        public array $data = [];

        public function form(Schema $schema): Schema
        {
            return $schema->components([self::$field])->statePath('data');
        }

        public function render(): string
        {
            return '<div>{{ $this->form }}</div>';
        }
    };
    $component::$field = $field;

    return Livewire::test($component::class)->html();
}

test('a map that only draws lines gets the route controls', function () {
    expect(BasemapMap::drawsOnlyRoutes(routeControlsGeoManOptions(routeMapField('routesOpKaart'))))->toBeTrue();
});

test('a map that also draws other shapes, or no lines, keeps the toolbar', function (array $geoMan) {
    expect(BasemapMap::drawsOnlyRoutes($geoMan))->toBeFalse();
})->with([
    // Closures, so the fields are built once the application runs.
    'polygons' => [fn () => routeControlsGeoManOptions(polygonMapField('locatieSOpKaart'))],
    'lines and polygons' => [fn () => array_merge(routeControlsGeoManOptions(routeMapField('a')), ['drawPolygon' => true])],
    'lines and markers' => [fn () => array_merge(routeControlsGeoManOptions(routeMapField('a')), ['drawMarker' => true])],
    'lines and text' => [fn () => array_merge(routeControlsGeoManOptions(routeMapField('a')), ['drawText' => true])],
    'drawing turned off' => [fn () => array_merge(routeControlsGeoManOptions(routeMapField('a')), ['show' => false])],
    // The upstream field turns every shape on unless told otherwise.
    'other shapes not configured' => [fn () => ['show' => true, 'drawPolyline' => true]],
]);

test('in the event form only the route map gets the route controls', function () {
    $found = [];
    foreach (EventFormSchema::steps() as $step) {
        routeControlsCollectMaps($step, $found);
    }

    expect($found)->toHaveKey('routesOpKaart')
        ->and(count($found))->toBeGreaterThan(1, 'only one map field was found, so this test proves little');

    $withControls = array_keys(array_filter(
        $found,
        fn (Map $field): bool => BasemapMap::drawsOnlyRoutes(routeControlsGeoManOptions($field)),
    ));

    expect($withControls)->toBe(['routesOpKaart']);
});

test('the route map renders the controls and an explanation that matches them', function () {
    $html = renderMapField(routeMapField('routesOpKaart'));

    expect($html)
        ->toContain('data-route-draw-controls')
        ->toContain('data-route-draw-help')
        ->toContain('Route afronden')
        ->toContain('Laatste punt ongedaan maken')
        ->toContain('Route verwijderen')
        ->toContain('Hoe teken ik een route in?')
        // The explanation used to name a double click as the only way to
        // finish, and a toolbar on the right; both no longer apply.
        ->not->toContain('op het eindpunt om de route af te ronden')
        ->not->toContain('aan de rechterkant van de kaart');
});

test('a polygon map renders without the route controls', function () {
    $html = renderMapField(polygonMapField('locatieSOpKaart'));

    expect($html)
        ->toContain('x-ref="map"')
        ->not->toContain('data-route-draw-controls');
});
