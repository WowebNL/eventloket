<?php

declare(strict_types=1);

/**
 * The action that starts the second aanvraag for the other boundary
 * municipality of a route (issue #9). It replaces the sentence that used to
 * send the organiser to the generic "Nieuwe aanvraag" button by hand, so it
 * must appear exactly when that sentence applied: a route between two
 * municipalities, filed with one of them, not yet continued.
 */

use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Enums\ZaakRelatieType;
use App\Enums\ZaaktypeRole;
use App\Filament\Organiser\Resources\Zaken\Pages\ViewZaak;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\ZaakRelatie;
use App\Models\Zaaktype;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Config;
use Tests\Fakes\ZgwHttpFake;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');
    Filament::setCurrentPanel(Filament::getPanel('organiser'));

    $this->organiser = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->organisation->users()->attach($this->organiser, ['role' => OrganisationRole::Admin]);

    $this->start = Municipality::factory()->create(['brk_identification' => 'GM0001', 'name' => 'Startgemeente']);
    $this->eind = Municipality::factory()->create(['brk_identification' => 'GM0002', 'name' => 'Eindgemeente']);

    ZgwHttpFake::fakeSingleZaak();
    ZgwHttpFake::wildcardFake();

    $this->actingAs($this->organiser);
    Filament::setTenant($this->organisation);
});

function routeAanvraagBij(Municipality $municipality, array $line, array $extra = []): Zaak
{
    return Zaak::factory()->create(array_merge([
        'zaaktype_id' => Zaaktype::factory()->create([
            'municipality_id' => $municipality->id,
            'role' => ZaaktypeRole::Vergunning,
            'triggers_route_check' => true,
            'is_active' => true,
        ])->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/'.fake()->unique()->numberBetween(1000, 9999),
        'form_state_snapshot' => ['values' => [
            'watIsDeNaamVanHetEvenementVergunning' => 'Wandeltocht',
            'inGemeentenResponse' => ['line' => $line],
        ], 'system' => []],
    ], $extra));
}

function ongelijkeRouteLine(): array
{
    return [
        'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'end' => ['brk_identification' => 'GM0002', 'name' => 'Eindgemeente'],
        'start_end_equal' => false,
    ];
}

/** A route aanvraag owned by the organiser of this test case. */
function eigenRouteAanvraagBij(Organisation $organisation, User $organiser, Municipality $municipality, array $line, array $extra = []): Zaak
{
    return routeAanvraagBij($municipality, $line, array_merge([
        'organisation_id' => $organisation->id,
        'organiser_user_id' => $organiser->id,
    ], $extra));
}

it('offers the second aanvraag on an aanvraag filed with the start municipality', function () {
    $zaak = eigenRouteAanvraagBij($this->organisation, $this->organiser, $this->start, ongelijkeRouteLine());

    livewire(ViewZaak::class, ['record' => $zaak->id])
        ->assertOk()
        ->assertActionVisible('start_route_grensgemeente_aanvraag');
});

it('offers it just as well on an aanvraag filed with the end municipality', function () {
    $zaak = eigenRouteAanvraagBij($this->organisation, $this->organiser, $this->eind, ongelijkeRouteLine());

    livewire(ViewZaak::class, ['record' => $zaak->id])
        ->assertOk()
        ->assertActionVisible('start_route_grensgemeente_aanvraag');
});

it('does not offer it on a route that starts and ends in the same municipality', function () {
    $zaak = eigenRouteAanvraagBij($this->organisation, $this->organiser, $this->start, [
        'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'end' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'start_end_equal' => true,
    ]);

    livewire(ViewZaak::class, ['record' => $zaak->id])
        ->assertOk()
        ->assertActionHidden('start_route_grensgemeente_aanvraag');
});

it('does not offer it on an aanvraag filed with a municipality the route only passes through', function () {
    $doorkomst = Municipality::factory()->create(['brk_identification' => 'GM0003', 'name' => 'Doorkomstgemeente']);
    $zaak = eigenRouteAanvraagBij($this->organisation, $this->organiser, $doorkomst, ongelijkeRouteLine());

    livewire(ViewZaak::class, ['record' => $zaak->id])
        ->assertOk()
        ->assertActionHidden('start_route_grensgemeente_aanvraag');
});

it('withdraws the offer once the second aanvraag exists', function () {
    $zaak = eigenRouteAanvraagBij($this->organisation, $this->organiser, $this->start, ongelijkeRouteLine());
    $vervolg = eigenRouteAanvraagBij($this->organisation, $this->organiser, $this->eind, ongelijkeRouteLine());

    ZaakRelatie::create([
        'zaak_id' => $vervolg->id,
        'gerelateerde_zaak_id' => $zaak->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);

    livewire(ViewZaak::class, ['record' => $zaak->id])
        ->assertOk()
        ->assertActionHidden('start_route_grensgemeente_aanvraag');
});

it('does not offer a third aanvraag on the follow-up itself', function () {
    $zaak = eigenRouteAanvraagBij($this->organisation, $this->organiser, $this->start, ongelijkeRouteLine());
    $vervolg = eigenRouteAanvraagBij($this->organisation, $this->organiser, $this->eind, ongelijkeRouteLine());

    ZaakRelatie::create([
        'zaak_id' => $vervolg->id,
        'gerelateerde_zaak_id' => $zaak->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);

    livewire(ViewZaak::class, ['record' => $vervolg->id])
        ->assertOk()
        ->assertActionHidden('start_route_grensgemeente_aanvraag');
});

it('does not offer it on a zaak without a form state snapshot', function () {
    $zaak = eigenRouteAanvraagBij($this->organisation, $this->organiser, $this->start, ongelijkeRouteLine(), ['form_state_snapshot' => null]);

    livewire(ViewZaak::class, ['record' => $zaak->id])
        ->assertOk()
        ->assertActionHidden('start_route_grensgemeente_aanvraag');
});
