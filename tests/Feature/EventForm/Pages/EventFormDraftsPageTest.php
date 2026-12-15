<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Enums\ZaakRelatieType;
use App\Enums\ZaaktypeRole;
use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftStore;
use App\EventForm\Schema\EventFormSchema;
use App\EventForm\Schema\Steps\TijdenStep;
use App\EventForm\Schema\Steps\Vragenboom2Step;
use App\EventForm\State\FormState;
use App\EventForm\Support\RouteGrensgemeenteAanvraag;
use App\EventForm\Support\Tussenstops;
use App\Filament\Organiser\Pages\EventFormDraftsPage;
use App\Filament\Organiser\Pages\EventFormPage;
use App\Models\Municipality;
use App\Models\MunicipalityFormQuestion;
use App\Models\MunicipalityZaaktypeMapping;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\ZaakRelatie;
use App\Models\Zaaktype;
use App\Support\Uploads\FormUploadFiles;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);

    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    Filament::setTenant($this->organisation);
});

function maakConcept(User $user, Organisation $organisation, array $values = [], ?string $stepKey = null): Draft
{
    return Draft::create([
        'user_id' => $user->id,
        'organisation_id' => $organisation->id,
        'state' => ['values' => $values, 'system' => []],
        'name' => $values['watIsDeNaamVanHetEvenementVergunning'] ?? null,
        'current_step_key' => $stepKey,
    ]);
}

test('zonder concepten wordt direct een vers concept aangemaakt en doorgestuurd naar het formulier', function () {
    $this->get(EventFormDraftsPage::getUrl(['tenant' => $this->organisation]))
        ->assertRedirect();

    $draft = Draft::sole();
    expect($draft->user_id)->toBe($this->user->id)
        ->and($draft->organisation_id)->toBe($this->organisation->id);
});

test('met concepten toont het overzicht alleen eigen concepten binnen de organisatie', function () {
    $own = maakConcept($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Eigen feest']);

    // Collega binnen dezelfde organisatie én een eigen concept in een
    // andere organisatie: beide horen onzichtbaar te zijn.
    $collega = User::factory()->create(['role' => Role::Organiser]);
    $collega->organisations()->attach($this->organisation->id, ['role' => 'admin']);
    $vanCollega = maakConcept($collega, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Collega-feest']);

    $andereOrg = Organisation::factory()->create();
    $this->user->organisations()->attach($andereOrg->id, ['role' => 'admin']);
    $inAndereOrg = maakConcept($this->user, $andereOrg, ['watIsDeNaamVanHetEvenementVergunning' => 'Ander-org-feest']);

    Livewire::test(EventFormDraftsPage::class)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$vanCollega, $inAndereOrg]);
});

test('de voortgangskolom toont de stap-positie van het concept', function () {
    $draft = maakConcept($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Feest'], TijdenStep::UUID);

    // Dit concept heeft geen aanvullende vragen, dus de wizard telt de stap
    // "Aanvullende vragen" niet mee.
    $uuids = EventFormSchema::stepUuidsInOrder(withAanvullendeVragen: false);
    $position = array_search(TijdenStep::UUID, $uuids, true) + 1;

    Livewire::test(EventFormDraftsPage::class)
        ->assertCanSeeTableRecords([$draft])
        ->assertSee('Stap '.$position.' van '.count($uuids));
});

test('de voortgangskolom telt de stap Aanvullende vragen mee zodra de gemeente er heeft', function () {
    $draft = maakConcept($this->user, $this->organisation, [
        'watIsDeNaamVanHetEvenementVergunning' => 'Feest',
        'gemeenteVariabelen' => [
            'extra_questions' => [
                ['id' => 1, 'type' => 'text', 'label' => 'Nog iets?', 'options' => []],
            ],
        ],
    ], TijdenStep::UUID);

    $uuids = EventFormSchema::stepUuidsInOrder(withAanvullendeVragen: true);
    $position = array_search(TijdenStep::UUID, $uuids, true) + 1;

    Livewire::test(EventFormDraftsPage::class)
        ->assertCanSeeTableRecords([$draft])
        ->assertSee('Stap '.$position.' van '.count($uuids));
});

test('de formulier-route bevat het draft-id als pad-segment', function () {
    $draft = maakConcept($this->user, $this->organisation, ['x' => 1]);

    expect(EventFormPage::getUrl(['draft' => $draft, 'tenant' => $this->organisation]))
        ->toEndWith("/aanvraag/{$draft->id}");
});

test('de verwijderen-actie verwijdert het concept', function () {
    $draft = maakConcept($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Weg ermee']);
    // Tweede concept zodat mount() niet redirect na verwijdering.
    maakConcept($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Blijft']);

    Livewire::test(EventFormDraftsPage::class)
        ->callAction(TestAction::make('verwijderen')->table($draft));

    expect(Draft::whereKey($draft->id)->exists())->toBeFalse();
});

test('the delete action of the list also removes the uploads of the concept', function () {
    // The rows of the list are loaded without their state (see
    // Draft::LIST_COLUMNS), while the upload paths live in that state.
    Storage::fake('local');
    $path = "event-form-uploads/{$this->organisation->uuid}/plan.pdf";
    Storage::disk('local')->put($path, 'plan');

    $draft = maakConcept($this->user, $this->organisation, ['veiligheidsplan' => $path]);
    maakConcept($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Blijft']);

    Livewire::test(EventFormDraftsPage::class)
        ->callAction(TestAction::make('verwijderen')->table($draft));

    expect(Draft::whereKey($draft->id)->exists())->toBeFalse()
        ->and(Storage::disk('local')->exists($path))->toBeFalse();
});

test('start nieuwe aanvraag maakt een concept aan en stuurt door naar het formulier', function () {
    maakConcept($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Bestaand']);

    Livewire::test(EventFormDraftsPage::class)
        ->callAction('startNieuweAanvraag')
        ->assertRedirect();

    expect(Draft::ownedBy($this->user, $this->organisation)->count())->toBe(2);
});

test('start nieuwe aanvraag blokkeert met een melding wanneer het maximum is bereikt', function () {
    foreach (range(1, DraftStore::MAX_DRAFTS) as $i) {
        maakConcept($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => "Concept {$i}"]);
    }

    Livewire::test(EventFormDraftsPage::class)
        ->callAction('startNieuweAanvraag')
        ->assertNotified('Maximum aantal concepten bereikt');

    expect(Draft::ownedBy($this->user, $this->organisation)->count())->toBe(DraftStore::MAX_DRAFTS);
});

function zaakMetSnapshotVoor(User $user, Organisation $organisation, array $values): Zaak
{
    $municipality = Municipality::factory()->create();
    $zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $municipality->id,
        'is_active' => true,
    ]);

    return Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $organisation->id,
        'organiser_user_id' => $user->id,
        'form_state_snapshot' => ['values' => $values, 'system' => []],
    ]);
}

test('prefill_from_zaak zet de prefill in een nieuw concept zonder bestaande concepten te raken', function () {
    $bestaand = maakConcept($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Bestaand concept']);
    $zaak = zaakMetSnapshotVoor($this->user, $this->organisation, [
        'watIsDeNaamVanHetEvenementVergunning' => 'Buurtfeest 2027',
    ]);

    $component = Livewire::withQueryParams(['prefill_from_zaak' => $zaak->id])
        ->test(EventFormDraftsPage::class);

    $nieuw = Draft::ownedBy($this->user, $this->organisation)
        ->whereKeyNot($bestaand->id)
        ->sole();

    // De redirect draagt `bron=hergebruik` zodat het formulier de
    // hergebruik-melding toont i.p.v. "Concept hervat".
    $component->assertRedirect(EventFormPage::getUrl(['draft' => $nieuw, 'bron' => 'hergebruik']));

    expect($nieuw->name)->toBe('Buurtfeest 2027')
        ->and(FormState::fromSnapshot($bestaand->refresh()->state)->get('watIsDeNaamVanHetEvenementVergunning'))
        ->toBe('Bestaand concept');
});

test('prefill_from_zaak blokkeert met een melding wanneer het maximum is bereikt', function () {
    foreach (range(1, DraftStore::MAX_DRAFTS) as $i) {
        maakConcept($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => "Concept {$i}"]);
    }
    $zaak = zaakMetSnapshotVoor($this->user, $this->organisation, [
        'watIsDeNaamVanHetEvenementVergunning' => 'Past er niet meer bij',
    ]);

    Livewire::withQueryParams(['prefill_from_zaak' => $zaak->id])
        ->test(EventFormDraftsPage::class)
        ->assertNotified('Hergebruik niet mogelijk');

    expect(Draft::ownedBy($this->user, $this->organisation)->count())->toBe(DraftStore::MAX_DRAFTS);
});

/**
 * Issue #10: "Definitieve aanvraag indienen" on a vooraankondiging. The
 * prefill flow detects that the source zaak is a vooraankondiging, flips
 * the form to the regular aanvraag flow, presets the link fields and
 * records the origin on the concept.
 */
function vooraankondigingMetSnapshotVoor(User $user, Organisation $organisation, array $values): Zaak
{
    $municipality = Municipality::factory()->create();
    $zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $municipality->id,
        'name' => 'Vooraankondiging gemeente Test',
        'is_active' => true,
    ]);

    return Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $organisation->id,
        'organiser_user_id' => $user->id,
        'form_state_snapshot' => ['values' => $values, 'system' => []],
    ]);
}

test('prefill_from_zaak legt de bron-zaak vast op het nieuwe concept', function () {
    $zaak = zaakMetSnapshotVoor($this->user, $this->organisation, [
        'watIsDeNaamVanHetEvenementVergunning' => 'Buurtfeest 2027',
    ]);

    Livewire::withQueryParams(['prefill_from_zaak' => $zaak->id])
        ->test(EventFormDraftsPage::class);

    expect(Draft::ownedBy($this->user, $this->organisation)->sole()->source_zaak_id)->toBe($zaak->id);
});

test('prefill vanaf een vooraankondiging zet de omzettings-presets in het concept', function () {
    $vooraankondiging = vooraankondigingMetSnapshotVoor($this->user, $this->organisation, [
        'watIsDeNaamVanHetEvenementVergunning' => 'Kermis 2027',
        'waarvoorWiltUEventloketGebruiken' => 'vooraankondiging',
    ]);

    Livewire::withQueryParams(['prefill_from_zaak' => $vooraankondiging->id])
        ->test(EventFormDraftsPage::class);

    $draft = Draft::ownedBy($this->user, $this->organisation)->sole();
    $state = FormState::fromSnapshot($draft->state);

    expect($draft->source_zaak_id)->toBe($vooraankondiging->id)
        // The copied snapshot said "vooraankondiging"; without this flip
        // the organiser would file a second vooraankondiging instead of
        // the definitive aanvraag.
        ->and($state->get('waarvoorWiltUEventloketGebruiken'))->toBe('evenement')
        ->and($state->get(Vragenboom2Step::HEEFT_VOORAANKONDIGING_FIELD))->toBe('Ja')
        ->and($state->get(Vragenboom2Step::VOORAANKONDIGING_ZAAK_FIELD))->toBe($vooraankondiging->id)
        ->and($state->get(Vragenboom2Step::VOORAANKONDIGING_ZAAKNUMMER_FIELD))->toBe($vooraankondiging->public_id);
});

test('prefill vanaf een gewone zaak zet geen omzettings-presets', function () {
    $zaak = zaakMetSnapshotVoor($this->user, $this->organisation, [
        'watIsDeNaamVanHetEvenementVergunning' => 'Buurtfeest 2027',
        'waarvoorWiltUEventloketGebruiken' => 'evenement',
    ]);

    Livewire::withQueryParams(['prefill_from_zaak' => $zaak->id])
        ->test(EventFormDraftsPage::class);

    $state = FormState::fromSnapshot(Draft::ownedBy($this->user, $this->organisation)->sole()->state);

    expect($state->get(Vragenboom2Step::HEEFT_VOORAANKONDIGING_FIELD))->toBeNull()
        ->and($state->get(Vragenboom2Step::VOORAANKONDIGING_ZAAK_FIELD))->toBeNull();
});

test('prefill vanaf een via de koppeling herkende vooraankondiging zet de omzettings-presets', function () {
    // Same conversion, but for a municipality on its own ZGW instance: the
    // zaaktype name is the external omschrijving, so only the koppeling
    // identifies the vooraankondiging.
    $municipality = Municipality::factory()->create();

    MunicipalityZaaktypeMapping::create([
        'municipality_id' => $municipality->id,
        'role' => ZaaktypeRole::Vooraankondiging,
        'zaaktype_identificatie' => 'EXT-1',
    ]);

    $zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $municipality->id,
        'identificatie' => 'EXT-1',
        'name' => 'Activiteit behandelen',
        'role' => ZaaktypeRole::Vooraankondiging,
        'is_active' => true,
    ]);

    $vooraankondiging = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'organiser_user_id' => $this->user->id,
        'form_state_snapshot' => ['values' => [
            'watIsDeNaamVanHetEvenementVergunning' => 'Kermis 2027',
            'waarvoorWiltUEventloketGebruiken' => 'vooraankondiging',
        ], 'system' => []],
    ]);

    Livewire::withQueryParams(['prefill_from_zaak' => $vooraankondiging->id])
        ->test(EventFormDraftsPage::class);

    $state = FormState::fromSnapshot(Draft::ownedBy($this->user, $this->organisation)->sole()->state);

    expect($state->get('waarvoorWiltUEventloketGebruiken'))->toBe('evenement')
        ->and($state->get(Vragenboom2Step::HEEFT_VOORAANKONDIGING_FIELD))->toBe('Ja')
        ->and($state->get(Vragenboom2Step::VOORAANKONDIGING_ZAAK_FIELD))->toBe($vooraankondiging->id);
});

/**
 * The answers to the municipality's own extra questions. The generic prefill
 * drops them, but converting a vooraankondiging into the definitive aanvraag
 * keeps the event at the same municipality, so they are carried over.
 */
function vooraankondigingMetEigenVragen(User $user, Organisation $organisation, callable $questions): array
{
    $vooraankondiging = vooraankondigingMetSnapshotVoor($user, $organisation, []);
    $municipality = $vooraankondiging->municipality;

    $made = $questions($municipality);

    return [$vooraankondiging, $municipality, $made];
}

function zetSnapshot(Zaak $zaak, array $values): void
{
    $zaak->update(['form_state_snapshot' => ['values' => [
        'watIsDeNaamVanHetEvenementVergunning' => 'Kermis 2027',
        'waarvoorWiltUEventloketGebruiken' => 'vooraankondiging',
        ...$values,
    ], 'system' => []]]);
}

function conceptStateNaPrefill(Zaak $zaak, User $user, Organisation $organisation): FormState
{
    Livewire::withQueryParams(['prefill_from_zaak' => $zaak->id])
        ->test(EventFormDraftsPage::class);

    return FormState::fromSnapshot(Draft::ownedBy($user, $organisation)->sole()->state);
}

test('omzetten van een vooraankondiging neemt de antwoorden op de eigen vragen mee', function () {
    [$vooraankondiging, , $q] = vooraankondigingMetEigenVragen($this->user, $this->organisation, fn (Municipality $m): array => [
        'tekst' => MunicipalityFormQuestion::factory()->for($m)->create(['order' => 1]),
        'radio' => MunicipalityFormQuestion::factory()->for($m)->radio(['Ja', 'Nee'])->create(['order' => 2]),
        'vinkjes' => MunicipalityFormQuestion::factory()->for($m)->checkboxes(['Podium', 'Tent', 'Kraam'])->create(['order' => 3]),
        'beidePaden' => MunicipalityFormQuestion::factory()->for($m)
            ->forAanvraagTypes([ZaaktypeRole::Vooraankondiging->value, ZaaktypeRole::Vergunning->value])->create(['order' => 4]),
    ]);

    zetSnapshot($vooraankondiging, [
        "extraVraag_{$q['tekst']->id}" => 'Een springkussen',
        "extraVraag_{$q['radio']->id}" => 'Ja',
        "extraVraag_{$q['vinkjes']->id}" => ['Podium', 'Kraam'],
        "extraVraag_{$q['beidePaden']->id}" => 'Op beide paden',
    ]);

    $state = conceptStateNaPrefill($vooraankondiging, $this->user, $this->organisation);

    expect($state->get("extraVraag_{$q['tekst']->id}"))->toBe('Een springkussen')
        ->and($state->get("extraVraag_{$q['radio']->id}"))->toBe('Ja')
        ->and($state->get("extraVraag_{$q['vinkjes']->id}"))->toBe(['Podium', 'Kraam'])
        ->and($state->get("extraVraag_{$q['beidePaden']->id}"))->toBe('Op beide paden')
        // The other presets of the conversion still apply.
        ->and($state->get('waarvoorWiltUEventloketGebruiken'))->toBe('evenement')
        ->and($state->get(Vragenboom2Step::VOORAANKONDIGING_ZAAK_FIELD))->toBe($vooraankondiging->id);
});

test('omzetten neemt geen antwoord mee op een vraag die niet op het vergunningpad staat', function () {
    [$vooraankondiging, , $q] = vooraankondigingMetEigenVragen($this->user, $this->organisation, fn (Municipality $m): array => [
        'alleenVooraankondiging' => MunicipalityFormQuestion::factory()->for($m)
            ->forAanvraagTypes([ZaaktypeRole::Vooraankondiging->value])->create(['order' => 1]),
        'alleenMelding' => MunicipalityFormQuestion::factory()->for($m)
            ->forAanvraagTypes([ZaaktypeRole::Melding->value])->create(['order' => 2]),
    ]);

    zetSnapshot($vooraankondiging, [
        "extraVraag_{$q['alleenVooraankondiging']->id}" => 'Alleen bij de vooraankondiging',
        "extraVraag_{$q['alleenMelding']->id}" => 'Alleen bij een melding',
    ]);

    $state = conceptStateNaPrefill($vooraankondiging, $this->user, $this->organisation);

    expect($state->get("extraVraag_{$q['alleenVooraankondiging']->id}"))->toBeNull()
        ->and($state->get("extraVraag_{$q['alleenMelding']->id}"))->toBeNull();
});

test('omzetten neemt geen antwoord mee op een vraag die de gemeente niet meer actief heeft', function () {
    [$vooraankondiging, , $q] = vooraankondigingMetEigenVragen($this->user, $this->organisation, fn (Municipality $m): array => [
        'inactief' => MunicipalityFormQuestion::factory()->for($m)->inactive()->create(['order' => 1]),
    ]);

    zetSnapshot($vooraankondiging, [
        "extraVraag_{$q['inactief']->id}" => 'Een vraag die uit staat',
    ]);

    $state = conceptStateNaPrefill($vooraankondiging, $this->user, $this->organisation);

    expect($state->get("extraVraag_{$q['inactief']->id}"))->toBeNull();
});

test('omzetten neemt geen antwoord mee op een vraag van een andere gemeente', function () {
    [$vooraankondiging] = vooraankondigingMetEigenVragen($this->user, $this->organisation, fn (): array => []);
    $vanElders = MunicipalityFormQuestion::factory()->for(Municipality::factory())->create(['order' => 1]);

    zetSnapshot($vooraankondiging, [
        "extraVraag_{$vanElders->id}" => 'Hoort bij een andere gemeente',
    ]);

    $state = conceptStateNaPrefill($vooraankondiging, $this->user, $this->organisation);

    expect($state->get("extraVraag_{$vanElders->id}"))->toBeNull();
});

test('omzetten laat keuzes vallen die de vraag niet meer aanbiedt', function () {
    [$vooraankondiging, , $q] = vooraankondigingMetEigenVragen($this->user, $this->organisation, fn (Municipality $m): array => [
        'radio' => MunicipalityFormQuestion::factory()->for($m)->radio(['Ja', 'Nee'])->create(['order' => 1]),
        'vinkjes' => MunicipalityFormQuestion::factory()->for($m)->checkboxes(['Podium', 'Tent'])->create(['order' => 2]),
        'vinkjesWeg' => MunicipalityFormQuestion::factory()->for($m)->checkboxes(['Podium', 'Tent'])->create(['order' => 3]),
        'leeg' => MunicipalityFormQuestion::factory()->for($m)->create(['order' => 4]),
    ]);

    zetSnapshot($vooraankondiging, [
        "extraVraag_{$q['radio']->id}" => 'Misschien',
        "extraVraag_{$q['vinkjes']->id}" => ['Podium', 'Kraam'],
        "extraVraag_{$q['vinkjesWeg']->id}" => ['Kraam'],
        "extraVraag_{$q['leeg']->id}" => '   ',
    ]);

    $state = conceptStateNaPrefill($vooraankondiging, $this->user, $this->organisation);

    expect($state->get("extraVraag_{$q['radio']->id}"))->toBeNull()
        ->and($state->get("extraVraag_{$q['vinkjes']->id}"))->toBe(['Podium'])
        ->and($state->get("extraVraag_{$q['vinkjesWeg']->id}"))->toBeNull()
        ->and($state->get("extraVraag_{$q['leeg']->id}"))->toBeNull();
});

test('herhalen van een gewone aanvraag neemt de antwoorden op de eigen vragen nog steeds niet mee', function () {
    $zaak = zaakMetSnapshotVoor($this->user, $this->organisation, []);
    $vraag = MunicipalityFormQuestion::factory()->for($zaak->municipality)->create(['order' => 1]);
    $zaak->update(['form_state_snapshot' => ['values' => [
        'watIsDeNaamVanHetEvenementVergunning' => 'Buurtfeest 2027',
        'waarvoorWiltUEventloketGebruiken' => 'evenement',
        "extraVraag_{$vraag->id}" => 'Een springkussen',
    ], 'system' => []]]);

    $state = conceptStateNaPrefill($zaak, $this->user, $this->organisation);

    expect($state->get('watIsDeNaamVanHetEvenementVergunning'))->toBe('Buurtfeest 2027')
        ->and($state->get("extraVraag_{$vraag->id}"))->toBeNull();
});

test('een vooraankondiging die al is opgevolgd neemt bij herhalen geen antwoorden op de eigen vragen mee', function () {
    [$vooraankondiging, , $q] = vooraankondigingMetEigenVragen($this->user, $this->organisation, fn (Municipality $m): array => [
        'tekst' => MunicipalityFormQuestion::factory()->for($m)->create(['order' => 1]),
    ]);
    zetSnapshot($vooraankondiging, ["extraVraag_{$q['tekst']->id}" => 'Een springkussen']);

    $opvolger = zaakMetSnapshotVoor($this->user, $this->organisation, []);
    ZaakRelatie::create([
        'zaak_id' => $opvolger->id,
        'gerelateerde_zaak_id' => $vooraankondiging->id,
        'type' => ZaakRelatieType::VervangtVooraankondiging,
    ]);

    $state = conceptStateNaPrefill($vooraankondiging, $this->user, $this->organisation);

    expect($state->get("extraVraag_{$q['tekst']->id}"))->toBeNull();
});

/**
 * Issue #9: "Aanvraag voor de andere gemeente starten" on a route aanvraag
 * whose route runs between two municipalities. The same prefill flow handles
 * it, but only when the url carries the conversion marker: the generic repeat
 * action points at this page with the same source and must keep doing what its
 * own tooltip promises.
 */
function routeZaakMetGrensgemeenteVoor(User $user, Organisation $organisation, array $extraValues = [], string $eigenBrk = 'GM0001'): Zaak
{
    $eigen = Municipality::firstOrCreate(
        ['brk_identification' => $eigenBrk],
        Municipality::factory()->make(['brk_identification' => $eigenBrk, 'name' => 'Gemeente '.$eigenBrk])->getAttributes(),
    );
    foreach (['GM0001', 'GM0002'] as $brk) {
        Municipality::firstOrCreate(
            ['brk_identification' => $brk],
            Municipality::factory()->make(['brk_identification' => $brk, 'name' => 'Gemeente '.$brk])->getAttributes(),
        );
    }

    $zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $eigen->id,
        'role' => ZaaktypeRole::Vergunning,
        'triggers_route_check' => true,
        'is_active' => true,
    ]);

    return Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $organisation->id,
        'organiser_user_id' => $user->id,
        'form_state_snapshot' => ['values' => array_merge([
            'watIsDeNaamVanHetEvenementVergunning' => 'Wandeltocht 2027',
            'waarvoorWiltUEventloketGebruiken' => 'evenement',
            'userSelectGemeente' => $eigenBrk,
            'inGemeentenResponse' => ['line' => [
                'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
                'end' => ['brk_identification' => 'GM0002', 'name' => 'Eindgemeente'],
                'start_end_equal' => false,
            ]],
        ], $extraValues), 'system' => []],
    ]);
}

/** @return array<string, string> */
function metConversieMarker(Zaak $bron): array
{
    return [
        'prefill_from_zaak' => $bron->id,
        'conversie' => EventFormDraftsPage::CONVERSIE_ROUTE_GRENSGEMEENTE,
    ];
}

test('prefill met de conversie-marker zet de grensgemeente-presets in het concept', function () {
    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation);

    Livewire::withQueryParams(metConversieMarker($bron))
        ->test(EventFormDraftsPage::class);

    $draft = Draft::ownedBy($this->user, $this->organisation)->sole();
    $state = FormState::fromSnapshot($draft->state);

    expect($draft->source_zaak_id)->toBe($bron->id)
        // The prefill wipes the location-dependent state, the municipality
        // choice included; the conversion puts the counterpart back so the
        // second aanvraag lands there instead of with the first one again.
        ->and($state->get('userSelectGemeente'))->toBe('GM0002')
        ->and($state->get(RouteGrensgemeenteAanvraag::GEMEENTE_FIELD))->toBe('GM0002')
        ->and($state->get(RouteGrensgemeenteAanvraag::GEMEENTE_NAAM_FIELD))->toBe('Eindgemeente')
        ->and($state->get(RouteGrensgemeenteAanvraag::KANT_FIELD))->toBe(RouteGrensgemeenteAanvraag::KANT_EIND)
        ->and($state->get(RouteGrensgemeenteAanvraag::BRON_ZAAK_FIELD))->toBe($bron->id)
        ->and($state->get(RouteGrensgemeenteAanvraag::BRON_ZAAKNUMMER_FIELD))->toBe($bron->public_id)
        // The fetched municipality response belongs to the first location and
        // is rebuilt by the location gate, so it must not travel along.
        ->and($state->get('inGemeentenResponse'))->toBeNull();
});

test('prefill met de conversie-marker wijst in het spiegelgeval naar de startgemeente', function () {
    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation, eigenBrk: 'GM0002');

    Livewire::withQueryParams(metConversieMarker($bron))
        ->test(EventFormDraftsPage::class);

    $state = FormState::fromSnapshot(Draft::ownedBy($this->user, $this->organisation)->sole()->state);

    expect($state->get('userSelectGemeente'))->toBe('GM0001')
        ->and($state->get(RouteGrensgemeenteAanvraag::GEMEENTE_NAAM_FIELD))->toBe('Startgemeente')
        ->and($state->get(RouteGrensgemeenteAanvraag::KANT_FIELD))->toBe(RouteGrensgemeenteAanvraag::KANT_START);
});

test('prefill zonder de conversie-marker zet geen grensgemeente-presets', function () {
    // This is the generic "start a new aanvraag with these data" button on
    // exactly the kind of zaak where the follow-up is on offer. That button
    // promises a plain repeat and has to deliver one.
    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation);

    $component = Livewire::withQueryParams(['prefill_from_zaak' => $bron->id])
        ->test(EventFormDraftsPage::class);

    $draft = Draft::ownedBy($this->user, $this->organisation)->sole();
    $state = FormState::fromSnapshot($draft->state);

    expect($state->get(RouteGrensgemeenteAanvraag::BRON_ZAAK_FIELD))->toBeNull()
        ->and($state->get(RouteGrensgemeenteAanvraag::GEMEENTE_FIELD))->toBeNull()
        ->and($state->get('userSelectGemeente'))->toBeNull();

    $component->assertRedirect(EventFormPage::getUrl(['draft' => $draft, 'bron' => 'hergebruik']));
});

test('prefill met de conversie-marker stuurt door met bron=route-grensgemeente', function () {
    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation);

    $component = Livewire::withQueryParams(metConversieMarker($bron))
        ->test(EventFormDraftsPage::class);

    $draft = Draft::ownedBy($this->user, $this->organisation)->sole();

    $component->assertRedirect(EventFormPage::getUrl([
        'draft' => $draft,
        'bron' => EventFormDraftsPage::BRON_ROUTE_GRENSGEMEENTE,
    ]));
});

test('de marker alleen is niet genoeg: een route met gelijk start- en eindpunt krijgt geen presets', function () {
    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation, [
        'inGemeentenResponse' => ['line' => [
            'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
            'end' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
            'start_end_equal' => true,
        ]],
    ]);

    $component = Livewire::withQueryParams(metConversieMarker($bron))
        ->test(EventFormDraftsPage::class);

    $draft = Draft::ownedBy($this->user, $this->organisation)->sole();
    $state = FormState::fromSnapshot($draft->state);

    expect($state->get(RouteGrensgemeenteAanvraag::BRON_ZAAK_FIELD))->toBeNull()
        ->and($state->get('userSelectGemeente'))->toBeNull();

    $component->assertRedirect(EventFormPage::getUrl(['draft' => $draft, 'bron' => 'hergebruik']));
});

test('de marker alleen is niet genoeg: een al opgevolgde route-aanvraag krijgt geen presets', function () {
    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation);

    $vervolg = Zaak::factory()->create([
        'zaaktype_id' => $bron->zaaktype_id,
        'organisation_id' => $this->organisation->id,
    ]);
    ZaakRelatie::create([
        'zaak_id' => $vervolg->id,
        'gerelateerde_zaak_id' => $bron->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);

    Livewire::withQueryParams(metConversieMarker($bron))
        ->test(EventFormDraftsPage::class);

    $state = FormState::fromSnapshot(Draft::ownedBy($this->user, $this->organisation)->sole()->state);

    expect($state->get(RouteGrensgemeenteAanvraag::BRON_ZAAK_FIELD))->toBeNull();
});

test('een herhaling van de tweede aanvraag draagt de presets niet opnieuw mee', function () {
    // The second aanvraag carries the presets in its own snapshot. A repeat of
    // it must not silently claim to continue the same source a second time.
    $eind = Municipality::factory()->create(['brk_identification' => 'GM0009', 'name' => 'Eindgemeente']);
    $tweede = Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create([
            'municipality_id' => $eind->id,
            'role' => ZaaktypeRole::Vergunning,
            'is_active' => true,
        ])->id,
        'organisation_id' => $this->organisation->id,
        'organiser_user_id' => $this->user->id,
        'form_state_snapshot' => ['values' => [
            'watIsDeNaamVanHetEvenementVergunning' => 'Wandeltocht 2027',
            RouteGrensgemeenteAanvraag::BRON_ZAAK_FIELD => '00000000-0000-0000-0000-000000000001',
            RouteGrensgemeenteAanvraag::BRON_ZAAKNUMMER_FIELD => 'ZAAK-1',
            RouteGrensgemeenteAanvraag::GEMEENTE_FIELD => 'GM0009',
            RouteGrensgemeenteAanvraag::GEMEENTE_NAAM_FIELD => 'Eindgemeente',
            RouteGrensgemeenteAanvraag::KANT_FIELD => RouteGrensgemeenteAanvraag::KANT_EIND,
        ], 'system' => []],
    ]);

    Livewire::withQueryParams(['prefill_from_zaak' => $tweede->id])
        ->test(EventFormDraftsPage::class);

    $state = FormState::fromSnapshot(Draft::ownedBy($this->user, $this->organisation)->sole()->state);

    foreach (RouteGrensgemeenteAanvraag::PRESET_KEYS as $key) {
        expect($state->get($key))->toBeNull();
    }
});

test('de tweede aanvraag krijgt de bijlagen van de bron-zaak net als een herhaling', function () {
    // The second aanvraag is a prefill of the source zaak like any repeat, so
    // the attachments come along the same way: as own copies under new
    // paths, never as the stored paths of the source zaak.
    Storage::fake('local');
    $dir = FormUploadFiles::directoryOf($this->organisation);
    $sourcePath = "{$dir}01JROUTEPLAN.pdf";
    $content = "%PDF-1.4\n% route\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    Storage::disk('local')->put($sourcePath, $content);

    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation, [
        'veiligheidsplan' => $sourcePath,
        'veiligheidsplan_namen' => 'Plan.pdf',
    ]);
    $bron->update(['zgw_zaak_url' => null]);

    Livewire::withQueryParams(metConversieMarker($bron))
        ->test(EventFormDraftsPage::class);

    $state = FormState::fromSnapshot(Draft::ownedBy($this->user, $this->organisation)->sole()->state);
    $copy = $state->get('veiligheidsplan');

    expect($state->get(RouteGrensgemeenteAanvraag::GEMEENTE_FIELD))->toBe('GM0002')
        ->and($copy)->toBeString()
        ->and($copy)->not->toBe($sourcePath)
        ->and(Storage::disk('local')->get($copy))->toBe($content)
        ->and($state->get('veiligheidsplan_namen'))->toBe('Plan.pdf');
});

test('de tweede aanvraag noemt de bijlagen die niet konden worden overgenomen', function () {
    // The form explains the second aanvraag with its own notification, and
    // that must not swallow the one that names the attachments to upload
    // again.
    Storage::fake('local');
    $dir = FormUploadFiles::directoryOf($this->organisation);

    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation, [
        'veiligheidsplan' => "{$dir}01JROUTEWEG.pdf",
        'veiligheidsplan_namen' => 'Plan.pdf',
    ]);
    $bron->update(['zgw_zaak_url' => null]);

    Livewire::withQueryParams(metConversieMarker($bron))
        ->test(EventFormDraftsPage::class);
    $draft = Draft::ownedBy($this->user, $this->organisation)->sole();

    Livewire::withQueryParams(['bron' => EventFormDraftsPage::BRON_ROUTE_GRENSGEMEENTE])
        ->test(EventFormPage::class, ['draft' => $draft->id]);

    // Read the sent notifications the way the notifications component does.
    $component = new Notifications;
    $component->mount();
    $titles = $component->notifications->map(fn (Notification $notification): ?string => $notification->getTitle())->values()->all();
    $warning = $component->notifications->first(fn (Notification $notification): bool => $notification->getTitle() === 'Niet alle bijlagen zijn overgenomen');

    expect($titles)->toContain('Tweede aanvraag voor de andere gemeente')
        ->and($warning)->not->toBeNull()
        ->and((string) $warning->getBody())->toContain('<li>Plan.pdf</li>');
});

/**
 * The intermediate stops of a submitted route aanvraag, plus the municipalities
 * the submission determined for them.
 *
 * @return array<string, mixed>
 */
function routeTussenstopsWaarden(): array
{
    return [
        'waarVindtHetEvenementPlaats' => ['route'],
        Tussenstops::FIELD => [
            'r1' => [
                Tussenstops::NAAM_FIELD => 'Rustpunt halverwege',
                Tussenstops::LOCATIE_FIELD => ['lat' => 50.9, 'lng' => 5.9, 'zoom' => 15, 'geojson' => ['type' => 'FeatureCollection', 'features' => [
                    ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => [5.9, 50.9]]],
                ]]],
                Tussenstops::OMSCHRIJVING_FIELD => 'Dertig wandelaars, water en fruit.',
            ],
        ],
        Tussenstops::BEPAALD_VARIABLE => [
            ['naam' => 'Rustpunt halverwege', 'omschrijving' => 'Dertig wandelaars, water en fruit.', 'lng' => 5.9, 'lat' => 50.9, 'gemeenten' => [['brk_identification' => 'GM0001', 'name' => 'Startgemeente']]],
        ],
    ];
}

test('the second aanvraag of a route takes the intermediate stops along', function () {
    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation, routeTussenstopsWaarden());

    Livewire::withQueryParams(metConversieMarker($bron))
        ->test(EventFormDraftsPage::class);

    $state = FormState::fromSnapshot(Draft::ownedBy($this->user, $this->organisation)->sole()->state);

    // The stops belong to the event, so the second aanvraag has them as
    // answers; their municipalities are determined again at its submission.
    expect(array_column(Tussenstops::rows($state), 'naam'))->toBe(['Rustpunt halverwege'])
        ->and(array_column(Tussenstops::rows($state), 'omschrijving'))->toBe(['Dertig wandelaars, water en fruit.'])
        ->and($state->get(Tussenstops::BEPAALD_VARIABLE))->toBeNull()
        ->and($state->get(RouteGrensgemeenteAanvraag::GEMEENTE_FIELD))->toBe('GM0002');
});

test('a repeat of a route aanvraag takes the intermediate stops along too', function () {
    $bron = routeZaakMetGrensgemeenteVoor($this->user, $this->organisation, routeTussenstopsWaarden());

    Livewire::withQueryParams(['prefill_from_zaak' => $bron->id])
        ->test(EventFormDraftsPage::class);

    $state = FormState::fromSnapshot(Draft::ownedBy($this->user, $this->organisation)->sole()->state);

    expect(array_column(Tussenstops::rows($state), 'naam'))->toBe(['Rustpunt halverwege'])
        ->and($state->get(Tussenstops::BEPAALD_VARIABLE))->toBeNull();
});
