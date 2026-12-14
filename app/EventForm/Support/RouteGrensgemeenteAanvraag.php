<?php

declare(strict_types=1);

namespace App\EventForm\Support;

use App\EventForm\State\FormState;
use App\EventForm\Submit\Steps\KoppelRouteGrensgemeenteAanvraag;
use App\Models\Zaak;

/**
 * A route that starts in one municipality and ends in another needs a permit
 * from both. The organiser fills in one form, for one of the two, and this
 * class is the single seam for the second aanvraag that covers the other one.
 *
 * The two municipalities are symmetric: whichever of them the organiser filed
 * with, the offer points at the other. Nothing here treats the end of the route
 * as special, which is why the wording throughout is "counterpart".
 *
 * It deliberately reads both municipalities from `inGemeentenResponse.line`,
 * which the location gate resolved from the route on the map: the same source
 * the form showed the organiser and the same source the doorkomst job derives
 * its boundaries from. Deriving them a second time here would make it possible
 * for the offer and the form to disagree about where the route runs.
 *
 * `inGemeentenResponse.line` exists only for a single route. With more than one
 * route drawn there is no single pair of ends and no second aanvraag is
 * offered, which is the same condition under which the form hides its route
 * status.
 */
final class RouteGrensgemeenteAanvraag
{
    /**
     * Preset on the prefilled second aanvraag: the source zaak it continues,
     * its public zaaknummer, the municipality it is meant for and which end of
     * the route that municipality sits at. They are presets, not questions:
     * nothing in the schema renders them as an input, and every one of them is
     * re-checked server-side on submit.
     */
    public const BRON_ZAAK_FIELD = 'routeGrensgemeenteBronZaak';

    public const BRON_ZAAKNUMMER_FIELD = 'routeGrensgemeenteBronZaaknummer';

    public const GEMEENTE_FIELD = 'routeGrensgemeenteBrk';

    public const GEMEENTE_NAAM_FIELD = 'routeGrensgemeenteNaam';

    /** Which end of the route the counterpart municipality sits at. */
    public const KANT_FIELD = 'routeGrensgemeenteKant';

    public const KANT_START = 'start';

    public const KANT_EIND = 'eind';

    /**
     * All preset keys together. A prefill drops them before any conversion
     * runs, so a repeat of an already-continued aanvraag never carries a stale
     * link into a fresh concept.
     *
     * @var list<string>
     */
    public const PRESET_KEYS = [
        self::BRON_ZAAK_FIELD,
        self::BRON_ZAAKNUMMER_FIELD,
        self::GEMEENTE_FIELD,
        self::GEMEENTE_NAAM_FIELD,
        self::KANT_FIELD,
    ];

    /**
     * The boundary municipality of the route that an aanvraag filed with
     * `$ownBrk` does *not* cover: the end when it was filed with the start, the
     * start when it was filed with the end.
     *
     * Null whenever the location gate has not resolved a single route, when
     * both ends fall in the same municipality, when either side is missing from
     * the response, or when `$ownBrk` is neither of the two. That last case is
     * not an oversight: an aanvraag filed with a municipality the route merely
     * passes through has no single counterpart, and guessing one would aim a
     * permit application at the wrong municipality.
     *
     * @return array{brk_identification: string, name: string, kant: string}|null
     */
    public static function counterpartMunicipality(FormState $state, ?string $ownBrk): ?array
    {
        if (! is_string($ownBrk) || $ownBrk === '') {
            return null;
        }

        $line = $state->get('inGemeentenResponse.line');
        if (! is_array($line)) {
            return null;
        }

        // Explicitly false, not merely falsy: null means the gate could not
        // resolve both ends, and that is not the same as "they differ".
        if (($line['start_end_equal'] ?? null) !== false) {
            return null;
        }

        $start = self::readMunicipality($line['start'] ?? null);
        $end = self::readMunicipality($line['end'] ?? null);
        if ($start === null || $end === null) {
            return null;
        }

        // Defensive: the flag says they differ while both sides name the same
        // municipality. A second aanvraag for the municipality that already has
        // one is never right, so the codes win over the flag.
        if ($start['brk_identification'] === $end['brk_identification']) {
            return null;
        }

        if ($ownBrk === $start['brk_identification']) {
            return $end + ['kant' => self::KANT_EIND];
        }

        if ($ownBrk === $end['brk_identification']) {
            return $start + ['kant' => self::KANT_START];
        }

        return null;
    }

    /**
     * The same answer for a submitted zaak, resolved against the municipality
     * that zaak was actually filed with.
     *
     * @return array{brk_identification: string, name: string, kant: string}|null
     */
    public static function counterpartMunicipalityFor(Zaak $zaak): ?array
    {
        $snapshot = $zaak->form_state_snapshot;
        if (! is_array($snapshot) || $snapshot === []) {
            return null;
        }

        return self::counterpartMunicipality(
            FormState::fromSnapshot($snapshot),
            $zaak->municipality?->brk_identification,
        );
    }

    /**
     * Whether the organiser can still start the second aanvraag from this one.
     *
     * Four conditions, and every one of them has a one-to-one counterpart in
     * the server-side re-check on submit
     * ({@see KoppelRouteGrensgemeenteAanvraag}):
     *
     *  - a vooraankondiging is excluded, because it is converted into a
     *    definitive aanvraag first and that aanvraag carries the offer;
     *  - the route must have a boundary municipality this aanvraag does not
     *    cover;
     *  - an aanvraag that itself continues another one is excluded. Without
     *    this the two would keep pointing at each other: the counterpart of the
     *    second aanvraag is the municipality of the first, which already has
     *    one, so the organiser would be offered a third;
     *  - a source is continued at most once, so an existing follow-up withdraws
     *    the offer. A soft-deleted one brings it back.
     */
    public static function isOfferedFor(Zaak $zaak): bool
    {
        if ($zaak->isVooraankondiging()) {
            return false;
        }

        if (self::counterpartMunicipalityFor($zaak) === null) {
            return false;
        }

        if ($zaak->vervolgtRouteAanvraag()->exists()) {
            return false;
        }

        return $zaak->routeVervolgdDoor()->doesntExist();
    }

    /**
     * @return array{brk_identification: string, name: string}|null
     */
    private static function readMunicipality(mixed $side): ?array
    {
        if (! is_array($side)) {
            return null;
        }

        $brk = $side['brk_identification'] ?? null;
        $name = $side['name'] ?? null;

        if (! is_string($brk) || $brk === '' || ! is_string($name) || $name === '') {
            return null;
        }

        return ['brk_identification' => $brk, 'name' => $name];
    }
}
