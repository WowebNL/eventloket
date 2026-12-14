<?php

declare(strict_types=1);

/**
 * The single seam that decides whether a route event needs a second aanvraag
 * for the boundary municipality this one does not cover (issue #9), and
 * whether that second aanvraag is still on offer for a given zaak.
 *
 * The two boundary municipalities are symmetric: every case below has its
 * mirror, because which of the two the organiser files with first is their
 * choice and not the application's.
 */

use App\Enums\ZaakRelatieType;
use App\Enums\ZaaktypeRole;
use App\EventForm\State\FormState;
use App\EventForm\Support\RouteGrensgemeenteAanvraag;
use App\Models\Municipality;
use App\Models\Zaak;
use App\Models\ZaakRelatie;
use App\Models\Zaaktype;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * The shape the location gate writes for a single route: which municipality it
 * starts in, which it ends in, and whether those are the same one.
 *
 * @return array<string, mixed>
 */
function routeLineState(?string $startBrk, ?string $eindBrk, ?bool $gelijk): array
{
    $line = ['start_end_equal' => $gelijk];

    if ($startBrk !== null) {
        $line['start'] = ['brk_identification' => $startBrk, 'name' => 'Startgemeente'];
    }
    if ($eindBrk !== null) {
        $line['end'] = ['brk_identification' => $eindBrk, 'name' => 'Eindgemeente'];
    }

    return ['values' => ['inGemeentenResponse' => ['line' => $line]]];
}

/** A zaak whose zaaktype belongs to the given municipality. */
function zaakBijGemeente(Municipality $municipality, ?array $snapshot): Zaak
{
    return Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create([
            'municipality_id' => $municipality->id,
            'role' => ZaaktypeRole::Vergunning,
            'is_active' => true,
        ])->id,
        'form_state_snapshot' => $snapshot,
    ]);
}

function gemeente(string $brk): Municipality
{
    return Municipality::factory()->create(['brk_identification' => $brk]);
}

test('geeft de eindgemeente terug aan een aanvraag bij de startgemeente', function () {
    $state = FormState::fromSnapshot(routeLineState('GM0001', 'GM0002', false));

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipality($state, 'GM0001'))
        ->toBe(['brk_identification' => 'GM0002', 'name' => 'Eindgemeente', 'kant' => 'eind']);
});

test('geeft de startgemeente terug aan een aanvraag bij de eindgemeente', function () {
    $state = FormState::fromSnapshot(routeLineState('GM0001', 'GM0002', false));

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipality($state, 'GM0002'))
        ->toBe(['brk_identification' => 'GM0001', 'name' => 'Startgemeente', 'kant' => 'start']);
});

test('geeft niets terug aan een aanvraag bij een gemeente die de route alleen doorkruist', function () {
    // Such an aanvraag has no single counterpart: both the start and the end
    // are still without one, and a guess aims a permit at the wrong one.
    $state = FormState::fromSnapshot(routeLineState('GM0001', 'GM0002', false));

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipality($state, 'GM0003'))->toBeNull();
});

test('geeft niets terug zonder bekende eigen gemeente', function () {
    $state = FormState::fromSnapshot(routeLineState('GM0001', 'GM0002', false));

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipality($state, null))->toBeNull()
        ->and(RouteGrensgemeenteAanvraag::counterpartMunicipality($state, ''))->toBeNull();
});

test('geeft niets terug bij een route die in dezelfde gemeente start en eindigt', function () {
    $state = FormState::fromSnapshot(routeLineState('GM0001', 'GM0001', true));

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipality($state, 'GM0001'))->toBeNull();
});

test('geeft niets terug zolang de gemeentebepaling geen uitsluitsel heeft', function () {
    // `start_end_equal` is null when the gate could not resolve both ends. That
    // is not the same as "they differ", so nothing is offered.
    $state = FormState::fromSnapshot(routeLineState('GM0001', null, null));

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipality($state, 'GM0001'))->toBeNull();
});

test('geeft niets terug zonder ingevulde route', function () {
    expect(RouteGrensgemeenteAanvraag::counterpartMunicipality(new FormState, 'GM0001'))->toBeNull();
});

test('geeft niets terug wanneer start en eind dezelfde gemeentecode dragen', function () {
    // Defensive: the flag says they differ while both sides name the same
    // municipality. A second aanvraag for the municipality that already has one
    // is never right, so the codes win over the flag.
    $state = FormState::fromSnapshot(routeLineState('GM0001', 'GM0001', false));

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipality($state, 'GM0001'))->toBeNull();
});

test('biedt de tweede aanvraag aan op een zaak bij de startgemeente', function () {
    $zaak = zaakBijGemeente(gemeente('GM0001'), routeLineState('GM0001', 'GM0002', false));
    gemeente('GM0002');

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipalityFor($zaak))
        ->toBe(['brk_identification' => 'GM0002', 'name' => 'Eindgemeente', 'kant' => 'eind'])
        ->and(RouteGrensgemeenteAanvraag::isOfferedFor($zaak))->toBeTrue();
});

test('biedt de tweede aanvraag óók aan op een zaak bij de eindgemeente, en wijst dan naar de startgemeente', function () {
    // The mirror case: the organiser picked the end municipality in
    // `userSelectGemeente`, so the start municipality is still without one.
    $zaak = zaakBijGemeente(gemeente('GM0002'), routeLineState('GM0001', 'GM0002', false));
    gemeente('GM0001');

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipalityFor($zaak))
        ->toBe(['brk_identification' => 'GM0001', 'name' => 'Startgemeente', 'kant' => 'start'])
        ->and(RouteGrensgemeenteAanvraag::isOfferedFor($zaak))->toBeTrue();
});

test('biedt niets aan op een zaak bij een doorkomstgemeente', function () {
    $zaak = zaakBijGemeente(gemeente('GM0003'), routeLineState('GM0001', 'GM0002', false));

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipalityFor($zaak))->toBeNull()
        ->and(RouteGrensgemeenteAanvraag::isOfferedFor($zaak))->toBeFalse();
});

test('biedt niets aan zonder snapshot', function () {
    $zaak = zaakBijGemeente(gemeente('GM0001'), null);

    expect(RouteGrensgemeenteAanvraag::counterpartMunicipalityFor($zaak))->toBeNull()
        ->and(RouteGrensgemeenteAanvraag::isOfferedFor($zaak))->toBeFalse();
});

test('biedt niets aan op een vooraankondiging', function () {
    $zaak = zaakBijGemeente(gemeente('GM0001'), routeLineState('GM0001', 'GM0002', false));
    $zaak->zaaktype->update(['role' => ZaaktypeRole::Vooraankondiging]);

    expect(RouteGrensgemeenteAanvraag::isOfferedFor($zaak->fresh()))->toBeFalse();
});

test('biedt niets meer aan zodra er een vervolgaanvraag bestaat', function () {
    $eerste = zaakBijGemeente(gemeente('GM0001'), routeLineState('GM0001', 'GM0002', false));
    $tweede = zaakBijGemeente(gemeente('GM0002'), routeLineState('GM0001', 'GM0002', false));

    ZaakRelatie::create([
        'zaak_id' => $tweede->id,
        'gerelateerde_zaak_id' => $eerste->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);

    expect(RouteGrensgemeenteAanvraag::isOfferedFor($eerste->fresh()))->toBeFalse();
});

test('biedt geen derde aanvraag aan op een zaak die zelf al een vervolgaanvraag is', function () {
    // Without this brake the two aanvragen keep pointing at each other: the
    // counterpart of the second is the municipality of the first, which has one.
    $eerste = zaakBijGemeente(gemeente('GM0001'), routeLineState('GM0001', 'GM0002', false));
    $tweede = zaakBijGemeente(gemeente('GM0002'), routeLineState('GM0001', 'GM0002', false));

    ZaakRelatie::create([
        'zaak_id' => $tweede->id,
        'gerelateerde_zaak_id' => $eerste->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);

    // The counterpart is resolved as usual: the brake sits in isOfferedFor and
    // not in how the counterpart is determined.
    expect(RouteGrensgemeenteAanvraag::counterpartMunicipalityFor($tweede->fresh()))
        ->toBe(['brk_identification' => 'GM0001', 'name' => 'Startgemeente', 'kant' => 'start'])
        ->and(RouteGrensgemeenteAanvraag::isOfferedFor($tweede->fresh()))->toBeFalse();
});

test('biedt de tweede aanvraag weer aan wanneer de vervolgaanvraag is verwijderd', function () {
    $eerste = zaakBijGemeente(gemeente('GM0001'), routeLineState('GM0001', 'GM0002', false));
    $tweede = zaakBijGemeente(gemeente('GM0002'), routeLineState('GM0001', 'GM0002', false));

    ZaakRelatie::create([
        'zaak_id' => $tweede->id,
        'gerelateerde_zaak_id' => $eerste->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);

    $tweede->delete();

    expect(RouteGrensgemeenteAanvraag::isOfferedFor($eerste->fresh()))->toBeTrue();
});

test('de benoemde helpers lezen de vervolgrelatie in beide richtingen', function () {
    $eerste = zaakBijGemeente(gemeente('GM0001'), routeLineState('GM0001', 'GM0002', false));
    $tweede = zaakBijGemeente(gemeente('GM0002'), routeLineState('GM0001', 'GM0002', false));

    ZaakRelatie::create([
        'zaak_id' => $tweede->id,
        'gerelateerde_zaak_id' => $eerste->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);

    expect($tweede->vervolgtRouteAanvraag()->pluck('zaken.id')->all())->toBe([$eerste->id])
        ->and($eerste->routeVervolgdDoor()->pluck('zaken.id')->all())->toBe([$tweede->id])
        // The two relation types must not read each other's rows.
        ->and($tweede->vervangtVooraankondiging()->count())->toBe(0)
        ->and($eerste->opgevolgdDoor()->count())->toBe(0);
});
