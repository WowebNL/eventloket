<?php

declare(strict_types=1);

namespace App\EventForm\Reporting;

use App\Enums\MunicipalityFormQuestionType;
use App\EventForm\Schema\Steps\AanvullendeVragenStep;
use App\EventForm\Schema\Steps\RisicoscanStep;
use App\EventForm\Schema\Steps\TijdenStep;
use App\EventForm\Schema\Steps\TypeAanvraagStep;
use App\EventForm\Schema\Steps\Vragenboom2Step;
use App\EventForm\State\FormState;
use App\EventForm\Support\ExtraQuestions;
use App\EventForm\Support\LocationKinds;
use App\EventForm\Support\MapPosition;
use App\EventForm\Support\TijdenOverzicht;
use App\EventForm\Support\Tussenstops;
use App\Support\Maps\Basemap;
use Carbon\Carbon;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Wizard\Step;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionObject;

/**
 * Bouwt het inzendingsbewijs als een lijst secties (één per stap)
 * met (label, waarde)-paren. Stappen die geen ingevulde velden
 * bevatten worden weggelaten zodat de PDF compact blijft.
 *
 * Werkwijze: per stap walken we via reflection door de child-
 * components van de Filament-Step, omdat Filament's eigen
 * `getChildComponents()` een container-context nodig heeft die we
 * in de queue-job (zonder mounted Livewire-component) niet hebben.
 *
 * Labels zijn vaak Closures die `$livewire->state()` gebruiken om
 * placeholders zoals `{{ watIsDeNaamVanHetEvenementVergunning }}`
 * te interpoleren. We voeden ze met een mini-stub die diezelfde
 * `state()`-methode aanbiedt — dat is exact wat Filament's eigen
 * runtime ook doet, alleen via z'n parameter-injectie.
 */
final class SubmissionReport
{
    /**
     * Fields of the risicoscan step that are present in the state (derived
     * automatically) even when the organiser never gets to see that step.
     *
     * @var list<string>
     */
    private const RISICOSCAN_DERIVED_KEYS = [
        'inWelkSeizoenVindtHetEvenementPlaats',
    ];

    /**
     * Basemap tiles actually downloaded while building the current report.
     *
     * Fetching a grid of tiles per map is bulk traffic, and a report can
     * contain an unbounded number of maps because geometry answers may sit
     * inside repeaters. The counter bounds that per report; tiles served
     * from the cache cost no request and are therefore not counted.
     */
    private int $tileRequests = 0;

    /**
     * Set once a tile download fails at the transport level (a timeout or a
     * refused connection) while building the current report.
     *
     * A tile service that does not answer will not answer the next tile
     * either, so after the first such failure the report stops asking and
     * draws the remaining maps on a plain background. That turns the worst
     * case of an unreachable service from one timeout per tile in the budget
     * into a single timeout per report.
     */
    private bool $tileServiceUnavailable = false;

    /**
     * Timeout per tile download in seconds, or null for the default from the
     * configuration. Set through {@see self::forInteractiveRequest()}.
     */
    private ?int $tileTimeout = null;

    /**
     * A copy of this report builder for use while a user waits on the
     * response, such as the summary step of the form.
     *
     * Rendering there is synchronous, so a slow tile service holds up the
     * page. This copy uses the shorter request timeout from the
     * configuration; background rendering (the submission PDF) keeps the
     * default timeout.
     */
    public function forInteractiveRequest(): self
    {
        $copy = clone $this;
        $copy->tileTimeout = (int) config('maps.tiles.report.request_timeout');

        return $copy;
    }

    /**
     * @param  list<Step>  $steps
     * @return list<array{title: string, entries: list<array{label: string, value: string}>}>
     */
    public function build(FormState $state, array $steps): array
    {
        $this->tileRequests = 0;
        $this->tileServiceUnavailable = false;
        $sections = [];

        foreach ($steps as $step) {
            $entries = $this->extractEntries($step, $state);
            if ($entries === []) {
                continue;
            }
            $title = (string) ($step->getLabel() ?? '');
            $sections[] = [
                'title' => $title !== '' ? $title : 'Sectie',
                'entries' => $entries,
            ];
        }

        return $sections;
    }

    /**
     * Display-only fields that duplicate another entry in the report.
     * The locked zaaknummer field mirrors the vooraankondiging select
     * right above it, so the report keeps only the select entry.
     *
     * @var list<string>
     */
    private const DISPLAY_ONLY_KEYS = [
        Vragenboom2Step::VOORAANKONDIGING_ZAAKNUMMER_FIELD,
    ];

    /**
     * Velden die voor de TijdenStep al in de overzichts-tabel
     * verwerkt worden — laten we niet ook nog als losse rijen tonen.
     */
    private const TIJDEN_TABEL_KEYS = [
        'OpbouwStart', 'OpbouwEind', 'OpbouwDagen',
        'EvenementStart', 'EvenementEind', 'EvenementDagen',
        'AfbouwStart', 'AfbouwEind', 'AfbouwDagen',
    ];

    /**
     * Repeaters whose rows are event locations. Their rows are labelled
     * "<repeater> — locatie N" instead of the generic "— rij N".
     *
     * @var list<string>
     */
    private const LOCATION_REPEATER_KEYS = [
        'adresVanDeGebouwEn',
        'locatieSOpKaart',
        'routesOpKaart',
    ];

    /**
     * The location fields and the `waarVindtHetEvenementPlaats` kind each one
     * belongs to. Unticking a kind hides its component but leaves the value in
     * the state (Filament keeps a hidden field's value; see `LocationKinds`),
     * so a copied application still carries the source event's address, area or
     * route. Reading such a field into the report would print a location the
     * organiser is no longer asking for. The three geometry/address fields are
     * `LocationKinds::FIELD_BY_KIND`; the two name fields hang on the same kind
     * as their component (`naamVanDeLocatieKaart` on "buiten",
     * `naamVanDeRoute` on "route") and are hidden together with it.
     *
     * The generic Open Formulieren name fields (`naamVanDeLocatie`,
     * `watIsDeNaamVanDeLocatieSWaarUwEvenementPlaatsvindt`) are deliberately not
     * here: they are not bound to a single kind and are not hidden by unticking
     * one.
     *
     * @var array<string, string>
     */
    private const LOCATION_FIELD_KIND = [
        'adresVanDeGebouwEn' => LocationKinds::GEBOUW,
        'locatieSOpKaart' => LocationKinds::BUITEN,
        'naamVanDeLocatieKaart' => LocationKinds::BUITEN,
        'routesOpKaart' => LocationKinds::ROUTE,
        'naamVanDeRoute' => LocationKinds::ROUTE,
        Tussenstops::FIELD => LocationKinds::ROUTE,
    ];

    /**
     * @return list<array{label: string, value: string, sub?: list<array{label: string, value: string}>, table?: array{header: list<string>, rows: list<list<string>>}}>
     */
    private function extractEntries(Step $step, FormState $state): array
    {
        $stubLivewire = $this->stubLivewire($state);
        $entries = [];

        $stepKey = $this->resolveStepKey($step);
        $isTijdenStep = $stepKey === TijdenStep::UUID;
        $isTypeAanvraagStep = $stepKey === TypeAanvraagStep::UUID;

        // De stap "Aanvullende vragen" bouwt z'n schema uit een Closure, en
        // `descendIntoChildren()` leest de rauwe `childComponents`: dat is
        // daar geen array, dus de walk levert niets op. Deze tak is dus geen
        // optimalisatie maar de enige manier om die antwoorden in de
        // samenvatting en de PDF te krijgen.
        if ($stepKey === AanvullendeVragenStep::UUID) {
            return $this->buildAanvullendeVragenEntries($state);
        }

        if ($isTijdenStep) {
            $tabel = $this->buildTijdenTable($state);
            if ($tabel !== null) {
                $entries[] = $tabel;
            }
        }

        if ($isTypeAanvraagStep) {
            $typeEntry = $this->buildTypeAanvraagEntry($state);
            if ($typeEntry !== null) {
                $entries[] = $typeEntry;
            }
            $zelfEntry = $this->buildZelfTeRegelenEntry($state);
            if ($zelfEntry !== null) {
                $entries[] = $zelfEntry;
            }
        }

        $walk = function (object $component, ?string $keyPrefix = null) use (&$walk, &$entries, $state, $stubLivewire, $isTijdenStep): void {
            // Repeater: per rij een sub-tabel, alle child-velden uitgeklapt.
            if ($component instanceof Repeater) {
                $key = $component->getName();
                if ($key === '') {
                    return;
                }
                if ($isTijdenStep && in_array($key, self::TIJDEN_TABEL_KEYS, true)) {
                    // Already covered by the tijden table; the rows themselves
                    // hold bare clock times, which would render as today's date.
                    return;
                }
                // A location repeater of a kind the organiser unticked still
                // holds copied-over state; keep it out of the report.
                if ($this->isDeselectedLocationField($key, $state)) {
                    return;
                }
                $fullKey = $keyPrefix === null ? $key : "{$keyPrefix}.{$key}";
                $rows = is_array($state->get($fullKey)) ? $state->get($fullKey) : [];
                if ($rows === []) {
                    return;
                }
                $repeaterLabel = $this->renderLabel($component, $stubLivewire);
                // Location repeaters read as "locatie N", the stops of a route
                // as "tussenstop N", other repeaters as the generic "rij N".
                $rowNoun = match (true) {
                    $key === Tussenstops::FIELD => 'tussenstop',
                    in_array($key, self::LOCATION_REPEATER_KEYS, true) => 'locatie',
                    default => 'rij',
                };
                // The municipality of each stop is not a field but determined
                // from its point, in the same row order as the state.
                $tussenstops = $key === Tussenstops::FIELD ? Tussenstops::submitted($state) : null;
                $rowIndex = -1;
                // Iterate rows by their actual key: a UUID in the live wizard
                // state (samenvatting), a numeric index in the dehydrated submit
                // snapshot (PDF). Reading by a forced numeric index only resolved
                // the snapshot, so the live samenvatting showed no repeater rows.
                // A separate counter drives the displayed row number.
                $rowNumber = 0;
                foreach ($rows as $rowKey => $rowData) {
                    if (! is_array($rowData)) {
                        continue;
                    }
                    $rowIndex++;
                    $subEntries = $this->extractRowEntries($component, $state, "{$fullKey}.{$rowKey}", $stubLivewire);
                    if ($tussenstops !== null && $subEntries !== [] && isset($tussenstops[$rowIndex])) {
                        $subEntries[] = [
                            'label' => 'Gemeente van de tussenstop',
                            'value' => Tussenstops::gemeenteNamen($tussenstops[$rowIndex]),
                        ];
                    }
                    if ($subEntries === []) {
                        continue;
                    }
                    $rowNumber++;
                    $entries[] = [
                        'label' => sprintf('%s — %s %d', $repeaterLabel, $rowNoun, $rowNumber),
                        'value' => '',
                        'sub' => $subEntries,
                    ];
                }

                return;
            }

            if ($component instanceof Field) {
                $key = $component->getName();
                if ($key !== '') {
                    if ($isTijdenStep && in_array($key, self::TIJDEN_TABEL_KEYS, true)) {
                        // Already covered by the tijden table; skip.
                        return;
                    }
                    if (in_array($key, self::DISPLAY_ONLY_KEYS, true)) {
                        return;
                    }
                    // A location field (the patched map, or a name field) of a
                    // kind the organiser unticked still holds copied-over state;
                    // keep it out of the report.
                    if ($this->isDeselectedLocationField($key, $state)) {
                        return;
                    }
                    $fullKey = $keyPrefix === null ? $key : "{$keyPrefix}.{$key}";
                    $entry = $this->buildEntry($component, $state, $fullKey, $stubLivewire);
                    if ($entry !== null) {
                        $entries[] = $entry;
                    }
                }
            }

            $this->descendIntoChildren($component, $walk, $keyPrefix);
        };

        $walk($step, null);

        return $entries;
    }

    /**
     * De antwoorden op de per-gemeente ingestelde aanvullende vragen.
     *
     * De vragenlijst komt uit `gemeenteVariabelen.extra_questions`; bij een
     * ingediende zaak is dat de bevroren lijst uit de snapshot, dus een later
     * gewijzigde of verwijderde vraag verandert deze PDF niet meer.
     *
     * Het padfilter wordt hier opnieuw toegepast (via `ExtraQuestions`).
     * Nodig, want deze walk kijkt niet naar `hidden`: bladert een organisator
     * terug en verandert het aanvraagpad, dan blijft het oude antwoord in de
     * state staan en zou het zonder filter alsnog in de PDF belanden.
     *
     * @return list<array{label: string, value: string}>
     */
    private function buildAanvullendeVragenEntries(FormState $state): array
    {
        $entries = [];

        foreach (ExtraQuestions::forState($state) as $question) {
            $label = trim((string) ($question['label'] ?? ''));
            if ($label === '') {
                continue;
            }

            $value = $this->renderExtraQuestionValue(
                $state->get(ExtraQuestions::fieldKey($question)),
                (string) ($question['type'] ?? ''),
            );
            if ($value === '') {
                continue;
            }

            $entries[] = [
                'label' => $label,
                'value' => $value,
            ];
        }

        return $entries;
    }

    /**
     * Antwoorden zijn strings (tekstblok, radio) of een lijst strings
     * (checkboxes). De optiewaarde is gelijk aan de optietekst, dus er valt
     * niets te vertalen — zie `AanvullendeVragenStep::optionsFor()`.
     *
     * Een meerkeuzevraag accepteert alleen een lijst. Zou z'n veldwaarde ooit
     * een boolean zijn (Livewire bindt een checkbox-groep zo zodra de state
     * geen array is), dan is er geen antwoord te tonen: `(string) true` zou
     * anders als "1" in de samenvatting en de PDF belanden.
     */
    private function renderExtraQuestionValue(mixed $value, string $type): string
    {
        if (is_array($value)) {
            return collect($value)
                ->filter(fn ($item): bool => is_scalar($item) && ! is_bool($item))
                ->map(fn ($item): string => trim((string) $item))
                ->filter()
                ->implode(', ');
        }

        if ($type === MunicipalityFormQuestionType::Checkboxes->value || is_bool($value)) {
            return '';
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Build the summary table (Opbouw / Publiek / Afbouw × Start / Eind) for
     * the Tijden step. A multi-day period gets a row per day. Empty rows (no
     * build-up or no tear-down) are dropped, and when every row is empty we
     * return null so the table does not appear in the PDF at all.
     *
     * @return array{label: string, value: string, table: array{header: list<string>, rows: list<list<string>>}}|null
     */
    private function buildTijdenTable(FormState $state): ?array
    {
        $rijenMetData = TijdenOverzicht::uitFormState($state);

        if ($rijenMetData === []) {
            return null;
        }

        return [
            'label' => 'Overzicht ingevulde tijden',
            'value' => '',
            'table' => [
                'header' => ['Activiteit', 'Start', 'Eind'],
                'rows' => $rijenMetData,
            ],
        ];
    }

    /**
     * Bouw één entry voor de onderdelen die de organisator zelf moet
     * regelen (niet via Eventloket). Retourneert null als er niets
     * zelf geregeld hoeft te worden.
     *
     * @return array{label: string, value: string, list: list<string>}|null
     */
    private function buildZelfTeRegelenEntry(FormState $state): ?array
    {
        $items = TypeAanvraagOnderdelen::buildZelfTeRegelenList($state);

        if ($items === []) {
            return null;
        }

        return [
            'label' => 'Zelf te regelen (niet via Eventloket)',
            'value' => implode(', ', $items),
            'list' => $items,
        ];
    }

    /**
     * Bouw één entry voor de TypeAanvraagStep met de afgeleide
     * "Onderdelen van uw aanvraag"-lijst. De berekening zelf staat in
     * `TypeAanvraagOnderdelen` zodat de UI-stap en de samenvatting/PDF
     * niet uit elkaar lopen.
     *
     * @return array{label: string, value: string, list: list<string>}|null
     */
    private function buildTypeAanvraagEntry(FormState $state): ?array
    {
        $items = TypeAanvraagOnderdelen::buildList($state);

        if ($items === []) {
            return null;
        }

        return [
            'label' => 'Onderdelen van uw aanvraag',
            'value' => implode(', ', $items),
            'list' => $items,
        ];
    }

    /**
     * Whether the organiser actually walked through the risicoscan step. Both
     * a melding and a vooraankondiging skip it, so anything derived there is
     * an artefact rather than an answer.
     */
    private function heeftRisicoscanDoorlopen(FormState $state): bool
    {
        return $state->isStepApplicable(RisicoscanStep::UUID);
    }

    /**
     * Is this a location field whose kind the organiser unticked? Its value is
     * then leftover state that must stay out of the report, the same way the
     * ZGW mapping and the municipality check (see `LocationKinds`) already keep
     * it out. Any other field, and any location field of a ticked kind (or when
     * no kind is ticked at all, which counts as "no opinion"), passes through
     * unchanged.
     */
    private function isDeselectedLocationField(string $key, FormState $state): bool
    {
        $kind = self::LOCATION_FIELD_KIND[$key] ?? null;

        return $kind !== null && ! LocationKinds::isSelected($state, $kind);
    }

    /**
     * @return array{label: string, value: string, svg?: string}|null
     */
    private function buildEntry(Field $component, FormState $state, string $key, object $stubLivewire): ?array
    {
        // Hidden fields carry internal state (e.g. the address auto-fill's
        // resolved BRK gemeente) that is never meant for the human-facing
        // summary or PDF. Skip them regardless of value.
        if ($component instanceof Hidden) {
            return null;
        }

        // A melding and a vooraankondiging both skip the risicoscan step, but
        // the season field is derived automatically from the start date and
        // would otherwise still show up in the summary and the PDF.
        if (in_array($key, self::RISICOSCAN_DERIVED_KEYS, true) && ! $this->heeftRisicoscanDoorlopen($state)) {
            return null;
        }

        $rawValue = $state->get($key);
        $value = $this->renderValue($component, $state, $key, $stubLivewire);

        $svg = null;
        if (is_array($rawValue) && isset($rawValue['geojson'])) {
            $svg = $this->renderGeoJsonSvg($rawValue['geojson']);
        }

        // FileUpload-velden krijgen naast de comma-string óók een
        // `files`-array zodat de blade-templates 'r een nette `<ul>`
        // van kunnen renderen — leesbaarder dan een lange comma-rij,
        // zeker bij meerdere geüploade bestanden per veld.
        $files = null;
        if ($component instanceof FileUpload) {
            $files = $this->extractFileNames($rawValue, $state->get("{$key}_namen"));
            if ($files === [] && $value === '') {
                return null;
            }
        }

        if ($value === '' && $svg === null && $files === null) {
            return null;
        }

        $label = $this->renderLabel($component, $stubLivewire);

        // Geen label = veld is voor deze context niet relevant (bv.
        // dynamische `reportQuestion_X` waarvoor `gemeenteVariabelen.
        // report_questions` nog niet gevuld is). Niet in PDF tonen.
        if (trim(strip_tags($label)) === '') {
            return null;
        }

        $entry = [
            'label' => $label,
            'value' => $value,
        ];
        if ($svg !== null) {
            $entry['svg'] = $svg;
        }
        if ($files !== null && $files !== []) {
            $entry['files'] = $files;
        }

        return $entry;
    }

    /**
     * @param  mixed  $originalNames  the sibling `{field}_namen` state
     * @return list<string>
     */
    private function extractFileNames(mixed $value, mixed $originalNames = null): array
    {
        if ($value instanceof UploadedFile) {
            return [$value->getClientOriginalName()];
        }
        if (is_string($value) && $value !== '') {
            return [$this->displayFileName($value, $originalNames)];
        }
        if (! is_array($value)) {
            return [];
        }
        $originalNames = $this->originalNamesForList($value, $originalNames);

        $names = [];
        foreach ($value as $entry) {
            if ($entry instanceof UploadedFile) {
                $names[] = $entry->getClientOriginalName();
            } elseif (is_string($entry) && $entry !== '') {
                $names[] = $this->displayFileName($entry, $originalNames);
            } elseif (is_array($entry) && isset($entry['name']) && is_string($entry['name'])) {
                $names[] = $entry['name'];
            }
        }

        return $names;
    }

    /**
     * The name to show for a stored upload. Uploaded files are stored under a
     * generated name, and the name the user uploaded the file with is kept in
     * the sibling `{field}_namen` state: a string for a single-file field, a
     * map of stored path to original name for a multi-file field. Fall back to
     * the stored file name when no original name is known (older snapshots).
     */
    private function displayFileName(string $path, mixed $originalNames): string
    {
        if (is_string($originalNames) && $originalNames !== '') {
            return $originalNames;
        }
        if (is_array($originalNames) && isset($originalNames[$path]) && is_string($originalNames[$path]) && $originalNames[$path] !== '') {
            return $originalNames[$path];
        }

        return basename($path);
    }

    /**
     * A single original name only belongs to a list holding a single file; for
     * a longer list it cannot be matched to an entry, so it is ignored.
     *
     * @param  array<int|string, mixed>  $value
     */
    private function originalNamesForList(array $value, mixed $originalNames): mixed
    {
        return is_string($originalNames) && count($value) !== 1 ? null : $originalNames;
    }

    /**
     * Walk de child-fields van één Repeater-rij, met de rij-state als
     * scope. Levert dezelfde shape als top-level entries (inclusief
     * eventuele SVG-render van een Map-veld).
     *
     * @return list<array{label: string, value: string, svg?: string}>
     */
    private function extractRowEntries(Repeater $repeater, FormState $state, string $rowKeyPrefix, object $stubLivewire): array
    {
        $entries = [];

        $walk = function (object $component) use (&$walk, &$entries, $state, $stubLivewire, $rowKeyPrefix): void {
            if ($component instanceof Repeater) {
                return; // geneste Repeaters laten we plat
            }
            if ($component instanceof Field) {
                $key = $component->getName();
                if ($key !== '') {
                    $fullKey = "{$rowKeyPrefix}.{$key}";
                    $entry = $this->buildEntry($component, $state, $fullKey, $stubLivewire);
                    if ($entry !== null) {
                        $entries[] = $entry;
                    }
                }
            }
            $this->descendIntoChildren($component, $walk, $rowKeyPrefix);
        };

        $this->descendIntoChildren($repeater, $walk, $rowKeyPrefix);

        return $entries;
    }

    /**
     * Render a GeoJSON FeatureCollection as a compact SVG for the PDF.
     * Basemap tiles form the background, with the polygons, lines and points
     * projected in Web Mercator on top. The SVG is wrapped in an `<img>` as a
     * data URI because dompdf does not render inline `<svg>`.
     *
     * @param  array<string, mixed>  $geojson
     */
    private function renderGeoJsonSvg(array $geojson): ?string
    {
        $features = $geojson['features'] ?? null;
        if (! is_array($features) || $features === []) {
            return null;
        }

        $allCoords = [];
        $shapes = [];

        foreach ($features as $feature) {
            $geometry = $feature['geometry'] ?? null;
            if (! is_array($geometry)) {
                continue;
            }
            $type = $geometry['type'] ?? null;
            $coords = $geometry['coordinates'] ?? null;
            if (! is_string($type) || ! is_array($coords)) {
                continue;
            }
            // A shape with a position the basemap cannot show is left out:
            // projecting it would fail (a pole divides by zero).
            if (! $this->hasDrawablePositions($type, $coords)) {
                continue;
            }
            $shapes[] = ['type' => $type, 'coords' => $coords];
            $this->collectCoords($type, $coords, $allCoords);
        }

        if ($allCoords === []) {
            return null;
        }

        $minLng = min(array_column($allCoords, 0));
        $maxLng = max(array_column($allCoords, 0));
        $minLat = min(array_column($allCoords, 1));
        $maxLat = max(array_column($allCoords, 1));

        $centerLat = ($minLat + $maxLat) / 2;
        $centerLng = ($minLng + $maxLng) / 2;
        $zoom = $this->estimateZoom($maxLng - $minLng, $maxLat - $minLat);

        // A 512x512 canvas, drawn from 256x256 tiles.
        $canvas = 512;
        [$tilesPng, $originPx] = $this->fetchTileMosaic($centerLat, $centerLng, $zoom, $canvas);

        $project = function (array $coord) use ($zoom, $originPx): array {
            $px = $this->lngToPixel($coord[0], $zoom) - $originPx[0];
            $py = $this->latToPixel($coord[1], $zoom) - $originPx[1];

            return [round($px, 2), round($py, 2)];
        };

        $svgPaths = '';
        foreach ($shapes as $shape) {
            $svgPaths .= $this->renderShape($shape['type'], $shape['coords'], $project);
        }

        $background = $tilesPng !== null
            ? sprintf(
                '<image href="data:image/png;base64,%s" width="%d" height="%d" preserveAspectRatio="none"/>',
                base64_encode($tilesPng),
                $canvas,
                $canvas,
            )
            : sprintf('<rect width="%d" height="%d" fill="#fafafa"/>', $canvas, $canvas);

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">%s%s<rect width="%d" height="%d" fill="none" stroke="#666" stroke-width="1"/></svg>',
            $canvas, $canvas, $canvas, $canvas, $background, $svgPaths, $canvas, $canvas,
        );

        return sprintf(
            '<img class="map-img" alt="kaart" src="data:image/svg+xml;base64,%s" />',
            base64_encode($svg),
        );
    }

    /**
     * Estimate a suitable zoom level for a bounding box size in degrees.
     * Each zoom level halves the visible extent; with 256px tiles on a 512px
     * canvas the aim is to fill roughly 70% of the canvas with the box.
     */
    private function estimateZoom(float $rangeLng, float $rangeLat): int
    {
        $extent = max($rangeLng, $rangeLat / cos(deg2rad(0))) ?: 0.001;
        // Empirical: zoom 16 is about 0.005 degrees, 15 about 0.011, 14 about 0.022.
        $zoom = (int) floor(log(360 / max($extent * 1.4, 0.0005), 2));

        return max(8, min(18, $zoom));
    }

    /**
     * Fetch the tiles covering the canvas, centred on (lat, lng) at the given
     * zoom, and stitch them into a single PNG. Returns the PNG blob plus the
     * pixel origin of the top-left corner in Web Mercator pixels, so polygon
     * and line coordinates can be projected onto it.
     *
     * Returns null for the PNG whenever no background can be produced, which
     * covers all three bounded cases as well as an unreachable tile service:
     * the caller then falls back to a plain background. That fallback is the
     * graceful degradation, so a report always renders.
     *
     * The mosaic is all or nothing. As soon as one tile that belongs on the
     * canvas cannot be drawn (refused by the budget, skipped because the tile
     * service is unavailable, or not delivered), the whole mosaic is dropped.
     * A map with only part of its background would be harder to read than a
     * plain one, and it can happen precisely at the budget limit, when some
     * tiles of a map come from the cache and the others are refused.
     *
     * @return array{0: ?string, 1: array{0: float, 1: float}}
     */
    private function fetchTileMosaic(float $lat, float $lng, int $zoom, int $canvas): array
    {
        $centerPx = [$this->lngToPixel($lng, $zoom), $this->latToPixel($lat, $zoom)];
        // Top-left corner of the canvas in world pixel coordinates.
        $originPx = [$centerPx[0] - $canvas / 2, $centerPx[1] - $canvas / 2];

        // Which tiles cover that canvas? The tile service publishes 256x256.
        $tileSize = 256;
        $tile00X = (int) floor($originPx[0] / $tileSize);
        $tile00Y = (int) floor($originPx[1] / $tileSize);
        $offsetX = (int) ($tile00X * $tileSize - $originPx[0]);
        $offsetY = (int) ($tile00Y * $tileSize - $originPx[1]);

        // How many tiles horizontally and vertically to cover the canvas?
        $tilesX = (int) ceil(($canvas - $offsetX) / $tileSize);
        $tilesY = (int) ceil(($canvas - $offsetY) / $tileSize);

        // A canvas of this size needs a small, known grid. A larger one means
        // the arithmetic above produced something unexpected, so the mosaic is
        // abandoned instead of turning into an unbounded download.
        $maxTilesPerMap = (int) config('maps.tiles.report.max_tiles_per_map');
        if ($tilesX < 1 || $tilesY < 1 || $tilesX * $tilesY > $maxTilesPerMap) {
            return [null, $originPx];
        }

        // Stitching needs the gd extension; without it, fall back to plain.
        if (! function_exists('imagecreatetruecolor')) {
            return [null, $originPx];
        }

        $mosaic = imagecreatetruecolor($canvas, $canvas);
        imagefill($mosaic, 0, 0, imagecolorallocate($mosaic, 250, 250, 250));

        $maxTile = (1 << $zoom) - 1;
        for ($dy = 0; $dy < $tilesY; $dy++) {
            for ($dx = 0; $dx < $tilesX; $dx++) {
                $tx = ($tile00X + $dx + $maxTile + 1) % ($maxTile + 1);
                $ty = $tile00Y + $dy;
                if ($ty < 0 || $ty > $maxTile) {
                    continue;
                }
                $tilePng = $this->fetchTile(Basemap::tileUrlFor($zoom, $tx, $ty));
                $tile = $tilePng !== null ? @imagecreatefromstring($tilePng) : false;
                if ($tile === false) {
                    // Stop here as well: the mosaic is dropped anyway, so the
                    // remaining tiles would only spend budget and requests.
                    imagedestroy($mosaic);

                    return [null, $originPx];
                }
                imagecopy($mosaic, $tile, $offsetX + $dx * $tileSize, $offsetY + $dy * $tileSize, 0, 0, $tileSize, $tileSize);
                imagedestroy($tile);
            }
        }

        ob_start();
        imagepng($mosaic);
        $stitched = (string) ob_get_clean();
        imagedestroy($mosaic);

        return [$stitched, $originPx];
    }

    /**
     * Fetch a single basemap tile, or null when it cannot be produced.
     *
     * Tiles are cached by URL, so a report that shows the same area several
     * times downloads it once. The per-report budget is checked inside the
     * cache callback, which means it is spent on network requests only and a
     * cached tile is always served.
     */
    private function fetchTile(string $url): ?string
    {
        $cacheKey = 'map-tile:'.sha1($url);
        $ttl = (int) config('maps.tiles.report.cache_ttl');

        return Cache::remember($cacheKey, $ttl, function () use ($url): ?string {
            if ($this->tileServiceUnavailable) {
                return null;
            }

            if ($this->tileRequests >= $this->maxTileRequestsPerReport()) {
                return null;
            }

            $this->tileRequests++;

            try {
                $response = Http::withHeaders([
                    'User-Agent' => (string) config('maps.tiles.report.user_agent'),
                ])->timeout($this->tileTimeout ?? (int) config('maps.tiles.report.timeout'))->get($url);

                if ($response->successful()) {
                    return $response->body();
                }
            } catch (\Throwable) {
                // No answer at all, so stop asking for the rest of this report.
                // The caller renders without a background.
                $this->tileServiceUnavailable = true;
            }

            return null;
        });
    }

    /**
     * Tile downloads allowed while building one report.
     *
     * Derived rather than picked: it is the grid one map may use times the
     * number of maps that may carry a full background, so the two limits stay
     * consistent when either is tuned.
     */
    private function maxTileRequestsPerReport(): int
    {
        return (int) config('maps.tiles.report.max_tiles_per_map')
            * (int) config('maps.tiles.report.max_background_maps');
    }

    private function lngToPixel(float $lng, int $zoom): float
    {
        return 256 * (1 << $zoom) * (($lng + 180) / 360);
    }

    private function latToPixel(float $lat, int $zoom): float
    {
        $latRad = deg2rad($lat);
        $sinLat = sin($latRad);

        return 256 * (1 << $zoom) * (0.5 - log((1 + $sinLat) / (1 - $sinLat)) / (4 * M_PI));
    }

    /**
     * Whether every position of a shape can be placed on the basemap. Types
     * this renderer does not draw pass, as they add nothing to the map.
     *
     * @param  array<mixed>  $coordinates
     */
    private function hasDrawablePositions(string $type, array $coordinates): bool
    {
        $positions = match ($type) {
            'Point' => [$coordinates],
            'LineString' => $coordinates,
            'Polygon' => array_merge(...array_map(fn (mixed $ring): array => (array) $ring, array_values($coordinates))),
            'MultiPolygon' => array_merge([], ...array_map(
                fn (mixed $polygon): array => array_merge([], ...array_map(fn (mixed $ring): array => (array) $ring, array_values((array) $polygon))),
                array_values($coordinates),
            )),
            default => null,
        };

        if ($positions === null) {
            return true;
        }

        foreach ($positions as $position) {
            // The renderer has always cast numeric text, so a stored map with
            // text numbers keeps rendering; only the range is new.
            if (is_array($position)) {
                $position = array_map(fn (mixed $value): mixed => is_string($value) && is_numeric($value) ? (float) $value : $value, $position);
            }
            if (MapPosition::from($position) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $bucket
     */
    private function collectCoords(string $type, mixed $coordinates, array &$bucket): void
    {
        if (! is_array($coordinates)) {
            return;
        }

        switch ($type) {
            case 'Point':
                $bucket[] = [(float) $coordinates[0], (float) $coordinates[1]];
                break;
            case 'LineString':
                foreach ($coordinates as $pt) {
                    if (is_array($pt)) {
                        $bucket[] = [(float) $pt[0], (float) $pt[1]];
                    }
                }
                break;
            case 'Polygon':
                foreach ($coordinates as $ring) {
                    foreach ((array) $ring as $pt) {
                        if (is_array($pt)) {
                            $bucket[] = [(float) $pt[0], (float) $pt[1]];
                        }
                    }
                }
                break;
            case 'MultiPolygon':
                foreach ($coordinates as $polygon) {
                    foreach ((array) $polygon as $ring) {
                        foreach ((array) $ring as $pt) {
                            if (is_array($pt)) {
                                $bucket[] = [(float) $pt[0], (float) $pt[1]];
                            }
                        }
                    }
                }
                break;
        }
    }

    private function renderShape(string $type, mixed $coords, Closure $project): string
    {
        return match ($type) {
            'Point' => is_array($coords) ? $this->svgPoint($project([(float) $coords[0], (float) $coords[1]])) : '',
            'LineString' => is_array($coords)
                ? $this->svgLine(array_map(fn ($pt) => $project([(float) $pt[0], (float) $pt[1]]), $coords))
                : '',
            'Polygon' => is_array($coords) && is_array($coords[0] ?? null)
                ? $this->svgPolygon(array_map(fn ($pt) => $project([(float) $pt[0], (float) $pt[1]]), $coords[0]))
                : '',
            'MultiPolygon' => $this->svgMultiPolygon($coords, $project),
            default => '',
        };
    }

    private function svgPoint(array $pt): string
    {
        return sprintf('<circle cx="%s" cy="%s" r="4" fill="#3478f6" stroke="#fff" stroke-width="2"/>', $pt[0], $pt[1]);
    }

    private function svgLine(array $points): string
    {
        if ($points === []) {
            return '';
        }
        $points = $this->withoutSubPixelSteps($points);
        $d = implode(' ', array_map(fn ($i, $pt) => ($i === 0 ? 'M' : 'L').$pt[0].' '.$pt[1], array_keys($points), $points));

        return sprintf('<path d="%s" fill="none" stroke="#e74c3c" stroke-width="2.5" stroke-linejoin="round"/>', $d);
    }

    /**
     * Drop the points of a projected line that lie within half a pixel of the
     * last point kept, on both axes. The canvas has a fixed size, so those
     * points cannot change what is drawn, while a route recorded once per
     * second has tens of thousands of them. The first and the last point are
     * always kept.
     *
     * @param  array<int, array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    private function withoutSubPixelSteps(array $points): array
    {
        $kept = [];
        $last = null;
        $lastIndex = array_key_last($points);

        foreach ($points as $index => $point) {
            if ($last === null
                || $index === $lastIndex
                || abs($point[0] - $last[0]) >= 0.5
                || abs($point[1] - $last[1]) >= 0.5
            ) {
                $kept[] = $point;
                $last = $point;
            }
        }

        return $kept;
    }

    private function svgPolygon(array $points): string
    {
        if ($points === []) {
            return '';
        }
        $d = implode(' ', array_map(fn ($i, $pt) => ($i === 0 ? 'M' : 'L').$pt[0].' '.$pt[1], array_keys($points), $points)).' Z';

        return sprintf('<path d="%s" fill="rgba(52,120,246,0.25)" stroke="#3478f6" stroke-width="2"/>', $d);
    }

    private function svgMultiPolygon(mixed $coords, Closure $project): string
    {
        if (! is_array($coords)) {
            return '';
        }
        $parts = '';
        foreach ($coords as $polygon) {
            if (is_array($polygon) && is_array($polygon[0] ?? null)) {
                $parts .= $this->svgPolygon(array_map(fn ($pt) => $project([(float) $pt[0], (float) $pt[1]]), $polygon[0]));
            }
        }

        return $parts;
    }

    /**
     * Walk via reflection door `childComponents` (de standaard Filament-
     * children-pool van Schemas/Components/Concerns/HasChildComponents).
     */
    private function descendIntoChildren(object $component, Closure $walk, ?string $keyPrefix): void
    {
        if (! property_exists($component, 'childComponents')) {
            return;
        }
        $reflection = new ReflectionObject($component);
        if (! $reflection->hasProperty('childComponents')) {
            return;
        }
        $prop = $reflection->getProperty('childComponents');
        $prop->setAccessible(true);
        $children = $prop->getValue($component);
        if (! is_array($children)) {
            return;
        }
        foreach ($children as $list) {
            if (! is_array($list)) {
                continue;
            }
            foreach ($list as $child) {
                if (is_object($child)) {
                    $walk($child, $keyPrefix);
                }
            }
        }
    }

    private function renderLabel(Field $component, object $stubLivewire): string
    {
        $reflection = new ReflectionObject($component);
        if (! $reflection->hasProperty('label')) {
            return $component->getName();
        }
        $prop = $reflection->getProperty('label');
        $prop->setAccessible(true);
        $raw = $prop->getValue($component);

        if ($raw instanceof Closure) {
            try {
                return (string) $raw($stubLivewire);
            } catch (\Throwable) {
                return $component->getName();
            }
        }

        return (string) ($raw ?? $component->getName());
    }

    private function renderValue(Field $component, FormState $state, string $key, object $stubLivewire): string
    {
        $value = $state->get($key);

        if ($value === null || $value === '' || $value === []) {
            return '';
        }

        return match (true) {
            $component instanceof DatePicker => $this->humanDate($value),
            $component instanceof DateTimePicker => $this->humanDateTime($value),
            $component instanceof CheckboxList => $this->renderCheckboxListValue($component, $value),
            $component instanceof Radio, $component instanceof Select => $this->renderSelectValue($component, $value, $stubLivewire),
            $component instanceof FileUpload => $this->renderFiles($value, $state->get("{$key}_namen")),
            $component instanceof Textarea, $component instanceof TextInput => (string) $value,
            default => is_scalar($value) ? (string) $value : $this->renderMixed($value),
        };
    }

    /**
     * Voor `[geselecteerde, opties]` in een CheckboxList → comma-separated
     * lijst van menselijke labels (uit `->options(...)`-mapping). Filament
     * slaat alleen de keys op; voor PDF-leesbaarheid willen we de tekst.
     */
    private function renderCheckboxListValue(CheckboxList $component, mixed $value): string
    {
        $options = $this->extractOptions($component);
        $selected = is_array($value) ? $value : [$value];

        return collect($selected)
            ->map(fn ($v) => (string) ($options[$v] ?? $v))
            ->filter()
            ->implode(', ');
    }

    /**
     * Map-state met geojson → meta-info-string ("Polygon, X punten,
     * centroïde lat/lng"). De SVG-render zit op het entry zelf via een
     * aparte `svg`-key — zie `enrichGeometryEntries()`.
     */
    private function renderMixed(mixed $value): string
    {
        if (is_array($value) && isset($value['geojson'])) {
            return $this->describeMapState($value);
        }

        return $this->renderList($value);
    }

    /**
     * @return array<int|string, string>
     */
    private function extractOptions(Field $component): array
    {
        $reflection = new ReflectionObject($component);
        if (! $reflection->hasProperty('options')) {
            return [];
        }
        $prop = $reflection->getProperty('options');
        $prop->setAccessible(true);
        $raw = $prop->getValue($component);
        if ($raw instanceof Closure) {
            return [];
        }

        return is_array($raw) ? $raw : [];
    }

    /**
     * Korte omschrijving van een Map-state-object.
     *
     * @param  array<string, mixed>  $value
     */
    private function describeMapState(array $value): string
    {
        $features = $value['geojson']['features'] ?? [];
        if (! is_array($features) || $features === []) {
            return 'Geen geometrie ingetekend';
        }
        $parts = [];
        foreach ($features as $feature) {
            $geometry = $feature['geometry'] ?? null;
            if (! is_array($geometry) || ! isset($geometry['type'])) {
                continue;
            }
            $type = (string) $geometry['type'];
            $coords = $geometry['coordinates'] ?? null;
            $count = $this->countCoordinates($type, $coords);
            $parts[] = sprintf('%s (%d punten)', $type, $count);
        }

        return $parts === [] ? 'Geometrie ingetekend' : implode('; ', $parts);
    }

    private function countCoordinates(string $type, mixed $coordinates): int
    {
        if (! is_array($coordinates)) {
            return 0;
        }

        return match ($type) {
            'Polygon' => is_array($coordinates[0] ?? null) ? count($coordinates[0]) : 0,
            'MultiPolygon' => array_sum(array_map(
                fn ($p) => is_array($p) && is_array($p[0] ?? null) ? count($p[0]) : 0,
                $coordinates,
            )),
            'LineString' => count($coordinates),
            'Point' => 1,
            default => 0,
        };
    }

    private function renderSelectValue(Field $component, mixed $value, object $stubLivewire): string
    {
        // Probeer de option-label te tonen i.p.v. de raw key. We doen dat
        // via reflection op `$options` omdat `getOptions()` ook een
        // container nodig kan hebben. Sinds dynamische options voor o.a.
        // `userSelectGemeente` als Closure leven (afhankelijk van
        // inGemeentenResponse), evalueren we die hier met de stub-livewire
        // — anders viel de render terug op de raw value (= brk_identification
        // "GM1954" i.p.v. "Beekdaelen").
        $reflection = new ReflectionObject($component);
        if ($reflection->hasProperty('options')) {
            $prop = $reflection->getProperty('options');
            $prop->setAccessible(true);
            $rawOptions = $prop->getValue($component);

            $options = $rawOptions;
            if ($rawOptions instanceof Closure) {
                try {
                    $options = $rawOptions($stubLivewire);
                } catch (\Throwable) {
                    $options = null;
                }
            }

            if (is_array($options)) {
                if (is_array($value)) {
                    return collect($value)->map(fn ($v) => (string) ($options[$v] ?? $v))->implode(', ');
                }

                return (string) ($options[$value] ?? $value);
            }
        }

        return is_array($value) ? $this->renderList($value) : (string) $value;
    }

    /** @param  array<int|string, mixed>|string|int|float|bool  $value */
    private function renderList(mixed $value): string
    {
        if (! is_array($value)) {
            return (string) $value;
        }

        return collect($value)
            ->map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v))
            ->filter()
            ->implode(', ');
    }

    /** @param  mixed  $originalNames  the sibling `{field}_namen` state */
    private function renderFiles(mixed $value, mixed $originalNames = null): string
    {
        if ($value instanceof UploadedFile) {
            return $value->getClientOriginalName();
        }
        if (! is_array($value)) {
            return is_string($value) && $value !== '' ? $this->displayFileName($value, $originalNames) : '';
        }
        $originalNames = $this->originalNamesForList($value, $originalNames);

        return collect($value)
            ->map(fn ($v) => $v instanceof UploadedFile
                ? $v->getClientOriginalName()
                : (is_string($v) ? $this->displayFileName($v, $originalNames) : (is_array($v) ? ($v['name'] ?? '') : '')))
            ->filter()
            ->implode(', ');
    }

    private function humanDateTime(mixed $value): string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return '';
        }
        $raw = (string) $value;
        if ($raw === '') {
            return '';
        }
        try {
            return Carbon::parse($raw, 'Europe/Amsterdam')->translatedFormat('j F Y · H:i');
        } catch (\Throwable) {
            // Niet parseerbaar — toon leeg i.p.v. de raw waarde, anders
            // verschijnt er bv. een ISO-format ("2026-05-21 10:00") naast
            // de geformatteerde NL-rijen in dezelfde tabel (Michel #5).
            return '';
        }
    }

    private function humanDate(mixed $value): string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return '';
        }
        $raw = (string) $value;
        if ($raw === '') {
            return '';
        }
        try {
            return Carbon::parse($raw, 'Europe/Amsterdam')->translatedFormat('j F Y');
        } catch (\Throwable) {
            // Zie humanDateTime: liever leeg dan raw-ISO leak in de tabel.
            return '';
        }
    }

    /**
     * Step::getKey() heeft een mounted container nodig (BelongsToContainer).
     * In een queue-job hebben we die niet, dus lezen we de raw `$key`-
     * property via reflection. Voor onze stappen is dat altijd de UUID-
     * string die in `Step::make()->key(self::UUID)` is gezet.
     */
    private function resolveStepKey(Step $step): ?string
    {
        $reflection = new ReflectionObject($step);
        if (! $reflection->hasProperty('key')) {
            return null;
        }
        $prop = $reflection->getProperty('key');
        $prop->setAccessible(true);
        $value = $prop->getValue($step);

        return is_string($value) ? $value : null;
    }

    private function stubLivewire(FormState $state): object
    {
        return new class($state)
        {
            public function __construct(private readonly FormState $state) {}

            public function state(): FormState
            {
                return $this->state;
            }

            /**
             * The form page answers this with the state minus the questions it
             * is no longer asking. There is no schema to ask here, and there is
             * no need for one: a report is built from a state that has already
             * been settled.
             */
            public function stateAsAsked(): FormState
            {
                return $this->state;
            }
        };
    }
}
