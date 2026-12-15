<?php

declare(strict_types=1);

namespace App\EventForm\Support;

use App\Actions\Geospatial\CheckIntersects;
use App\EventForm\State\FormState;
use App\Models\Municipality;
use Brick\Geo\Io\GeoJsonReader;
use Throwable;

/**
 * Intermediate stops on a route event: places along the way where the event
 * pauses, such as a rest stop or a supply post. The organiser enters each one
 * as a name, one point on a map and a description; the municipality a stop
 * lies in is never asked but determined here from the point.
 *
 * The stops belong to the event, not to one route, and are informational: they
 * do not change which municipality the aanvraag is filed with. They travel in
 * the aanvraag itself (form summary, PDF, zaak view), and a doorkomst deelzaak
 * shows the stops that lie in its own municipality.
 *
 * At submission the stops are written to a server-owned variable together with
 * their municipalities ({@see self::storeDetermined()}), so everything built
 * from the submitted snapshot (the PDF, the zaak view, the doorkomst deelzaken)
 * reads the same outcome instead of determining it again.
 *
 * @phpstan-type Gemeente array{brk_identification: string, name: string}
 * @phpstan-type Stop array{naam: string, omschrijving: string, lng: float|null, lat: float|null, gemeenten: list<Gemeente>}
 */
final class Tussenstops
{
    public const FIELD = 'tussenstops';

    public const NAAM_FIELD = 'naamVanDeTussenstop';

    public const LOCATIE_FIELD = 'locatieVanDeTussenstop';

    public const OMSCHRIJVING_FIELD = 'omschrijvingVanDeTussenstop';

    /**
     * Server-owned: the stops as submitted, each with the municipalities its
     * point lies in. Written at submission only; never taken from the client
     * and never carried into a copied aanvraag.
     */
    public const BEPAALD_VARIABLE = 'tussenstopsBepaald';

    /**
     * The maximum length of the `toelichting` of a zaak in the ZGW Zaken API.
     */
    public const TOELICHTING_MAX = 1000;

    /**
     * The most stops one aanvraag can hold. Enforced in the form and again
     * here, so a state that bypassed the form never costs more lookups.
     */
    public const MAX = 20;

    /**
     * The stops entered in the form, in the order of the form. A stop whose
     * kind of location (route) is no longer ticked is leftover state and
     * yields nothing, the same way the other route fields are left out.
     *
     * @return list<array{naam: string, omschrijving: string, lng: float|null, lat: float|null}>
     */
    public static function rows(FormState $state): array
    {
        if (! LocationKinds::isSelected($state, LocationKinds::ROUTE)) {
            return [];
        }

        $rows = $state->get(self::FIELD);
        if (! is_array($rows)) {
            return [];
        }

        $stops = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            // The form refuses more; a state that got past it is cut off.
            if (count($stops) === self::MAX) {
                break;
            }

            $point = self::point($row[self::LOCATIE_FIELD] ?? null);

            $stops[] = [
                'naam' => self::text($row[self::NAAM_FIELD] ?? null),
                'omschrijving' => self::text($row[self::OMSCHRIJVING_FIELD] ?? null),
                'lng' => $point[0] ?? null,
                'lat' => $point[1] ?? null,
            ];
        }

        return $stops;
    }

    /**
     * The stops with the municipalities their point lies in, determined now
     * with the same intersect lookup that resolves the municipalities of a
     * route. Every municipality the lookup returns is listed, so a point that
     * intersects two shapes gets both (whether a point exactly on a shared
     * edge does is up to the database engine); a point outside every
     * municipality that uses the application lists none.
     *
     * @return list<Stop>
     */
    public static function determine(FormState $state, ?CheckIntersects $checkIntersects = null): array
    {
        $stops = [];

        foreach (self::rows($state) as $stop) {
            $gemeenten = [];

            if ($stop['lng'] !== null && $stop['lat'] !== null) {
                $checkIntersects ??= new CheckIntersects;
                $gemeenten = self::municipalitiesAt($stop['lng'], $stop['lat'], $checkIntersects);
            }

            $stops[] = $stop + ['gemeenten' => $gemeenten];
        }

        return $stops;
    }

    /**
     * Determine the stops and write them to the server-owned variable. Runs at
     * submission, so the outcome is part of the snapshot of the zaak. Any value
     * the variable had is replaced, also when there are no stops.
     */
    public static function storeDetermined(FormState $state): void
    {
        $state->setVariable(self::BEPAALD_VARIABLE, self::determine($state));
    }

    /**
     * The stops of a submitted aanvraag: the stored outcome when the snapshot
     * has one, otherwise determined from the form state. The form summary has
     * no stored outcome yet and takes the second path.
     *
     * @return list<Stop>
     */
    public static function submitted(FormState $state): array
    {
        $stored = $state->get(self::BEPAALD_VARIABLE);
        if (! is_array($stored)) {
            return self::determine($state);
        }

        $stops = [];
        foreach ($stored as $stop) {
            if (! is_array($stop)) {
                continue;
            }

            $stops[] = [
                'naam' => self::text($stop['naam'] ?? null),
                'omschrijving' => self::text($stop['omschrijving'] ?? null),
                'lng' => is_numeric($stop['lng'] ?? null) ? (float) $stop['lng'] : null,
                'lat' => is_numeric($stop['lat'] ?? null) ? (float) $stop['lat'] : null,
                'gemeenten' => self::gemeentenFrom($stop['gemeenten'] ?? null),
            ];
        }

        return $stops;
    }

    /**
     * The stops that lie in the given municipality.
     *
     * @param  list<Stop>  $stops
     * @return list<Stop>
     */
    public static function inMunicipality(array $stops, ?string $brkIdentification): array
    {
        if ($brkIdentification === null || $brkIdentification === '') {
            return [];
        }

        return array_values(array_filter(
            $stops,
            static fn (array $stop): bool => in_array(
                $brkIdentification,
                array_column($stop['gemeenten'], 'brk_identification'),
                true,
            ),
        ));
    }

    /**
     * The ZGW `toelichting` of a doorkomst deelzaak: the stops in its
     * municipality, as plain text. Null when there are none, so a deelzaak
     * without stops is created exactly as before. ZGW caps the field at
     * {@see self::TOELICHTING_MAX} characters; a longer text is cut off with a
     * pointer to the aanvraag, which carries the full descriptions.
     *
     * @param  list<Stop>  $stops
     */
    public static function toelichting(array $stops): ?string
    {
        if ($stops === []) {
            return null;
        }

        $lines = ['Tussenstops van de route in deze gemeente:'];
        foreach ($stops as $stop) {
            $naam = self::singleLine($stop['naam']);
            $omschrijving = self::singleLine($stop['omschrijving']);
            $lines[] = '- '.$naam.($omschrijving !== '' ? ': '.$omschrijving : '');
        }

        $text = implode("\n", $lines);
        if (mb_strlen($text) <= self::TOELICHTING_MAX) {
            return $text;
        }

        $suffix = ' ... (ingekort, zie de aanvraag voor de volledige omschrijving)';

        return rtrim(mb_substr($text, 0, self::TOELICHTING_MAX - mb_strlen($suffix))).$suffix;
    }

    /**
     * Text on one line: line breaks and runs of whitespace become one space,
     * so a value cannot break the list in the plain-text toelichting.
     */
    private static function singleLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * The names of the municipalities of one stop, for display.
     *
     * @param  Stop  $stop
     */
    public static function gemeenteNamen(array $stop): string
    {
        $namen = array_column($stop['gemeenten'], 'name');

        return $namen === []
            ? 'Niet bepaald (buiten de gemeenten die Eventloket gebruiken)'
            : implode(', ', $namen);
    }

    /**
     * The one point on a stop's map, as [lng, lat]. The map state holds a
     * GeoJSON FeatureCollection; the first Point feature counts. Anything else
     * (no point yet, an erased point, a malformed state) yields null.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function point(mixed $mapState): ?array
    {
        if (is_string($mapState)) {
            $decoded = json_decode($mapState, true);
            $mapState = is_array($decoded) ? $decoded : null;
        }

        $features = is_array($mapState) ? ($mapState['geojson']['features'] ?? null) : null;
        if (! is_array($features)) {
            return null;
        }

        foreach ($features as $feature) {
            $geometry = is_array($feature) ? ($feature['geometry'] ?? null) : null;
            if (! is_array($geometry) || ($geometry['type'] ?? null) !== 'Point') {
                continue;
            }

            $coordinates = MapPosition::from($geometry['coordinates'] ?? null);
            if ($coordinates !== null) {
                return $coordinates;
            }
        }

        return null;
    }

    /**
     * @return list<Gemeente>
     */
    private static function municipalitiesAt(float $lng, float $lat, CheckIntersects $checkIntersects): array
    {
        try {
            $point = (new GeoJsonReader)->read((string) json_encode(['type' => 'Point', 'coordinates' => [$lng, $lat]]));
        } catch (Throwable) {
            return [];
        }

        return $checkIntersects->checkIntersectsWithModels($point)
            ->map(fn (Municipality $municipality): array => [
                'brk_identification' => (string) $municipality->brk_identification,
                'name' => (string) $municipality->name,
            ])
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * @return list<Gemeente>
     */
    private static function gemeentenFrom(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $gemeenten = [];
        foreach ($value as $gemeente) {
            if (is_array($gemeente) && is_string($gemeente['brk_identification'] ?? null) && $gemeente['brk_identification'] !== '') {
                $gemeenten[] = [
                    'brk_identification' => $gemeente['brk_identification'],
                    'name' => self::text($gemeente['name'] ?? null),
                ];
            }
        }

        return $gemeenten;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
