<?php

declare(strict_types=1);

/**
 * Server-side re-checks of the route follow-up link on submit (issue #9). The
 * presets travel through the form state, which comes from the client, so every
 * condition `RouteGrensgemeenteAanvraag::isOfferedFor()` puts on the offer is
 * re-checked here, one to one:
 *   - a source aanvraag was preset and belongs to the same organisation,
 *   - this aanvraag is not itself a vooraankondiging,
 *   - neither is the source,
 *   - the source does not itself continue a route aanvraag,
 *   - the source has a boundary municipality it does not cover,
 *   - this aanvraag was filed with exactly that municipality,
 *   - the source does not already have a follow-up.
 * A failing guard skips the link without failing the submit.
 */

use App\Enums\ZaakRelatieType;
use App\Enums\ZaaktypeRole;
use App\EventForm\State\FormState;
use App\EventForm\Submit\Steps\KoppelRouteGrensgemeenteAanvraag;
use App\EventForm\Support\RouteGrensgemeenteAanvraag;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\Zaak;
use App\Models\ZaakRelatie;
use App\Models\Zaaktype;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, mixed> */
function routeSnapshotTweeGemeenten(): array
{
    return ['values' => ['inGemeentenResponse' => ['line' => [
        'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'end' => ['brk_identification' => 'GM0002', 'name' => 'Eindgemeente'],
        'start_end_equal' => false,
    ]]]];
}

function zaakVoorGemeente(Municipality $municipality, Organisation $organisation, ?array $snapshot): Zaak
{
    return Zaak::factory()->create([
        'zaaktype_id' => Zaaktype::factory()->create([
            'municipality_id' => $municipality->id,
            'role' => ZaaktypeRole::Vergunning,
            'is_active' => true,
        ])->id,
        'organisation_id' => $organisation->id,
        'form_state_snapshot' => $snapshot,
    ]);
}

/**
 * A route aanvraag at the start municipality plus the aanvraag that was filed
 * with the end municipality.
 *
 * @return array{organisation: Organisation, bron: Zaak, vervolg: Zaak, start: Municipality, eind: Municipality}
 */
function routeGrensgemeenteScenario(?Organisation $bronOrganisation = null): array
{
    $organisation = Organisation::factory()->create();

    $start = Municipality::factory()->create(['brk_identification' => 'GM0001']);
    $eind = Municipality::factory()->create(['brk_identification' => 'GM0002']);
    $snapshot = routeSnapshotTweeGemeenten();

    $bron = zaakVoorGemeente($start, $bronOrganisation ?? $organisation, $snapshot);
    $vervolg = zaakVoorGemeente($eind, $organisation, $snapshot);

    return compact('organisation', 'bron', 'vervolg', 'start', 'eind');
}

function routeGrensgemeenteState(?string $bronId, string $waarvoor = 'evenement'): FormState
{
    return new FormState(values: [
        'waarvoorWiltUEventloketGebruiken' => $waarvoor,
        RouteGrensgemeenteAanvraag::BRON_ZAAK_FIELD => $bronId,
    ]);
}

test('schrijft de relatie op de aanvraag bij de eindgemeente', function () {
    $sc = routeGrensgemeenteScenario();

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['bron']->id),
        $sc['vervolg'],
        $sc['organisation'],
    );

    $relatie = ZaakRelatie::sole();
    expect($relatie->zaak_id)->toBe($sc['vervolg']->id)
        ->and($relatie->gerelateerde_zaak_id)->toBe($sc['bron']->id)
        ->and($relatie->type)->toBe(ZaakRelatieType::VervolgtRouteAanvraag);
});

test('schrijft de relatie ook in het spiegelgeval, met de startgemeente als vervolg', function () {
    // The organiser filed with the end municipality first, so the second
    // aanvraag is the one for the start municipality.
    $sc = routeGrensgemeenteScenario();

    $bronBijEind = zaakVoorGemeente($sc['eind'], $sc['organisation'], routeSnapshotTweeGemeenten());
    $vervolgBijStart = zaakVoorGemeente($sc['start'], $sc['organisation'], routeSnapshotTweeGemeenten());

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($bronBijEind->id),
        $vervolgBijStart,
        $sc['organisation'],
    );

    $relatie = ZaakRelatie::sole();
    expect($relatie->zaak_id)->toBe($vervolgBijStart->id)
        ->and($relatie->gerelateerde_zaak_id)->toBe($bronBijEind->id);
});

test('is idempotent bij een tweede aanroep', function () {
    $sc = routeGrensgemeenteScenario();
    $state = routeGrensgemeenteState($sc['bron']->id);

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute($state, $sc['vervolg'], $sc['organisation']);
    app(KoppelRouteGrensgemeenteAanvraag::class)->execute($state, $sc['vervolg'], $sc['organisation']);

    expect(ZaakRelatie::count())->toBe(1);
});

test('koppelt niet zonder preset van een bronzaak', function () {
    $sc = routeGrensgemeenteScenario();

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState(null),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(0);
});

test('koppelt niet op het vooraankondigingpad', function () {
    $sc = routeGrensgemeenteScenario();

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['bron']->id, waarvoor: 'vooraankondiging'),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(0);
});

test('koppelt niet aan een bron die een vooraankondiging is', function () {
    // The kind of the source is never offered on the client side, but the
    // preset key can be set there, so it is re-checked here.
    $sc = routeGrensgemeenteScenario();
    $sc['bron']->zaaktype->update(['role' => ZaaktypeRole::Vooraankondiging]);

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['bron']->id),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(0);
});

test('koppelt niet aan een bron die zelf al een vervolgaanvraag is', function () {
    // Otherwise a third aanvraag appears for a municipality that already has one.
    $sc = routeGrensgemeenteScenario();

    $eerste = zaakVoorGemeente($sc['start'], $sc['organisation'], routeSnapshotTweeGemeenten());
    ZaakRelatie::create([
        'zaak_id' => $sc['bron']->id,
        'gerelateerde_zaak_id' => $eerste->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['bron']->id),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(1)
        ->and(ZaakRelatie::sole()->zaak_id)->toBe($sc['bron']->id);
});

test('koppelt niet aan een zaak van een andere organisatie', function () {
    $sc = routeGrensgemeenteScenario(bronOrganisation: Organisation::factory()->create());

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['bron']->id),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(0);
});

test('koppelt niet aan zichzelf', function () {
    $sc = routeGrensgemeenteScenario();

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['vervolg']->id),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(0);
});

test('koppelt niet aan een bron zonder route met twee verschillende grensgemeenten', function () {
    $sc = routeGrensgemeenteScenario();
    $sc['bron']->update(['form_state_snapshot' => ['values' => ['inGemeentenResponse' => ['line' => [
        'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'end' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'start_end_equal' => true,
    ]]]]]);

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['bron']->id),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(0);
});

test('koppelt niet wanneer de aanvraag bij een andere gemeente is ingediend dan de grensgemeente', function () {
    // The organiser changed the municipality after the preset was applied:
    // this is then simply a separate aanvraag, not the second one for the route.
    $sc = routeGrensgemeenteScenario();

    $andere = Municipality::factory()->create(['brk_identification' => 'GM0003']);
    $elders = zaakVoorGemeente($andere, $sc['organisation'], null);

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['bron']->id),
        $elders,
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(0);
});

test('koppelt niet aan een bron die al een vervolgaanvraag heeft', function () {
    $sc = routeGrensgemeenteScenario();

    $eerdere = zaakVoorGemeente($sc['eind'], $sc['organisation'], null);
    ZaakRelatie::create([
        'zaak_id' => $eerdere->id,
        'gerelateerde_zaak_id' => $sc['bron']->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['bron']->id),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(1)
        ->and(ZaakRelatie::sole()->zaak_id)->toBe($eerdere->id);
});

test('koppelt wel opnieuw wanneer de eerdere vervolgaanvraag soft-deleted is', function () {
    $sc = routeGrensgemeenteScenario();

    $eerdere = zaakVoorGemeente($sc['eind'], $sc['organisation'], null);
    ZaakRelatie::create([
        'zaak_id' => $eerdere->id,
        'gerelateerde_zaak_id' => $sc['bron']->id,
        'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
    ]);
    $eerdere->delete();

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState($sc['bron']->id),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::where('zaak_id', $sc['vervolg']->id)->count())->toBe(1);
});

test('koppelt niet aan een bron die niet bestaat', function () {
    $sc = routeGrensgemeenteScenario();

    app(KoppelRouteGrensgemeenteAanvraag::class)->execute(
        routeGrensgemeenteState('00000000-0000-0000-0000-000000000000'),
        $sc['vervolg'],
        $sc['organisation'],
    );

    expect(ZaakRelatie::count())->toBe(0);
});
