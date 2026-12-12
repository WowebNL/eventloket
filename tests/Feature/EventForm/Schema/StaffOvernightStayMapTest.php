<?php

declare(strict_types=1);

/**
 * The question "Is er sprake van overnachten door personeel/organisatie?"
 * was asked, but a "Ja" led nowhere: the Repeater with the map of the
 * overnight stay by staff stayed hidden, because its visibility rule pointed
 * at the map inside it. The Repeater now shows under the same condition as
 * the one for the overnight stay by the public: overnight stays chosen as a
 * facility (A17) and "Ja" on the question.
 */

use App\Enums\Role;
use App\EventForm\Persistence\Draft;
use App\EventForm\Schema\Steps\VergunningsaanvraagVoorzieningenStep;
use App\EventForm\State\FormState;
use App\Filament\Organiser\Pages\EventFormPage;
use App\Models\Organisation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

const STAFF_REPEATER = 'opWelkeLocatieOfLocatiesIsErSprakeVanOvernachtenDoorPersoneelOrganisatie2';
const STAFF_REPEATER_LABEL = 'Op welke locatie of locaties is er sprake van overnachten door personeel/organisatie?';

beforeEach(function () {
    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    Filament::setTenant($this->organisation);
});

/** @param  array<string, mixed>  $values */
function staffMapForm(array $values): mixed
{
    $draft = Draft::create([
        'user_id' => test()->user->id,
        'organisation_id' => test()->organisation->id,
        'state' => (new FormState(values: $values))->toSnapshot(),
        'current_step_key' => VergunningsaanvraagVoorzieningenStep::UUID,
    ]);

    return Livewire::test(EventFormPage::class, ['draft' => $draft->id]);
}

/** @return array<string, list<string>> */
function voorzieningenStepErrors(mixed $component): array
{
    $page = $component->instance();
    $wizard = $page->form->getComponents(withHidden: true)[0];
    foreach ($wizard->getChildSchema()->getComponents(withHidden: true) as $step) {
        $key = $step->getKey();
        if ((str_starts_with($key, 'form.') ? substr($key, 5) : $key) !== VergunningsaanvraagVoorzieningenStep::UUID) {
            continue;
        }
        try {
            $step->getChildSchema()->validate();
        } catch (ValidationException $e) {
            return $e->errors();
        }
    }

    return [];
}

test('the visibility rule shows the staff repeater only on "Ja"', function () {
    $state = new FormState;
    expect($state->isFieldHidden(STAFF_REPEATER))->toBeNull();

    $state->setField('isErSprakeVanOvernachtenDoorPubliekDeelnemers1', 'Ja');
    expect($state->isFieldHidden(STAFF_REPEATER))->toBeFalse();

    $state->setField('isErSprakeVanOvernachtenDoorPubliekDeelnemers1', 'Nee');
    expect($state->isFieldHidden(STAFF_REPEATER))->toBeNull();
});

test('overnight stays with staff staying overnight show the staff map', function () {
    staffMapForm([
        'welkeVoorzieningenZijnAanwezigBijUwEvenement' => ['A17'],
        'isErSprakeVanOvernachtenDoorPubliekDeelnemers1' => 'Ja',
    ])->assertSee(STAFF_REPEATER_LABEL);
});

test('the staff map hides when staff does not stay overnight', function (array $values) {
    staffMapForm($values)->assertDontSee(STAFF_REPEATER_LABEL);
})->with([
    'answered "Nee"' => [['welkeVoorzieningenZijnAanwezigBijUwEvenement' => ['A17'], 'isErSprakeVanOvernachtenDoorPubliekDeelnemers1' => 'Nee']],
    'not answered' => [['welkeVoorzieningenZijnAanwezigBijUwEvenement' => ['A17']]],
    'no overnight stays chosen' => [['welkeVoorzieningenZijnAanwezigBijUwEvenement' => ['A15'], 'isErSprakeVanOvernachtenDoorPubliekDeelnemers1' => 'Ja']],
]);

test('a staff map item without a point blocks the step', function () {
    $component = staffMapForm([
        'welkeVoorzieningenZijnAanwezigBijUwEvenement' => ['A17'],
        'isErSprakeVanOvernachtenDoorPubliekDeelnemers' => 'Nee',
        'isErSprakeVanOvernachtenDoorPubliekDeelnemers1' => 'Ja',
        STAFF_REPEATER => ['3f1c2b9e-0000-4000-8000-00000000c001' => [
            'locatieVanOvernachtenDoorPersoneelOrganisatie1' => [
                'lat' => 50.85, 'lng' => 5.69, 'zoom' => 15,
                'geojson' => ['type' => 'FeatureCollection', 'features' => []],
            ],
        ]],
    ]);

    $messages = [];
    foreach (voorzieningenStepErrors($component) as $key => $errors) {
        if (str_starts_with($key, 'data.'.STAFF_REPEATER.'.')) {
            $messages = [...$messages, ...$errors];
        }
    }

    expect($messages)->toBe(['Locatie van overnachten door personeel/organisatie is verplicht.']);
});
