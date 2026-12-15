<?php

declare(strict_types=1);

/**
 * The list of intermediate stops in the location step: only shown for a route,
 * optional, and once a stop is added its name, its one point and its
 * description are all required.
 */

use App\Enums\Role;
use App\EventForm\Persistence\Draft;
use App\EventForm\Schema\Steps\LocatieVanHetEvenement2Step;
use App\EventForm\State\FormState;
use App\EventForm\Support\Tussenstops;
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

const TUSSENSTOP_ITEM = '6b0e4c1a-0000-4000-8000-00000000b001';

function tussenstopsConcept(array $values): Draft
{
    $state = FormState::empty();
    foreach ($values as $key => $value) {
        $state->setField($key, $value);
    }

    return Draft::create([
        'user_id' => test()->user->id,
        'organisation_id' => test()->organisation->id,
        'state' => $state->toSnapshot(),
        'current_step_key' => LocatieVanHetEvenement2Step::UUID,
    ]);
}

/**
 * Validate the location step and return the errors that concern the stops,
 * keyed by state path. The other required fields of the step are left empty
 * on purpose; their errors are not what these tests look at.
 *
 * @return array<string, list<string>>
 */
function tussenstopsFouten(array $values): array
{
    /** @var EventFormPage $page */
    $page = Livewire::test(EventFormPage::class, ['draft' => tussenstopsConcept($values)->id])->instance();

    $wizard = $page->form->getComponents(withHidden: true)[0];
    $target = null;
    foreach ($wizard->getChildSchema()->getComponents(withHidden: true) as $step) {
        $key = $step->getKey();
        if ((str_starts_with($key, 'form.') ? substr($key, 5) : $key) === LocatieVanHetEvenement2Step::UUID) {
            $target = $step;
        }
    }

    try {
        $target->getChildSchema()->validate();
    } catch (ValidationException $e) {
        return array_filter(
            $e->errors(),
            fn (string $key): bool => str_starts_with($key, 'data.'.Tussenstops::FIELD),
            ARRAY_FILTER_USE_KEY,
        );
    }

    return [];
}

/**
 * The messages of one field of the (only) stop, whatever key Filament gave
 * the item when it loaded the state.
 *
 * @param  array<string, list<string>>  $errors
 * @return list<string>
 */
function tussenstopFoutenVoor(array $errors, string $field): array
{
    $found = [];
    foreach ($errors as $key => $messages) {
        if (str_ends_with($key, ".{$field}")) {
            $found = [...$found, ...$messages];
        }
    }

    return $found;
}

/** @return array<string, mixed> */
function tussenstopKaart(array $features): array
{
    return ['lat' => 50.85, 'lng' => 5.69, 'zoom' => 15, 'geojson' => ['type' => 'FeatureCollection', 'features' => $features]];
}

/** @return array<string, mixed> */
function tussenstopPuntFeature(float $lng, float $lat): array
{
    return ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => [$lng, $lat]]];
}

test('a route without stops passes: adding stops is optional', function () {
    $errors = tussenstopsFouten(['waarVindtHetEvenementPlaats' => ['route']]);

    expect($errors)->toBe([]);
});

test('a stop that was added needs a name, a point and a description', function () {
    $errors = tussenstopsFouten([
        'waarVindtHetEvenementPlaats' => ['route'],
        Tussenstops::FIELD => [TUSSENSTOP_ITEM => [
            Tussenstops::NAAM_FIELD => '',
            Tussenstops::LOCATIE_FIELD => null,
            Tussenstops::OMSCHRIJVING_FIELD => '',
        ]],
    ]);

    expect(tussenstopFoutenVoor($errors, Tussenstops::NAAM_FIELD))->toBe(['Naam van de tussenstop is verplicht.'])
        ->and(tussenstopFoutenVoor($errors, Tussenstops::LOCATIE_FIELD))->toBe(['Plek van de tussenstop is verplicht.'])
        ->and(tussenstopFoutenVoor($errors, Tussenstops::OMSCHRIJVING_FIELD))->toBe(['Omschrijving van de tussenstop is verplicht.']);
});

test('a stop whose point was erased counts as without a point', function () {
    $errors = tussenstopsFouten([
        'waarVindtHetEvenementPlaats' => ['route'],
        Tussenstops::FIELD => [TUSSENSTOP_ITEM => [
            Tussenstops::NAAM_FIELD => 'Rustpunt',
            Tussenstops::LOCATIE_FIELD => tussenstopKaart([]),
            Tussenstops::OMSCHRIJVING_FIELD => 'Water en fruit.',
        ]],
    ]);

    expect(tussenstopFoutenVoor($errors, Tussenstops::LOCATIE_FIELD))->toBe(['Plek van de tussenstop is verplicht.']);
});

test('a stop holds one point, not several', function () {
    $errors = tussenstopsFouten([
        'waarVindtHetEvenementPlaats' => ['route'],
        Tussenstops::FIELD => [TUSSENSTOP_ITEM => [
            Tussenstops::NAAM_FIELD => 'Rustpunt',
            Tussenstops::LOCATIE_FIELD => tussenstopKaart([tussenstopPuntFeature(5.69, 50.85), tussenstopPuntFeature(5.70, 50.86)]),
            Tussenstops::OMSCHRIJVING_FIELD => 'Water en fruit.',
        ]],
    ]);

    expect(tussenstopFoutenVoor($errors, Tussenstops::LOCATIE_FIELD))
        ->toBe(['Zet precies één punt op de kaart. Voegt u meer plaatsen toe, maak dan voor elke plaats een eigen tussenstop.']);
});

test('a stop whose point has no usable coordinates is refused', function (mixed $coordinates) {
    $errors = tussenstopsFouten([
        'waarVindtHetEvenementPlaats' => ['route'],
        Tussenstops::FIELD => [TUSSENSTOP_ITEM => [
            Tussenstops::NAAM_FIELD => 'Rustpunt',
            Tussenstops::LOCATIE_FIELD => tussenstopKaart([
                ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => $coordinates]],
            ]),
            Tussenstops::OMSCHRIJVING_FIELD => 'Water en fruit.',
        ]],
    ]);

    expect(tussenstopFoutenVoor($errors, Tussenstops::LOCATIE_FIELD))
        ->toBe(['De plek op de kaart is niet geldig. Zet het punt opnieuw op de kaart.']);
})->with([
    'no coordinates' => [null],
    'one number' => [[5.69]],
    'text instead of numbers' => [['5.69', '50.85']],
    'longitude beyond 180' => [[200.0, 50.85]],
    'latitude of a pole' => [[5.69, 90.0]],
    'latitude beyond the map' => [[5.69, -86.0]],
]);

test('a complete stop passes', function () {
    $errors = tussenstopsFouten([
        'waarVindtHetEvenementPlaats' => ['route'],
        Tussenstops::FIELD => [TUSSENSTOP_ITEM => [
            Tussenstops::NAAM_FIELD => 'Rustpunt',
            Tussenstops::LOCATIE_FIELD => tussenstopKaart([tussenstopPuntFeature(5.69, 50.85)]),
            Tussenstops::OMSCHRIJVING_FIELD => 'Ongeveer veertig wandelaars, water en fruit, geen muziek.',
        ]],
    ]);

    expect($errors)->toBe([]);
});

test('the stops are only asked for a route', function () {
    // An incomplete stop left over from an earlier route answer does not
    // block an event that is no longer on a route.
    $errors = tussenstopsFouten([
        'waarVindtHetEvenementPlaats' => ['buiten'],
        Tussenstops::FIELD => [TUSSENSTOP_ITEM => [
            Tussenstops::NAAM_FIELD => '',
            Tussenstops::LOCATIE_FIELD => null,
            Tussenstops::OMSCHRIJVING_FIELD => '',
        ]],
    ]);

    expect($errors)->toBe([]);

    Livewire::test(EventFormPage::class, ['draft' => tussenstopsConcept(['waarVindtHetEvenementPlaats' => ['route']])->id])
        ->assertSee('Tussenstop toevoegen');

    Livewire::test(EventFormPage::class, ['draft' => tussenstopsConcept(['waarVindtHetEvenementPlaats' => ['buiten']])->id])
        ->assertDontSee('Tussenstop toevoegen');
});

test('the help text of the description names what decides between a melding and a permit', function () {
    Livewire::test(EventFormPage::class, ['draft' => tussenstopsConcept([
        'waarVindtHetEvenementPlaats' => ['route'],
        Tussenstops::FIELD => [TUSSENSTOP_ITEM => [Tussenstops::NAAM_FIELD => 'Rustpunt']],
    ])->id])
        ->assertSee('hoeveel mensen er ongeveer tegelijk zijn')
        ->assertSee('van hoe laat tot hoe laat de tussenstop duurt')
        ->assertSee('of er muziek of ander geluid is')
        ->assertSee('tent, podium of springkussen')
        ->assertSee('of dat er een weg wordt afgesloten')
        ->assertSee('en of er eten of drinken (zeker alcohol) wordt bereid of verkocht');
});

test('a route holds at most twenty stops', function () {
    $stop = [
        Tussenstops::NAAM_FIELD => 'Rustpunt',
        Tussenstops::LOCATIE_FIELD => tussenstopKaart([tussenstopPuntFeature(5.69, 50.85)]),
        Tussenstops::OMSCHRIJVING_FIELD => 'Water en fruit.',
    ];
    $rijen = fn (int $aantal): array => array_combine(
        array_map(fn (int $i): string => "stop-{$i}", range(1, $aantal)),
        array_fill(0, $aantal, $stop),
    );

    $teVeel = tussenstopsFouten(['waarVindtHetEvenementPlaats' => ['route'], Tussenstops::FIELD => $rijen(21)]);
    $precies = tussenstopsFouten(['waarVindtHetEvenementPlaats' => ['route'], Tussenstops::FIELD => $rijen(20)]);

    expect($teVeel)->toHaveKey('data.'.Tussenstops::FIELD)
        ->and($precies)->toBe([]);
});
