<?php

declare(strict_types=1);

/**
 * The status text under the route fieldset, and the context block the second
 * aanvraag opens with (issue #9).
 *
 * The exact wording is not pinned here, on purpose: what is pinned is what the
 * text may no longer do. It used to send the organiser to the generic "Nieuwe
 * aanvraag" button to arrange the second municipality by hand, and that step is
 * what this issue replaces with an action.
 */

use App\EventForm\Schema\Steps\LocatieVanHetEvenement2Step;
use App\EventForm\State\FormState;
use App\EventForm\Support\RouteGrensgemeenteAanvraag;

function routeStatusTekst(array $line): string
{
    $state = FormState::fromSnapshot(['values' => ['inGemeentenResponse' => ['line' => $line]]]);

    return (new ReflectionMethod(LocatieVanHetEvenement2Step::class, 'renderRouteStatus'))
        ->invoke(null, $state);
}

test('noemt beide gemeenten bij een route met ongelijk start- en eindpunt', function () {
    $tekst = routeStatusTekst([
        'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'end' => ['brk_identification' => 'GM0002', 'name' => 'Eindgemeente'],
        'start_end_equal' => false,
    ]);

    expect($tekst)->toContain('Startgemeente')
        ->and($tekst)->toContain('Eindgemeente');
});

test('stuurt de organisator niet meer naar de knop Nieuwe aanvraag', function () {
    $tekst = routeStatusTekst([
        'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'end' => ['brk_identification' => 'GM0002', 'name' => 'Eindgemeente'],
        'start_end_equal' => false,
    ]);

    expect($tekst)->not->toContain('Nieuwe aanvraag');
});

test('wijst geen van beide gemeenten aan als de gemeente van de tweede aanvraag', function () {
    // At the moment this text renders, the organiser has not yet chosen which
    // municipality to file with, so it cannot know which of the two will get
    // the second aanvraag.
    $tekst = routeStatusTekst([
        'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'end' => ['brk_identification' => 'GM0002', 'name' => 'Eindgemeente'],
        'start_end_equal' => false,
    ]);

    expect($tekst)->toContain('de andere gemeente')
        ->and($tekst)->not->toContain('eindgemeente');
});

test('blijft ongewijzigd bij een route die in dezelfde gemeente start en eindigt', function () {
    $tekst = routeStatusTekst([
        'start' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'end' => ['brk_identification' => 'GM0001', 'name' => 'Startgemeente'],
        'start_end_equal' => true,
    ]);

    expect($tekst)->toContain('start en eindigt binnen de gemeente')
        ->and($tekst)->toContain('Startgemeente');
});

test('het contextblok noemt de gemeente, de kant van de route en het zaaknummer', function () {
    $state = FormState::fromSnapshot(['values' => [
        RouteGrensgemeenteAanvraag::GEMEENTE_NAAM_FIELD => 'Eindgemeente',
        RouteGrensgemeenteAanvraag::BRON_ZAAKNUMMER_FIELD => 'ZAAK-12345',
        RouteGrensgemeenteAanvraag::KANT_FIELD => RouteGrensgemeenteAanvraag::KANT_EIND,
    ]]);

    $tekst = (new ReflectionMethod(LocatieVanHetEvenement2Step::class, 'renderRouteGrensgemeenteContext'))
        ->invoke(null, $state);

    expect($tekst)->toContain('Eindgemeente')
        ->and($tekst)->toContain('waar uw route eindigt')
        ->and($tekst)->toContain('ZAAK-12345')
        ->and($tekst)->toContain('tweede aanvraag');
});

test('het contextblok spiegelt naar de startgemeente', function () {
    $state = FormState::fromSnapshot(['values' => [
        RouteGrensgemeenteAanvraag::GEMEENTE_NAAM_FIELD => 'Startgemeente',
        RouteGrensgemeenteAanvraag::BRON_ZAAKNUMMER_FIELD => 'ZAAK-12345',
        RouteGrensgemeenteAanvraag::KANT_FIELD => RouteGrensgemeenteAanvraag::KANT_START,
    ]]);

    $tekst = (new ReflectionMethod(LocatieVanHetEvenement2Step::class, 'renderRouteGrensgemeenteContext'))
        ->invoke(null, $state);

    expect($tekst)->toContain('Startgemeente')
        ->and($tekst)->toContain('waar uw route start')
        ->and($tekst)->not->toContain('waar uw route eindigt');
});

test('het contextblok blijft leesbaar zonder gemeentenaam, kant of zaaknummer', function () {
    $tekst = (new ReflectionMethod(LocatieVanHetEvenement2Step::class, 'renderRouteGrensgemeenteContext'))
        ->invoke(null, new FormState);

    expect($tekst)->toContain('tweede aanvraag')
        ->and($tekst)->toContain('de andere gemeente op uw route')
        ->and($tekst)->not->toContain('<strong></strong>');
});
