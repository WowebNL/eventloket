<?php

declare(strict_types=1);

namespace App\EventForm\Services;

use App\EventForm\State\FormState;
use App\EventForm\Support\LocationKinds;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Geo\LineSimplifier;

/**
 * Dispatcher voor de 4 OF `fetch-from-service`-calls. In plaats van HTTP-
 * calls naar onze eigen Passport-endpoints roepen we rechtstreeks de
 * service-klassen aan (die dezelfde logica bevatten) en schrijven we de
 * response terug naar de FormState-variabele. EventFormPage::updated()
 * roept dit per relevant veld aan; FormDerivedState pikt de nieuwe
 * waarden vanzelf op via `$state->get()`.
 */
class ServiceFetcher
{
    /**
     * De state-variabelen die deze fetcher schrijft. Ze horen bij de server:
     * ze worden berekend uit de ingevulde velden en mogen nooit vanuit de
     * Livewire-`$data` terug de state in komen. `EventFormPage` filtert ze
     * er in `withoutServerOwnedState()` op basis van deze lijst uit.
     *
     * @var list<string>
     */
    public const FETCHED_VARIABLES = [
        'eventloketSession',
        'gemeenteVariabelen',
        'evenementenInDeGemeente',
        'inGemeentenResponse',
    ];

    public function __construct(
        private readonly LocationServerCheckService $locationService,
        private readonly MunicipalityVariablesService $municipalityService,
        private readonly FormSessionService $sessionService,
        private readonly EventsCheckService $eventsService,
    ) {}

    /**
     * Per-state cache: voorkomt dat de fetch-rules bij elke
     * Livewire-roundtrip opnieuw dezelfde DB-queries +
     * intersect-calculations doen. Gekenmerkt op een hash van de
     * relevante input — verandert input → cache-miss → opnieuw fetchen.
     *
     * @var \WeakMap<FormState, array<string, string>>
     */
    private \WeakMap $inputHashByState;

    /**
     * @param  bool  $authoritativeAddresses  Bepaalt hoe adressen bijdragen aan
     *                                        `inGemeentenResponse`. `true` (gate en
     *                                        mount): alle complete adressen tellen
     *                                        mee, met een PDOK-fallback voor
     *                                        handmatige adressen zonder bekende
     *                                        gemeente. `false` (reactief tijdens
     *                                        typen): alleen adressen waarvan de
     *                                        gemeente al uit de auto-fill bekend is
     *                                        (`brkGemeente`) tellen mee, zodat de
     *                                        reactieve check nooit een trage
     *                                        PDOK-lookup doet en de invoer-race op
     *                                        de adres-repeater niet optreedt.
     */
    public function fetch(string $variable, FormState $state, bool $authoritativeAddresses = true): void
    {
        $this->inputHashByState ??= new \WeakMap;
        $hashes = $this->inputHashByState[$state] ?? [];

        $newHash = $this->inputHashFor($variable, $state, $authoritativeAddresses);
        if ($newHash !== null && ($hashes[$variable] ?? null) === $newHash) {
            return; // input ongewijzigd → resultaat staat al in state
        }

        match ($variable) {
            'eventloketSession' => $this->fetchEventloketSession($state),
            'gemeenteVariabelen' => $this->fetchGemeenteVariabelen($state),
            'evenementenInDeGemeente' => $this->fetchEvenementenInDeGemeente($state),
            'inGemeentenResponse' => $this->fetchInGemeentenResponse($state, $authoritativeAddresses),
            default => null,
        };

        if ($newHash !== null) {
            $hashes[$variable] = $newHash;
            $this->inputHashByState[$state] = $hashes;
        }
    }

    /**
     * Hash van de inputs die deze fetch-variant beïnvloeden. Twee
     * roundtrips met dezelfde hash hoeven niet opnieuw te fetchen.
     */
    private function inputHashFor(string $variable, FormState $state, bool $authoritativeAddresses): ?string
    {
        return match ($variable) {
            'eventloketSession' => null, // gebeurt 1× bij mount, geen cache nodig
            'gemeenteVariabelen' => sha1((string) $state->get('evenementInGemeente.brk_identification')),
            'evenementenInDeGemeente' => sha1(implode('|', [
                (string) $state->get('EvenementStart'),
                (string) $state->get('EvenementEind'),
                (string) $state->get('evenementInGemeente.brk_identification'),
            ])),
            // Hash op de effectieve input van de location-check (de
            // gefilterde geometrieën en complete adressen), niet op de ruwe
            // editgrids. Zo bust een half getypt adres (alleen een postcode,
            // of een gewijzigde locatienaam) de cache niet: dat blijft een
            // cache-hit en scheelt een overbodige PDOK-lookup en berekening.
            // Polygonen en lijnen zitten via hun gefilterde geometrieën nog
            // steeds in de hash, dus de gemeentebepaling voor kaart-items
            // triggert ongewijzigd.
            //
            // The tick boxes of `waarVindtHetEvenementPlaats` reach the hash
            // through `locationCheckInput()`: unticking a kind drops its
            // value here as well, so it busts the cache instead of returning
            // the response that still counted it.
            'inGemeentenResponse' => sha1((string) json_encode(
                $this->locationCheckInput($state, $authoritativeAddresses)
            )),
            default => null,
        };
    }

    private function fetchEventloketSession(FormState $state): void
    {
        $user = $state->get('authUser');
        $org = $state->get('authOrganisation');
        if (! $user instanceof User || ! $org instanceof Organisation) {
            return;
        }

        $state->setVariable('eventloketSession', $this->sessionService->buildFor($user, $org));
    }

    private function fetchGemeenteVariabelen(FormState $state): void
    {
        $brkId = $state->get('evenementInGemeente.brk_identification');
        if (! is_string($brkId) || $brkId === '') {
            return;
        }

        /** @var Municipality|null $municipality */
        $municipality = Municipality::query()->where('brk_identification', $brkId)->first();
        if ($municipality === null) {
            return;
        }

        $state->setVariable(
            'gemeenteVariabelen',
            $this->municipalityService->forMunicipalityAsKeyValue($municipality),
        );
    }

    private function fetchEvenementenInDeGemeente(FormState $state): void
    {
        $start = $state->get('EvenementStart');
        $end = $state->get('EvenementEind');
        $brkId = $state->get('evenementInGemeente.brk_identification');

        if (! is_string($start) || $start === '') {
            return;
        }
        if (! is_string($end) || $end === '') {
            return;
        }
        if (! is_string($brkId) || $brkId === '') {
            return;
        }

        $result = $this->eventsService->check($start, $end, $brkId);
        $state->setVariable('evenementenInDeGemeente', $result['event_names']);
    }

    private function fetchInGemeentenResponse(FormState $state, bool $authoritativeAddresses): void
    {
        $input = $this->locationCheckInput($state, $authoritativeAddresses);

        if (! $input->hasAnyInput()) {
            // No ticked kind holds a location while a location field holds a
            // value: the organiser dropped a kind, or erased the last area or
            // route. An earlier response (the copied event's, or the one from
            // before the change) is then about a location that is no longer
            // there. Leaving it standing keeps its municipality in the choice
            // list, where it can still be submitted, and on the screen.
            //
            // A reactive run leaves out addresses whose municipality is not
            // known yet, so its empty input alone does not prove there is no
            // location: an address being typed is simply waiting for the gate.
            // Weigh it the authoritative way before wiping anything.
            $remaining = $authoritativeAddresses ? $input : $this->locationCheckInput($state, true);

            if (! $remaining->hasAnyInput() && LocationKinds::holdsAnyAnswer($state)) {
                $state->setVariable('inGemeentenResponse', null);
            }

            return;
        }

        $state->setVariable('inGemeentenResponse', $this->locationService->execute($input));
    }

    /**
     * The location check's input: the drawn areas, the drawn routes and the
     * complete addresses, each one taken only when its kind is still ticked
     * in `waarVindtHetEvenementPlaats`.
     *
     * Unticking a kind hides its field but leaves its raw value in the state
     * (see `LocationKinds`), so reading the fields directly counts locations
     * the organiser dropped. Both the fetch and its cache hash go through
     * here, so they can never disagree about what the input is.
     */
    private function locationCheckInput(FormState $state, bool $authoritativeAddresses): LocationServerCheckInput
    {
        return new LocationServerCheckInput(
            polygons: $this->collectPolygonsFromEditgrid(LocationKinds::valueFor($state, LocationKinds::BUITEN)),
            line: null,
            lines: $this->collectLinesFromEditgrid(LocationKinds::valueFor($state, LocationKinds::ROUTE)),
            addresses: $this->collectAddressesFromEditgrid(LocationKinds::valueFor($state, LocationKinds::GEBOUW), $authoritativeAddresses),
            address: null,
        );
    }

    /**
     * @param  bool  $authoritative  Zie `fetch()`. `false` slaat adressen zonder
     *                               een via auto-fill bekende gemeente over, zodat
     *                               de reactieve check geen PDOK-lookup nodig heeft.
     * @return list<array{postcode: string, houseNumber: string, brkIdentification: ?string}>|null
     */
    private function collectAddressesFromEditgrid(mixed $rows, bool $authoritative): ?array
    {
        if (! is_array($rows) || $rows === []) {
            return null;
        }

        $addresses = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $addr = $row['adresVanHetGebouwWaarUwEvenementPlaatsvindt1'] ?? null;
            if (! is_array($addr)) {
                continue;
            }
            $postcode = $addr['postcode'] ?? null;
            $huisnummer = $addr['huisnummer'] ?? null;
            if (! (is_string($postcode) && $postcode !== '' && $huisnummer !== null && $huisnummer !== '')) {
                continue;
            }

            $brk = $addr['brkGemeente'] ?? null;
            $brk = is_string($brk) && $brk !== '' ? $brk : null;

            // Reactieve modus: alleen adressen meenemen waarvan de gemeente al
            // uit de auto-fill bekend is. Een adres zonder `brkGemeente` zou een
            // PDOK-lookup vergen; dat stellen we uit tot de gate (authoritative).
            if (! $authoritative && $brk === null) {
                continue;
            }

            $addresses[] = [
                'postcode' => $postcode,
                'houseNumber' => (string) $huisnummer,
                'brkIdentification' => $brk,
            ];
        }

        return $addresses === [] ? null : $addresses;
    }

    /**
     * Pak alle GeoJSON-polygon-geometrieën uit `locatieSOpKaart`. We
     * ondersteunen twee shapes:
     *
     *   1. Nieuw (sinds Repeater-eruit): één Map-state direct,
     *      `{lat, lng, geojson: {features: [...]}}`. Map ondersteunt
     *      multi-feature; alle polygonen zitten in één state.
     *   2. Oud (Repeater-rows): `[{naamVanDeLocatieKaart, buitenLocatieVanHetEvenement: {...}}, ...]`.
     *      Backward-compat voor bestaande drafts die met de oude shape
     *      zijn opgeslagen.
     *
     * In beide gevallen pakken we `features[].geometry`-objecten — die
     * zijn zelf al GeoJSON-shapes (Polygon/MultiPolygon) die
     * `GeoJsonReader::read()` direct kan parsen.
     *
     * @return list<array<string, mixed>>|null
     */
    private function collectPolygonsFromEditgrid(mixed $value): ?array
    {
        if (! is_array($value) || $value === []) {
            return null;
        }

        // Nieuwe shape: één Map-state-object met geojson direct erin.
        if (isset($value['geojson'])) {
            return $this->extractFeatureGeometries($value, ['Polygon', 'MultiPolygon']) ?: null;
        }

        // Oude shape: Repeater-rows. Per rij ofwel direct een geojson
        // (zonder wrapper-key) of via `buitenLocatieVanHetEvenement`.
        $polygons = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                continue;
            }
            $map = $row['buitenLocatieVanHetEvenement'] ?? $row;
            if (is_array($map)) {
                array_push($polygons, ...$this->extractFeatureGeometries($map, ['Polygon', 'MultiPolygon']));
            }
        }

        return $polygons === [] ? null : $polygons;
    }

    /**
     * Pak `features[].geometry` uit een Map-state-object met shape
     * `{lat, lng, geojson: {features: [{geometry: {...}}, ...]}}`.
     *
     * @return list<array<string, mixed>>
     */
    private function extractFeatureGeometries(mixed $mapState, array $allowedTypes = []): array
    {
        if (! is_array($mapState)) {
            return [];
        }
        $geojson = $mapState['geojson'] ?? null;
        if (! is_array($geojson)) {
            return [];
        }
        $features = $geojson['features'] ?? null;
        if (! is_array($features)) {
            return [];
        }
        $out = [];
        foreach ($features as $feature) {
            if (! is_array($feature)) {
                continue;
            }
            $geometry = $feature['geometry'] ?? null;
            if (! is_array($geometry) || ! isset($geometry['type'], $geometry['coordinates'])) {
                continue;
            }
            if ($allowedTypes !== [] && ! in_array($geometry['type'], $allowedTypes, strict: true)) {
                continue;
            }
            $out[] = $geometry;
        }

        return $out;
    }

    /**
     * Pak alle GeoJSON-line-geometrieën uit de `routesOpKaart`-Repeater.
     * Zelfde patroon als `collectPolygonsFromEditgrid()`: dotswan/
     * filament-map-picker schrijft Map-state als
     * `{lat, lng, geojson: {features: [...]}}` en
     * LocationServerCheckService verwacht GeoJSON-geometry-objecten
     * (Geometry, niet de Map-wrapper). We pakken `features[].geometry`
     * eruit zodat `GeoJsonReader::read()` 'm direct kan lezen.
     *
     * Every line leaves here reduced to a point budget
     * ({@see LineSimplifier}). This is the only place where that happens, and
     * it is deliberately on the edge of the check rather than in the state:
     * both the fetch and its cache hash run through `locationCheckInput()`,
     * so they see the same reduced line, while everything else that reads
     * `routesOpKaart` -- the map, the draft, the summary, the case system --
     * keeps the full one. A route recorded as a track carries thousands of
     * positions, and the check runs `intersects` over every municipality that
     * has a geometry, synchronously, on every change to a location field.
     *
     * @return list<array<string, mixed>>|null
     */
    private function collectLinesFromEditgrid(mixed $value): ?array
    {
        if (! is_array($value) || $value === []) {
            return null;
        }

        // Nieuwe shape (sinds Route-Repeater eruit): direct een Map-state.
        if (isset($value['geojson'])) {
            return $this->simplified(
                $this->extractFeatureGeometries($value, ['LineString', 'MultiLineString'])
            ) ?: null;
        }

        // Oude shape: Repeater-rows. Per rij óf een wrapper-key
        // `routeVanHetEvenement`, óf direct een Map-state.
        $lines = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                continue;
            }
            $route = $row['routeVanHetEvenement'] ?? $row;
            if (! is_array($route)) {
                continue;
            }
            $geojson = $route['geojson'] ?? null;
            if (! is_array($geojson)) {
                continue;
            }
            $features = $geojson['features'] ?? null;
            if (! is_array($features)) {
                continue;
            }
            foreach ($features as $feature) {
                if (! is_array($feature)) {
                    continue;
                }
                $geometry = $feature['geometry'] ?? null;
                if (! is_array($geometry) || ! isset($geometry['type'], $geometry['coordinates'])) {
                    continue;
                }
                if (! in_array($geometry['type'], ['LineString', 'MultiLineString'], strict: true)) {
                    continue;
                }
                $lines[] = $geometry;
            }
        }

        return $lines === [] ? null : $this->simplified($lines);
    }

    /**
     * Reduce every line to the point budget the municipality check works on.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function simplified(array $lines): array
    {
        return array_map(
            static fn (array $line): array => LineSimplifier::simplifyGeometry($line),
            $lines,
        );
    }
}
