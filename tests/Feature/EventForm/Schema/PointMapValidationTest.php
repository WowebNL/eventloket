<?php

declare(strict_types=1);

/**
 * The point maps sit inside a Repeater item, one map per item. After the
 * last point on such a map is erased, the map keeps its centre and zoom in
 * the state, so `->required()` alone saw a filled field and let the step
 * pass without a point. A required point map must count as empty when no
 * point is on it, with the same message as a map that was never touched.
 */

use App\Enums\Role;
use App\EventForm\Persistence\Draft;
use App\EventForm\Schema\Steps\VergunningaanvraagOverigStep;
use App\EventForm\Schema\Steps\VergunningaanvraagVervolgvragenStep;
use App\EventForm\Schema\Steps\VergunningsaanvraagVoorzieningenStep;
use App\EventForm\State\FormState;
use App\Filament\Organiser\Pages\EventFormPage;
use App\Models\Organisation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    Filament::setTenant($this->organisation);
});

const POINT_MAP_ITEM = '3f1c2b9e-0000-4000-8000-00000000a001';

/**
 * Validate one step of a freshly mounted form for the given draft values and
 * return all validation errors, keyed by state path.
 *
 * @param  array<string, mixed>  $values
 * @return array<string, list<string>>
 */
function pointMapStepErrors(string $stepUuid, array $values): array
{
    $state = FormState::empty();
    foreach ($values as $key => $value) {
        $state->setField($key, $value);
    }

    $draft = Draft::create([
        'user_id' => test()->user->id,
        'organisation_id' => test()->organisation->id,
        'state' => $state->toSnapshot(),
        'current_step_key' => $stepUuid,
    ]);

    /** @var EventFormPage $page */
    $page = Livewire::test(EventFormPage::class, ['draft' => $draft->id])->instance();

    $wizard = $page->form->getComponents(withHidden: true)[0];
    $target = null;
    foreach ($wizard->getChildSchema()->getComponents(withHidden: true) as $step) {
        $key = $step->getKey();
        if ((str_starts_with($key, 'form.') ? substr($key, 5) : $key) === $stepUuid) {
            $target = $step;
        }
    }

    try {
        $target->getChildSchema()->validate();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

/**
 * The errors of the map in the (only) item of the Repeater. Filament gives
 * Repeater items new keys when it loads the state, so match on the field.
 *
 * @param  array<string, list<string>>  $errors
 * @return list<string>
 */
function pointMapErrorsFor(array $errors, string $repeater, string $map): array
{
    $found = [];
    foreach ($errors as $key => $messages) {
        if (str_starts_with($key, "data.{$repeater}.") && str_ends_with($key, ".{$map}")) {
            $found = [...$found, ...$messages];
        }
    }

    return $found;
}

/** @return array<string, mixed> */
function pointMapState(bool $withPoint): array
{
    return [
        'lat' => 50.85,
        'lng' => 5.69,
        'zoom' => 15,
        'geojson' => [
            'type' => 'FeatureCollection',
            'features' => $withPoint
                ? [['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => [5.69, 50.85]]]]
                : [],
        ],
    ];
}

/**
 * Each visible point map with the answers that show it: step, the answers,
 * the Repeater and the map inside it.
 *
 * @return array<string, array{string, array<string, mixed>, string, string, string}>
 */
function visiblePointMaps(): array
{
    return [
        'passage to close' => [
            VergunningaanvraagVervolgvragenStep::UUID,
            ['kruisAanWatVanToepassingIsVoorUwEvenementX' => ['A10']],
            'welkeDoorgangenWiltUAfsluiten',
            'positieVanDeDoorgang',
            'Positie van de doorgang is verplicht.',
        ],
        'object on the road' => [
            VergunningaanvraagOverigStep::UUID,
            ['kruisAanWatVoorOverigeKenmerkenVanToepassingZijnVoorUwEvenementX' => ['A49']],
            'geefAanOpWelkeDataEnTijdenUDeVoorwerpenWiltPlaatsenOpDeOpenbareWegOfGroteVoertuigenWiltParkerenInDeBuurtVanHetEvenement',
            'positieVanHetVoorwerp',
            'Positie van het voorwerp is verplicht.',
        ],
        'childcare' => [
            VergunningsaanvraagVoorzieningenStep::UUID,
            ['welkeVoorzieningenZijnAanwezigBijUwEvenement' => ['A15']],
            'opWelkeLocatieOfLocatiesVindErOpvangVanDeKinderenOnder12JaarPlaats',
            'locatieVanOpvangVanDeKinderenOnder12Jaar',
            'Locatie van opvang van de kinderen onder 12 jaar is verplicht.',
        ],
        'overnight stay by the public' => [
            VergunningsaanvraagVoorzieningenStep::UUID,
            ['welkeVoorzieningenZijnAanwezigBijUwEvenement' => ['A17'], 'isErSprakeVanOvernachtenDoorPubliekDeelnemers' => 'Ja'],
            'opWelkeLocatieOfLocatiesIsErSprakeVanOvernachtenDoorPubliekDeelnemers1',
            'locatieVanOvernachtenDoorPubliekDeelnemers',
            'Locatie van overnachten door publiek/deelnemers is verplicht.',
        ],
    ];
}

test('a point map whose point was erased blocks the step', function (string $step, array $answers, string $repeater, string $map, string $message) {
    $errors = pointMapStepErrors($step, $answers + [$repeater => [POINT_MAP_ITEM => [$map => pointMapState(withPoint: false)]]]);

    expect(pointMapErrorsFor($errors, $repeater, $map))->toBe([$message]);
})->with(visiblePointMaps());

test('a point map that was never touched blocks the step with the same message', function (string $step, array $answers, string $repeater, string $map, string $message) {
    $errors = pointMapStepErrors($step, $answers + [$repeater => [POINT_MAP_ITEM => [$map => null]]]);

    expect(pointMapErrorsFor($errors, $repeater, $map))->toBe([$message]);
})->with(visiblePointMaps());

test('a point map with a point passes', function (string $step, array $answers, string $repeater, string $map) {
    $errors = pointMapStepErrors($step, $answers + [$repeater => [POINT_MAP_ITEM => [$map => pointMapState(withPoint: true)]]]);

    expect(pointMapErrorsFor($errors, $repeater, $map))->toBe([]);
})->with(visiblePointMaps());

test('a point map with several points passes', function () {
    $state = pointMapState(withPoint: true);
    $state['geojson']['features'][] = ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => [5.70, 50.86]]];

    $errors = pointMapStepErrors(VergunningaanvraagVervolgvragenStep::UUID, [
        'kruisAanWatVanToepassingIsVoorUwEvenementX' => ['A10'],
        'welkeDoorgangenWiltUAfsluiten' => [POINT_MAP_ITEM => ['positieVanDeDoorgang' => $state]],
    ]);

    expect(pointMapErrorsFor($errors, 'welkeDoorgangenWiltUAfsluiten', 'positieVanDeDoorgang'))->toBe([]);
});

test('no item in an optional point map repeater still passes', function () {
    $errors = pointMapStepErrors(VergunningaanvraagVervolgvragenStep::UUID, [
        'kruisAanWatVanToepassingIsVoorUwEvenementX' => ['A10'],
        'welkeDoorgangenWiltUAfsluiten' => [],
    ]);

    expect(array_filter(array_keys($errors), fn (string $key): bool => str_starts_with($key, 'data.welkeDoorgangenWiltUAfsluiten')))->toBe([]);
});
