<?php

declare(strict_types=1);

namespace App\EventForm\Submit\Steps;

use App\Enums\ZaakRelatieType;
use App\Enums\ZaaktypeRole;
use App\EventForm\State\FormState;
use App\EventForm\Submit\DetermineAanvraagType;
use App\EventForm\Support\RouteGrensgemeenteAanvraag;
use App\Models\Organisation;
use App\Models\Zaak;
use App\Models\ZaakRelatie;
use Illuminate\Support\Facades\Log;

/**
 * Synchronous submit step for issue #9: when this aanvraag was started from an
 * earlier one because the route runs between two municipalities, write the
 * typed relation row ("this aanvraag continues that one").
 *
 * The presets travel through the form state, which comes from the client, so
 * every condition {@see RouteGrensgemeenteAanvraag::isOfferedFor()} puts on the
 * offer is re-checked here, one to one. A failing guard skips the link with a
 * warning instead of failing the submit: the zaak already exists in the case
 * system at this point, and a missing link is repairable where a lost aanvraag
 * is not.
 */
final class KoppelRouteGrensgemeenteAanvraag
{
    public function __construct(private readonly DetermineAanvraagType $determineAanvraagType) {}

    public function execute(FormState $state, Zaak $zaak, Organisation $organisation): void
    {
        $bronId = $state->get(RouteGrensgemeenteAanvraag::BRON_ZAAK_FIELD);
        if (! is_string($bronId) || $bronId === '') {
            return;
        }

        // A vooraankondiging never continues another aanvraag: it precedes one.
        if ($this->determineAanvraagType->forState($state) === ZaaktypeRole::Vooraankondiging) {
            return;
        }

        if ($bronId === $zaak->id) {
            return;
        }

        $bron = Zaak::query()
            ->whereKey($bronId)
            ->where('organisation_id', $organisation->id)
            ->first();

        if (! $bron instanceof Zaak) {
            Log::warning('KoppelRouteGrensgemeenteAanvraag: bron-zaak niet gevonden of niet van deze organisatie', [
                'zaak_id' => $zaak->id,
                'bron_zaak_id' => $bronId,
                'organisation_id' => $organisation->id,
            ]);

            return;
        }

        // The offer is never made on a vooraankondiging: that is converted into
        // a definitive aanvraag first, and the definitive one carries the
        // offer. Checked here as well because the preset comes from the client.
        if ($bron->isVooraankondiging()) {
            Log::warning('KoppelRouteGrensgemeenteAanvraag: bron-zaak is een vooraankondiging', [
                'zaak_id' => $zaak->id,
                'bron_zaak_id' => $bron->id,
                'bron_zaaktype' => $bron->zaaktype?->name,
            ]);

            return;
        }

        // A route needs two aanvragen, not a chain of them. The counterpart of
        // an aanvraag that itself continues another one is the municipality
        // that already has the first aanvraag.
        if ($bron->vervolgtRouteAanvraag()->exists()) {
            Log::warning('KoppelRouteGrensgemeenteAanvraag: bron-zaak is zelf al een vervolgaanvraag', [
                'zaak_id' => $zaak->id,
                'bron_zaak_id' => $bron->id,
            ]);

            return;
        }

        $grensGemeente = RouteGrensgemeenteAanvraag::counterpartMunicipalityFor($bron);
        if ($grensGemeente === null) {
            Log::warning('KoppelRouteGrensgemeenteAanvraag: bron-zaak heeft geen grensgemeente die zij zelf niet dekt', [
                'zaak_id' => $zaak->id,
                'bron_zaak_id' => $bron->id,
            ]);

            return;
        }

        // The whole point of the second aanvraag is that it lands with the
        // municipality at the other end of the route. Landing anywhere else
        // means the organiser changed the municipality after the preset was
        // applied, and then this is simply a separate aanvraag.
        if ($zaak->municipality?->brk_identification !== $grensGemeente['brk_identification']) {
            Log::warning('KoppelRouteGrensgemeenteAanvraag: aanvraag is niet ingediend bij de grensgemeente van de route', [
                'zaak_id' => $zaak->id,
                'bron_zaak_id' => $bron->id,
                'zaak_gemeente' => $zaak->municipality?->brk_identification,
                'grens_gemeente' => $grensGemeente['brk_identification'],
            ]);

            return;
        }

        // An aanvraag is continued at most once. The action is hidden once a
        // follow-up exists; this catches a stale concept and a resubmit of one.
        // It is not a concurrency guard: there is no lock between this read and
        // the write below, and the unique index covers the pair and not the
        // source on its own.
        if ($bron->routeVervolgdDoor()->exists()) {
            Log::warning('KoppelRouteGrensgemeenteAanvraag: bron-zaak heeft al een vervolgaanvraag', [
                'zaak_id' => $zaak->id,
                'bron_zaak_id' => $bron->id,
            ]);

            return;
        }

        ZaakRelatie::query()->firstOrCreate([
            'zaak_id' => $zaak->id,
            'gerelateerde_zaak_id' => $bron->id,
            'type' => ZaakRelatieType::VervolgtRouteAanvraag->value,
        ]);
    }
}
