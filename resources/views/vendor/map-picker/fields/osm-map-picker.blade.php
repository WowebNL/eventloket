{{--
    Override van vendor/dotswan/filament-map-picker/resources/views/fields/osm-map-picker.blade.php.

    Reden: dotswan's Alpine-component schrijft de Map-state via
    `$wire.set(path, value, true)` (`true` = deferred) op de leaflet
    geoman-events. Daardoor blijft de state hangen totdat een ANDERE
    Livewire-roundtrip 'm meeflusht — wat tegenintuïtief is wanneer
    je verwacht dat een ingetekend polygon meteen tot een
    gemeente-detect leidt.

    We therefore add thin Alpine listeners on `pm:create` and `pm:remove`
    of the Leaflet map, and on `pm:edit` of the FeatureGroup that holds the
    drawn shapes (Geoman does not fire `pm:edit` on the map). They write the
    state and call `$wire.$commit()`. That forces an immediate roundtrip to
    the server, after which `ServiceFetcher::fetchInGemeentenResponse` (via
    `EventFormPage::triggerFetchesFor`) runs the drawn shape through the
    intersect check and updates `inGemeentenResponse`.

    Daarnaast zetten we GeoMan op Nederlands via `map.pm.setLang('nl')`
    zodat de toolbar-tooltips ("Klik om eerste hoekpunt te plaatsen",
    "Klaar", "Annuleren" etc.) niet in het Engels staan. Dotswan biedt
    daar geen config voor, vandaar de directe instance-aanroep.

    Verder is de markup identiek aan upstream zodat we automatisch
    profiteren van toekomstige fixes — alleen de extra @{} `init`-stap
    is van ons.

    Aanvullend staat er boven elke kaart een adres-zoekwidget (Alpine,
    puur client-side). Die roept PDOK Locatieserver `/free` aan en
    dispatcht een browser-CustomEvent `map-fly-to` met de lat/lng en het
    `statePath` van de kaart. De map-Alpine-component luistert op
    `window` en roept `setView()` aan als het statePath overeenkomt —
    zodat twee kaarten op dezelfde pagina elkaar niet storen.
    De flyToHandler gebruikt `$data.map` (Alpine reactieve data-proxy) in
    plaats van `this.map` om gegarandeerd de juiste Leaflet-instantie te
    bereiken, ongeacht hoe Alpine `this` bindt in async arrow-functions.
    De `window`-listener wordt niet expliciet opgeruimd: `$cleanup` is
    niet beschikbaar in async `x-init` in deze Alpine-versie, en
    cleanup is hier overbodig omdat de statePath-guard onbedoelde
    aanroepen voorkomt en de browser alles opruimt bij page-unload.
    De dropdown is position:absolute (relatief aan de container) met
    z-index:9999, zodat hij boven de Leaflet-kaart zweeft maar vast
    onder het invoerveld blijft zitten bij scrollen.
--}}
<x-filament-forms::field-wrapper
    :id="$getId()"
    :label="$getLabel()"
    :label-sr-only="$isLabelHidden()"
    :hint="$getHint()"
    :required="$isRequired()"
    :state-path="$getStatePath()"
>
    {{-- Adres-zoekwidget: zoekt via PDOK Locatieserver en pant de kaart.
         Dropdown is position:absolute (relatief aan container) met z-index:9999
         zodat hij boven de Leaflet-kaart zweeft maar vast onder het invoerveld
         blijft bij scrollen.
         Toetsenbord: ↓↑ navigeren, Enter selecteren, Escape sluiten.
         Debounce via $watch + setTimeout (betrouwbaarder dan x-on:input.debounce
         in combinatie met x-model in de Livewire-gebundelde Alpine). --}}
    <div
        x-data="{
            query: '',
            suggestions: [],
            open: false,
            loading: false,
            searched: false,
            activeIndex: -1,
            _timer: null,
            _selected: false,
            infoOpen: false,

            init() {
                this.$watch('query', (val) => {
                    // Sla de $watch-ronde over die door select() zelf wordt veroorzaakt,
                    // zodat het invullen van de naam de dropdown niet hereopent.
                    if (this._selected) { this._selected = false; return; }
                    clearTimeout(this._timer);
                    if (val.length < 4) {
                        this.suggestions = [];
                        this.open = false;
                        this.searched = false;
                        this.activeIndex = -1;
                        return;
                    }
                    this._timer = setTimeout(() => this.fetchSuggestions(), 400);
                });
            },

            fetchSuggestions() {
                this.loading = true;
                this.searched = false;
                const params = new URLSearchParams({
                    q: this.query,
                    fq: 'type:(adres woonplaats)',
                    rows: 8,
                    fl: 'id weergavenaam centroide_ll',
                });
                fetch(@js(\App\Services\LocatieserverService::freeSearchUrl()) + '?' + params)
                    .then(r => {
                        if (!r.ok) throw new Error('PDOK HTTP ' + r.status);
                        return r.json();
                    })
                    .then(data => {
                        this.loading = false;
                        this.searched = true;
                        this.suggestions = (data.response?.docs ?? []).filter(d => d.centroide_ll);
                        this.activeIndex = -1;
                        this.open = true;
                    })
                    .catch(err => {
                        this.loading = false;
                        this.searched = false;
                        console.error('[PDOK adreszoek]', err);
                    });
            },

            select(s) {
                const m = s.centroide_ll.match(/POINT\(([0-9.]+) ([0-9.]+)\)/);
                if (!m) return;
                window.dispatchEvent(new CustomEvent('map-fly-to', {
                    detail: {
                        statePath: '{{ $getStatePath() }}',
                        lat: parseFloat(m[2]),
                        lng: parseFloat(m[1]),
                    }
                }));
                // Zet _selected vóór query, zodat $watch de fetch overslaat.
                this._selected = true;
                this.query = s.weergavenaam;
                this.suggestions = [];
                this.searched = false;
                this.open = false;
                this.activeIndex = -1;
                clearTimeout(this._timer);
            },

            moveDown() {
                if (!this.open || this.suggestions.length === 0) return;
                this.activeIndex = Math.min(this.activeIndex + 1, this.suggestions.length - 1);
                this.scrollActiveIntoView();
            },

            moveUp() {
                if (!this.open || this.suggestions.length === 0) return;
                this.activeIndex = Math.max(this.activeIndex - 1, -1);
                this.scrollActiveIntoView();
            },

            scrollActiveIntoView() {
                this.$nextTick(() => {
                    const list = this.$refs.suggestionList;
                    if (!list) return;
                    const item = list.children[this.activeIndex];
                    if (item) item.scrollIntoView({ block: 'nearest' });
                });
            },

            confirmSelection() {
                if (this.activeIndex >= 0 && this.suggestions[this.activeIndex]) {
                    this.select(this.suggestions[this.activeIndex]);
                }
            },
        }"
        class="relative mb-2"
        x-on:click.outside="open = false; activeIndex = -1"
    >
        {{-- Input wrapper met Filament-stijl + informatie-knop naast het zoekveld --}}
        @php
            $isRouteMap = str_contains($getStatePath(), 'routes');
            $_geoMan = json_decode($getMapConfig(), true)['geoMan'] ?? [];
            $isMarkerMap = ($_geoMan['drawMarker'] ?? false) && !($_geoMan['drawPolygon'] ?? false) && !($_geoMan['drawPolyline'] ?? false);
            // A map that only draws lines gets its own route controls under
            // the map instead of the Geoman toolbar (see further down).
            $hasRouteDrawControls = \App\Filament\Forms\Components\BasemapMap::drawsOnlyRoutes($_geoMan);
            $routeConfirmModalId = 'route-draw-confirm-' . md5($getStatePath());
        @endphp
        <div class="flex items-center gap-x-2">
            <div class="fi-input-wrp flex-1">
                <div class="fi-input-wrp-content-ctn min-w-0 flex-1">
                    <input
                        type="text"
                        x-ref="searchInput"
                        x-model="query"
                        x-on:keydown.arrow-down.prevent="moveDown()"
                        x-on:keydown.arrow-up.prevent="moveUp()"
                        x-on:keydown.enter.prevent="confirmSelection()"
                        x-on:keydown.escape="open = false; activeIndex = -1"
                        placeholder="Zoek een adres om de kaart te centreren…"
                        autocomplete="off"
                        role="combobox"
                        :aria-expanded="open"
                        :aria-activedescendant="activeIndex >= 0 ? 'pdok-suggestion-{{ $getStatePath() }}-' + activeIndex : null"
                        aria-autocomplete="list"
                        aria-label="Adres zoeken"
                        class="fi-input block w-full border-none bg-transparent px-3 py-1.5 text-base text-gray-950 outline-none placeholder:text-gray-400 focus:ring-0 dark:text-white dark:placeholder:text-gray-500 sm:text-sm sm:leading-6"
                    />
                </div>
            </div>
            {{-- Informatie-knop: opent uitleg over het gebruik van de kaart --}}
            <button
                type="button"
                x-on:click="infoOpen = true"
                class="shrink-0 flex items-center justify-center w-8 h-8 rounded-full text-gray-400 hover:text-primary-600 dark:hover:text-primary-400 hover:bg-gray-100 dark:hover:bg-gray-700 transition-colors"
                title="{{ $isRouteMap ? 'Informatie: hoe teken ik een route in?' : ($isMarkerMap ? 'Informatie: hoe markeer ik een exacte locatie?' : 'Informatie: hoe teken ik een locatie in?') }}"
                aria-label="{{ $isRouteMap ? 'Informatie: hoe teken ik een route in?' : ($isMarkerMap ? 'Informatie: hoe markeer ik een exacte locatie?' : 'Informatie: hoe teken ik een locatie in?') }}"
            >
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-5 h-5" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z" />
                </svg>
            </button>
        </div>

        {{-- Dropdown: position:absolute relatief aan de container (position:relative).
             z-index:9999 zorgt dat de dropdown boven de Leaflet-kaart zweeft. --}}
        <div
            x-show="open"
            style="position:absolute;left:0;top:100%;width:100%;z-index:9999"
            class="mt-1 overflow-hidden rounded-lg border border-gray-300 bg-white shadow-xl dark:border-gray-600 dark:bg-gray-800"
        >
            {{-- Laad-indicator --}}
            <p
                x-show="loading"
                class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400"
            >Zoeken…</p>

            {{-- Geen resultaten --}}
            <p
                x-show="!loading && searched && suggestions.length === 0"
                class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400"
            >Geen resultaten gevonden voor "<span x-text="query" class="font-medium"></span>".</p>

            {{-- Resultatenlijst --}}
            <ul
                x-show="!loading && suggestions.length > 0"
                x-ref="suggestionList"
                role="listbox"
                class="overflow-y-auto max-h-60 py-1"
            >
                <template x-for="(s, i) in suggestions" :key="s.id">
                    <li
                        :id="'pdok-suggestion-{{ $getStatePath() }}-' + i"
                        x-on:mousedown.prevent="select(s)"
                        x-on:mouseover="activeIndex = i"
                        x-text="s.weergavenaam"
                        role="option"
                        :aria-selected="activeIndex === i"
                        :class="activeIndex === i
                            ? 'bg-primary-600 text-white dark:bg-primary-500'
                            : 'text-gray-800 dark:text-gray-100'"
                        class="cursor-pointer px-3 py-2 text-sm leading-5 hover:bg-primary-600 hover:text-white dark:hover:bg-primary-500"
                    ></li>
                </template>
            </ul>
        </div>

        {{-- Informatie-modal: legt in gewone taal uit hoe de kaart werkt.
             Position:fixed zodat de overlay altijd de hele viewport bedekt,
             ook als de kaart scrolt. z-index hoger dan de kaart (9999) en
             de dropdown (9999) zodat de modal daar altijd boven zweeft.
             De content is specifiek per kaarttype (route vs. markering vs. locatievlak). --}}
        <div
            x-show="infoOpen"
            x-on:keydown.escape.window="infoOpen = false"
            x-transition:enter="transition ease-out duration-150"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-100"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            x-on:click.self="infoOpen = false"
            style="position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,0.5)"
            class="flex items-start justify-center pt-20 px-4"
            role="dialog"
            aria-modal="true"
        >
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-2xl max-w-lg w-full max-h-[80vh] flex flex-col">
                {{-- Header --}}
                <div class="flex items-center justify-between px-6 pt-5 pb-4 border-b border-gray-200 dark:border-gray-700 shrink-0">
                    <h2 class="text-base font-semibold text-gray-900 dark:text-white">
                        @if($isRouteMap)
                            Hoe teken ik een route in?
                        @elseif($isMarkerMap)
                            Hoe markeer ik een exacte locatie?
                        @else
                            Hoe teken ik een locatie in?
                        @endif
                    </h2>
                    <button
                        type="button"
                        x-on:click="infoOpen = false"
                        class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-300 transition-colors rounded"
                        aria-label="Sluiten"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-5 h-5" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
                {{-- Scrollable content --}}
                <div class="overflow-y-auto flex-1 px-6 py-5 space-y-4 text-sm text-gray-700 dark:text-gray-300">
                    @if($isRouteMap)
                        <p>Op deze kaart teken je de route van je evenement in, zoals een optocht, wandeling of fietstocht. Een route is een <strong>lijn</strong> op de kaart. De knoppen staan onder de kaart.</p>
                        <ol class="list-decimal list-outside ml-4 space-y-2">
                            <li>Gebruik de <strong>zoekbalk</strong> hierboven om de kaart naar je startpunt te verplaatsen.</li>
                            <li>Klik op <strong>Route tekenen</strong>.</li>
                            <li>Klik op de kaart op het <strong>beginpunt</strong> van de route.</li>
                            <li>Klik daarna op de volgende punten langs de route. Elke klik zet een nieuw punt. Een punt verkeerd gezet? Klik op <strong>Laatste punt verwijderen</strong>.</li>
                            <li>Ben je bij het eindpunt? Klik op <strong>Route afronden</strong>. Dubbelklikken op het eindpunt, of nog een keer klikken op het laatste punt, kan ook.</li>
                        </ol>
                        <p>Heeft je evenement meer routes, bijvoorbeeld een heen- en een terugweg? Klik dan op <strong>Nog een route tekenen</strong> en herhaal stap 3 tot en met 5.</p>
                        <p>Een route aanpassen: klik op <strong>Route aanpassen</strong> en sleep een punt naar de goede plek, of haal het laatste punt weg met <strong>Laatste punt verwijderen</strong>. Een route die je net hebt afgerond, kun je meteen aanpassen.</p>
                        <p>Een route verwijderen: klik op <strong>Route verwijderen</strong>. Staan er meer routes op de kaart, dan kies je onder de kaart welke route weg moet.</p>
                        <p>Heeft een route te veel punten, bijvoorbeeld uit een GPX bestand, dan kun je die route niet op de kaart aanpassen, wel verwijderen. Pas de route dan aan in je routeprogramma en upload het GPX bestand opnieuw.</p>
                        <p class="rounded-lg bg-amber-50 dark:bg-amber-900/30 px-4 py-3 text-amber-700 dark:text-amber-300 font-medium">
                            Let op: op deze kaart kun je alleen routes (lijnen) intekenen. Vlakken en andere vormen zijn hier niet toegestaan.
                        </p>
                    @elseif($isMarkerMap)
                        <p>Op deze kaart geeft u de <strong>exacte positie</strong> aan door een pin op de kaart te plaatsen.</p>
                        <ol class="list-decimal list-outside ml-4 space-y-2">
                            <li>Gebruik de <strong>zoekbalk</strong> hierboven om de kaart te verplaatsen naar de gewenste locatie.</li>
                            <li>Klik op het <strong>pin-icoontje</strong> (markering) in de werkbalk aan de linkerkant van de kaart.</li>
                            <li>Klik op de kaart op de <strong>exacte plek</strong> waar u de markering wilt plaatsen. De pin verschijnt direct.</li>
                        </ol>
                        <p>Een markering verwijderen: klik op het <strong>gum-icoontje</strong> in de werkbalk en klik daarna op de pin die u wilt verwijderen.</p>
                        <p class="rounded-lg bg-amber-50 dark:bg-amber-900/30 px-4 py-3 text-amber-700 dark:text-amber-300 font-medium">
                            Let op: op deze kaart kunt u alleen een markering (pin) plaatsen. Vlakken en lijnen zijn hier niet toegestaan.
                        </p>
                    @else
                        <p>Op deze kaart tekent u het <strong>gebied</strong> af waar uw evenement plaatsvindt, bijvoorbeeld een festivalterrein of marktplein. U tekent de buitengrens van uw locatie als een <strong>vlak</strong> op de kaart.</p>
                        <ol class="list-decimal list-outside ml-4 space-y-2">
                            <li>Gebruik de <strong>zoekbalk</strong> hierboven om de kaart te verplaatsen naar uw locatie.</li>
                            <li>Klik op het <strong>vlak-icoontje</strong> (een veelhoek) in de werkbalk aan de rechterkant van de kaart.</li>
                            <li>Klik op de kaart om het <strong>eerste hoekpunt</strong> van uw locatie te zetten.</li>
                            <li>Klik daarna op de overige hoekpunten langs de buitenrand van uw locatie.</li>
                            <li>Sluit het vlak door op het <strong>eerste hoekpunt</strong> te klikken. Het vlak wordt blauw ingekleurd.</li>
                        </ol>
                        <p>Heeft uw evenement meerdere afgebakende gebieden (bijv. een hoofdlocatie en een apart parkeerterrein)? Herhaal dan stap 2 t/m 5 voor elk gebied.</p>
                        <p>Een vlak verwijderen: klik op het <strong>gum-icoontje</strong> in de werkbalk en klik daarna op het vlak dat u wilt verwijderen.</p>
                        <p class="rounded-lg bg-amber-50 dark:bg-amber-900/30 px-4 py-3 text-amber-700 dark:text-amber-300 font-medium">
                            Let op: op deze kaart kunt u alleen locatievlakken intekenen. Lijnen en andere vormen zijn hier niet toegestaan.
                        </p>
                    @endif
                </div>
                {{-- Footer --}}
                <div class="px-6 pb-5 pt-4 border-t border-gray-200 dark:border-gray-700 shrink-0">
                    <button
                        type="button"
                        x-on:click="infoOpen = false"
                        class="w-full rounded-lg bg-primary-600 hover:bg-primary-500 text-white px-4 py-2 text-sm font-medium transition-colors"
                    >Begrepen, sluiten</button>
                </div>
            </div>
        </div>
    </div>

    {{--
        Fix voor upstream-bug in dotswan/filament-map-picker v2.3.3:
        in resources/css/index.css regel 33-51 wordt een `z-index: auto
        !important` toegepast op alle Leaflet-panes. Daardoor verdwijnt
        getekende geometry visueel onder de tile-layer. Hier herstellen
        we de Leaflet-default-stacking via hogere specificity (.leaflet-
        container scoping) zodat onze regel wint van dotswan's !important.
    --}}
    <style>
        .leaflet-container .leaflet-tile-pane { z-index: 200 !important; }
        .leaflet-container .leaflet-overlay-pane { z-index: 400 !important; }
        .leaflet-container .leaflet-shadow-pane { z-index: 500 !important; }
        .leaflet-container .leaflet-marker-pane { z-index: 600 !important; }
        .leaflet-container .leaflet-tooltip-pane { z-index: 650 !important; }
        .leaflet-container .leaflet-popup-pane { z-index: 700 !important; }
    </style>
    @php
        // Above this many vertices in total the shapes on this map are drawn
        // but not made editable, see maps.editing.max_points.
        $maxEditablePoints = (int) config('maps.editing.max_points');
    @endphp
    <div
            wire:key="osm-map-picker-{{ $getStatePath() }}"
            x-data="mapPicker($wire, {{ $getMapConfig() }})"
            x-init="async () => {
            // Symptoom-fix voor multi-instance Alpine state-collision:
            // wanneer er meerdere Map::make() velden op dezelfde Livewire-
            // pagina staan, blijken hun Alpine-componenten op een
            // ondoorzichtige manier dezelfde data-objectreferentie te
            // delen (this.config, this.map, this.drawItems). Daardoor
            // overschrijft de tweede mapPicker-init de eerste en zien
            // beide kaarten dezelfde geojson.
            //
            // De fix omzeilt dotswan's gedeelde state door per kaart:
            // 1) de Leaflet-map aan het DOM-element zelf te koppelen
            //    (mapEl.__leafletMap), zodat we per kaart de juiste
            //    Leaflet-instance terug kunnen vinden;
            // 2) na attach() de getekende layers van DIE specifieke map
            //    weg te halen en te vervangen door de eigen geojson (uit
            //    $wire.get(_expectedStatePath));
            // 3) eigen pm:create/edit/remove/moveend-handlers te binden
            //    die direct naar _expectedStatePath schrijven, los van
            //    dotswan's gedeelde this.config.statePath.
            const _self = $data;
            const _expectedStatePath = '{{ $getStatePath() }}';

            // Fly-to handler: pakt de map via het DOM-element ipv via
            // _self.map (kan overschreven zijn door andere instance).
            const flyToHandler = (e) => {
                if (e.detail.statePath !== _expectedStatePath) return;
                const map = $refs.map && $refs.map.__leafletMap;
                if (map) {
                    map.setView([e.detail.lat, e.detail.lng], 16);
                }
            };
            window.addEventListener('map-fly-to', flyToHandler);

            // The writes of every map on the page that are still running, see
            // the save queue below. The wizard waits for them before it moves
            // to another step, so the step is checked against what the maps
            // show.
            const mapSaveQueue = window.mapSaveQueue || (window.mapSaveQueue = {
                running: new Set(),
                async settled() {
                    while (this.running.size > 0) {
                        await Promise.allSettled(Array.from(this.running));
                    }
                },
            });

            // Vertex editing puts a marker on every vertex and between every
            // pair of them, and turning it on costs more than linear time in
            // the number of vertices. A long route (for example read from a
            // GPX file) would hang the tab, so above this many vertices in
            // total the shapes on this map are drawn but not made editable.
            const _maxEditablePoints = {{ $maxEditablePoints }};
            const countPositions = (coordinates) => {
                if (!Array.isArray(coordinates)) return 0;
                if (typeof coordinates[0] === 'number') return 1;
                let count = 0;
                for (const part of coordinates) {
                    count += countPositions(part);
                }

                return count;
            };
            const countGeometryVertices = (geometry) => {
                if (!geometry) return 0;
                if (geometry.type === 'GeometryCollection') {
                    let count = 0;
                    for (const part of (geometry.geometries || [])) {
                        count += countGeometryVertices(part);
                    }

                    return count;
                }

                return countPositions(geometry.coordinates);
            };
            // Vertices of a FeatureCollection, a Feature or a bare geometry.
            const countVertices = (geojson) => {
                if (!geojson) return 0;
                if (Array.isArray(geojson.features)) {
                    let count = 0;
                    for (const feature of geojson.features) {
                        // A geometry the server keeps out of the Livewire
                        // state arrives as a reference with its size.
                        if (feature && !feature.geometry && feature.properties && feature.properties.wirePositions) {
                            count += Number(feature.properties.wirePositions) || 0;
                            continue;
                        }
                        count += countGeometryVertices(feature && feature.geometry);
                    }

                    return count;
                }

                return countGeometryVertices(geojson.type === 'Feature' ? geojson.geometry : geojson);
            };
            const exceedsEditCap = (geojson) => countVertices(geojson) > _maxEditablePoints;

            // A map that only draws lines is driven by the route controls
            // under the map instead of the Geoman toolbar.
            const _routeDrawControls = @js($hasRouteDrawControls);

            // Geometries above the vertex cap are not part of the Livewire
            // state: the server sends a feature without geometry that carries
            // a reference (properties.wireRef), and the page hands out the
            // geometry behind it. The reference stays on the drawn feature, so
            // writing the state back sends the reference, not the geometry.
            const wireRefOf = (feature) => (feature && !feature.geometry && feature.properties && typeof feature.properties.wireRef === 'string')
                ? feature.properties.wireRef
                : null;
            const wireGeometries = new Map();
            // Referenced features whose geometry could not be fetched. They
            // are not drawn, but they go back with every write, so a failed
            // fetch never removes a route from the state.
            let unresolvedFeatures = [];
            const resolveWireRefs = async (geojson) => {
                const features = (geojson && Array.isArray(geojson.features)) ? geojson.features : [];
                const resolved = [];
                const unresolved = [];
                for (const raw of features) {
                    const feature = JSON.parse(JSON.stringify(raw));
                    const ref = wireRefOf(feature);
                    if (!ref) {
                        resolved.push(feature);
                        continue;
                    }
                    let geometry = wireGeometries.get(ref) || null;
                    if (!geometry) {
                        try {
                            geometry = await $wire.loadMapGeometry(ref);
                        } catch (e) {
                            geometry = null;
                        }
                        if (geometry) {
                            wireGeometries.set(ref, geometry);
                        }
                    }
                    if (geometry) {
                        resolved.push({ type: 'Feature', properties: feature.properties, geometry });
                    } else {
                        unresolved.push(feature);
                    }
                }
                unresolvedFeatures = unresolved;

                return { type: 'FeatureCollection', features: resolved };
            };

            do {
                await (new Promise(resolve => setTimeout(resolve, 100)));
            } while (!$refs.map);

            // Geoman in Dutch. A language of our own inherits from 'nl' but
            // renames the confusing 'Bewaar' tooltip on the finish action of
            // the eraser to 'Klaar' ('Verwijder' and 'Bewaar' on the same
            // button read as ambiguous).
            if (window.L && window.L.PM) {
                try {
                    L.PM.setLang('nlEventloket', { actions: { finish: 'Klaar' } }, 'nl');
                    window.L.PM.activeLang = 'nlEventloket';
                } catch (e) {
                    window.L.PM.activeLang = 'nl';
                }
            }

            // FIX 1: monkey-patch createMap om de Leaflet-instance aan het
            // DOM-element te koppelen. DOM-elementen zijn echt per kaart
            // uniek, dus dit overleeft state-deling op _self.
            const _origCreateMap = _self.createMap;
            _self.createMap = function (el) {
                _origCreateMap.call(this, el);
                // this.map is read through Alpine's reactive proxy. Hand the
                // code below the plain Leaflet map instead. Layers added
                // through the proxy keep it as their _map, and Leaflet's
                // off() then never finds a listener registered with a plain
                // context: Geoman's snapping registers one on layerremove
                // while a vertex is dragged and cannot remove it afterwards,
                // so every later removal of a layer throws.
                el.__leafletMap = (window.Alpine && typeof window.Alpine.raw === 'function')
                    ? window.Alpine.raw(this.map)
                    : this.map;
            };

            // KRITIEK: dotswan's setCoordinates doet
            // `$wire.set(statePath, {lat, lng})` — een object ZONDER geojson.
            // Dat wordt aangeroepen vanuit:
            //   - createMap's initial setView() → moveend → updateLocation()
            //   - initFormRestoration's pageshow-listener (bij elke reload!)
            // Beide pad'en overschrijven onze geojson-state met enkel coords.
            // No-op'en MOET vóór attach() gebeuren — anders is de schade
            // al gedaan bij de eerste moveend van setView().
            _self.setMarkerRange = () => {};
            _self.setCoordinates = () => {};
            _self.updateGeoJson = () => {};
            _self.removeMap = () => {};

            // attach() draws the shapes from the state itself and, on an
            // editable map, turns on vertex editing for each of them. That
            // happens before the shapes are replaced below, so for a shape
            // above the vertex cap it would already hang the tab. Hand it no
            // shapes in that case; the code below draws them without editing.
            // Hand it no shapes either when there is nothing to draw, such as
            // the empty collection left after the last shape was removed:
            // attach() fits the map to what it drew, Leaflet throws on the
            // bounds of nothing, and the map would never finish starting.
            const _origGetGeoJson = _self.getGeoJson;
            _self.getGeoJson = function () {
                const geojson = _origGetGeoJson.call(this);

                return (countVertices(geojson) === 0 || exceedsEditCap(geojson)) ? null : geojson;
            };

            attach($refs.map);

            // FIX 2: vervang de door dotswan geladen (mogelijk verkeerde)
            // features op DEZE map door de juiste geojson uit onze eigen
            // _expectedStatePath. Bind ook eigen draw-event-handlers die
            // naar _expectedStatePath schrijven.
            setTimeout(async () => {
                const mapEl = $refs.map;
                const map = mapEl && mapEl.__leafletMap;
                if (!map) return;

                // Verwijder bestaande feature-layers (behoud tile-layer).
                const toRemove = [];
                map.eachLayer((layer) => {
                    if (window.L && layer instanceof window.L.TileLayer) return;
                    if (layer.toGeoJSON || layer.getLatLngs) {
                        toRemove.push(layer);
                    }
                });
                toRemove.forEach(layer => map.removeLayer(layer));

                // Lees onze eigen state, los van dotswan's gedeelde config.
                const state = $wire.get(_expectedStatePath) || {};
                const wireGeoJson = state.geojson || { type: 'FeatureCollection', features: [] };
                const initialGeoJson = await resolveWireRefs(wireGeoJson);

                // Whether the shapes on this map are above the vertex cap.
                // Set before shapes are (re)drawn, so onEachFeature can read it.
                let overEditCap = exceedsEditCap(initialGeoJson);

                // Geoman checks these options on each layer before its edit,
                // drag, rotate or cut mode takes the layer in, and a direct
                // pm.enable() turns itself off without allowEditing. Removal
                // (allowRemoval) stays on, so a shape above the cap can still
                // be erased. snapIgnore keeps a long shape out of the snap
                // list while another shape is drawn.
                const lockedPmOptions = { allowEditing: false, draggable: false, allowRotation: false, allowCutting: false };
                const lockLayer = (layer) => {
                    if (!layer.pm || layer._editCapSaved) return;
                    const pmOptions = {};
                    for (const key of Object.keys(lockedPmOptions)) {
                        pmOptions[key] = layer.pm.options[key];
                    }
                    layer._editCapSaved = { pmOptions, snapIgnore: layer.options.snapIgnore };
                    if (layer.pm.enabled && layer.pm.enabled()) {
                        layer.pm.disable();
                    }
                    layer.pm.setOptions(lockedPmOptions);
                    layer.options.snapIgnore = true;
                };
                const unlockLayer = (layer) => {
                    const saved = layer._editCapSaved;
                    if (!saved) return;
                    layer.pm.setOptions(saved.pmOptions);
                    if (saved.snapIgnore === undefined) {
                        delete layer.options.snapIgnore;
                    } else {
                        layer.options.snapIgnore = saved.snapIgnore;
                    }
                    delete layer._editCapSaved;
                };

                // Lokale FeatureGroup voor DEZE kaart. Geen jacht op
                // _self.drawItems — die is gedeeld en niet betrouwbaar.
                const fg = window.L.geoJSON(initialGeoJson, {
                    style: function (feature) {
                        if (feature.geometry.type === 'Polygon' || feature.geometry.type === 'MultiPolygon') {
                            return { color: '#3388ff', fillColor: '#cad9ec', weight: 2, fillOpacity: 0.4 };
                        }
                        return { color: '#3388ff', weight: 3 };
                    },
                    onEachFeature: (feature, layer) => {
                        if (overEditCap) {
                            // Locked before the layer is added, so a toolbar
                            // mode that is already on never takes it in.
                            lockLayer(layer);

                            return;
                        }
                        if (layer.pm) {
                            layer.pm.enable({ allowSelfIntersection: false });
                        }
                    }
                }).addTo(map);
                mapEl.__featureGroup = fg;

                // The message under the map only shows once someone tries to
                // change a locked shape: while the map is above the cap and a
                // toolbar mode that changes existing shapes (edit, drag,
                // rotate or cut) is on. Viewing, drawing and the eraser keep
                // working above the cap, so they do not show it. Geoman fires
                // one map event per mode when it is turned on or off.
                const shapeChangeModes = ['globalEditModeEnabled', 'globalDragModeEnabled', 'globalRotateModeEnabled', 'globalCutModeEnabled'];
                const shapeChangeModeOn = () => Boolean(map.pm) && shapeChangeModes.some((name) => typeof map.pm[name] === 'function' && map.pm[name]());
                const updateEditCapMessage = () => {
                    if ($refs.editCapMessage) {
                        $refs.editCapMessage.hidden = !(overEditCap && shapeChangeModeOn());
                    }
                };
                map.on('pm:globaleditmodetoggled pm:globaldragmodetoggled pm:globalrotatemodetoggled pm:globalcutmodetoggled', updateEditCapMessage);

                // Keep the shapes on this map out of vertex editing while they
                // are above the cap.
                const applyEditCap = () => {
                    fg.eachLayer(overEditCap ? lockLayer : unlockLayer);
                    updateEditCapMessage();
                };
                applyEditCap();

                // The map can be created while it has no size, for example
                // when a prefilled draft opens on an earlier wizard step and
                // the location step is still hidden. Leaflet only measures its
                // container on a window resize, so it would keep the empty
                // size after the step is shown: no tiles and a fit at the
                // minimum zoom. Watch the container instead, tell Leaflet the
                // new size and fit the shapes once the map can be seen.
                const hasSize = () => mapEl.clientWidth > 0 && mapEl.clientHeight > 0;
                // A single point has bounds without any extent, so a plain fit
                // zooms to the last level, where the basemap shows next to
                // nothing outside built-up areas and zooming in is disabled.
                // Fit no closer than neighbourhood level; larger shapes are not
                // affected.
                const FIT_MAX_ZOOM = 16;
                const fitToShapes = () => {
                    if (!fg.getLayers().length) return;
                    try {
                        map.fitBounds(fg.getBounds(), { maxZoom: Math.min(FIT_MAX_ZOOM, map.getMaxZoom()) });
                    } catch (e) { /* empty bounds */ }
                };
                let fitPending = false;
                if (window.ResizeObserver) {
                    new ResizeObserver(() => {
                        if (!hasSize()) return;
                        const size = map.getSize();
                        if (size.x !== mapEl.clientWidth || size.y !== mapEl.clientHeight) {
                            map.invalidateSize();
                        }
                        if (fitPending) {
                            fitPending = false;
                            fitToShapes();
                        }
                    }).observe(mapEl);
                }

                if (initialGeoJson.features && initialGeoJson.features.length) {
                    if (hasSize() || !window.ResizeObserver) {
                        fitToShapes();
                    } else {
                        fitPending = true;
                    }
                } else {
                    // Nieuw leeg item in een Repeater: overneem center + zoom van het
                    // meest recente sibling-item. Filament gebruikt UUIDs als repeater-keys,
                    // geen integers — zoek daarom naar het UUID-segment en vind alle andere
                    // maps met hetzelfde prefix en suffix.
                    const pathParts = _expectedStatePath.split('.');
                    const uuidRe = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
                    let uuidIdx = -1;
                    for (let i = pathParts.length - 1; i >= 0; i--) {
                        if (uuidRe.test(pathParts[i])) { uuidIdx = i; break; }
                    }
                    if (uuidIdx !== -1) {
                        const keyPrefix = 'osm-map-picker-' + pathParts.slice(0, uuidIdx).join('.') + '.';
                        const keySuffix = '.' + pathParts.slice(uuidIdx + 1).join('.');
                        const myKey = 'osm-map-picker-' + _expectedStatePath;
                        let siblingMapEl = null;
                        for (const el of document.querySelectorAll('[wire\\:key]')) {
                            const k = el.getAttribute('wire:key') || '';
                            if (k !== myKey && k.startsWith(keyPrefix) && k.endsWith(keySuffix)) {
                                const candidate = el.querySelector('[x-ref=map]');
                                if (candidate && candidate.__leafletMap) {
                                    siblingMapEl = candidate;
                                }
                            }
                        }
                        if (siblingMapEl && siblingMapEl.__leafletMap) {
                            map.setView(siblingMapEl.__leafletMap.getCenter(), siblingMapEl.__leafletMap.getZoom());
                        }
                    }
                }

                // Verwijder dotswan's eigen pm:create/edit/remove/update
                // handlers van DEZE map. Anders dual-writen ze naar de
                // gedeelde this.config.statePath via updateGeoJson() en
                // belandt elke getekende layer ook in de andere kaart's
                // state — bij reload zien beide kaarten dan dezelfde
                // geojson.
                map.off('pm:create');
                map.off('pm:edit');
                map.off('pm:remove');
                map.off('pm:update');

                // Fingerprint of the geometry this map last drew or wrote,
                // so the state watcher below can tell a change that came
                // from the server apart from the echo of its own write. Only
                // the geometries count: a shape drawn here carries empty
                // properties as an object, and the server echoes them back as
                // an empty array, which is not a change to what is drawn.
                const emptyGeoJson = { type: 'FeatureCollection', features: [] };
                // A referenced geometry counts by its reference, which is what
                // the state holds and what this map writes back.
                const fingerprint = (value) => {
                    try {
                        const features = (value && Array.isArray(value.features)) ? value.features : [];

                        return JSON.stringify(features.map((feature) => {
                            const ref = feature && feature.properties && feature.properties.wireRef;
                            if (typeof ref === 'string') {
                                return { ref };
                            }

                            return (feature && feature.geometry) ? feature.geometry : null;
                        }));
                    } catch (e) {
                        return null;
                    }
                };
                let renderedGeoJson = fingerprint(wireGeoJson);

                // The shapes on this map as the features of the state.
                const collectFeatures = () => {
                    const features = [];
                    fg.eachLayer((layer) => {
                        if (layer.toGeoJSON) {
                            const feature = layer.toGeoJSON();
                            // Send a referenced geometry back as its reference.
                            if (feature.properties && typeof feature.properties.wireRef === 'string') {
                                features.push({ type: 'Feature', properties: feature.properties, geometry: null });
                            } else {
                                features.push(feature);
                            }
                        }
                    });
                    features.push(...unresolvedFeatures);

                    // A shape drawn here has empty properties as an object,
                    // and the server echoes them back as an empty list. Send
                    // them as a list, so the echo equals what was sent and
                    // Livewire has no difference to merge into the state.
                    return features.map((feature) => (feature
                        && feature.properties
                        && !Array.isArray(feature.properties)
                        && Object.keys(feature.properties).length === 0)
                        ? { ...feature, properties: [] }
                        : feature);
                };

                // Write the shapes on this map to _expectedStatePath, once.
                // Resolves with the fingerprint of what was written, after the
                // server answered and Livewire merged the answer into the state.
                const writeState = async () => {
                    const features = collectFeatures();
                    const written = fingerprint({ type: 'FeatureCollection', features });
                    renderedGeoJson = written;
                    const current = $wire.get(_expectedStatePath) || {};
                    const center = map.getCenter();
                    // The field is not live, so the state is committed here
                    // and awaited: the shapes have then reached the server
                    // before anything that depends on them (a reload, the
                    // next step).
                    await Promise.allSettled([
                        $wire.set(_expectedStatePath, {
                            ...current,
                            lat: current.lat ?? center.lat,
                            lng: current.lng ?? center.lng,
                            zoom: map.getZoom(),
                            geojson: { type: 'FeatureCollection', features },
                        }),
                        $wire.$commit(),
                    ]);

                    return written;
                };

                // Save queue: one write of this map at a time.
                //
                // Livewire merges the answer to a request into the state where
                // the server differs from what was sent. A change made on the
                // map while that request runs (a shape erased, a point
                // removed) would be undone by that merge and never sent: the
                // pending update holds the same object the merge patches.
                // So a change during a write only marks the map as changed,
                // and once the write is answered the map is written again, in
                // full, as it is then. The last write always holds what the
                // organiser sees.
                //
                // Shapes that reach the state from the server while this map
                // writes (a route read from an uploaded file) win over a
                // change still waiting here: the map is redrawn from the
                // state once the writes are done.
                let writing = null;
                let writeAgain = false;
                const syncToState = () => {
                    if (writing) {
                        writeAgain = true;

                        return writing;
                    }
                    writing = (async () => {
                        try {
                            do {
                                writeAgain = false;
                                const written = await writeState();
                                const state = $wire.get(_expectedStatePath) || {};
                                if (writeAgain && fingerprint(state.geojson || emptyGeoJson) !== written) {
                                    writeAgain = false;
                                }
                            } while (writeAgain);
                        } finally {
                            writing = null;
                        }
                        // The state watcher skips the echo of these writes;
                        // compare once now, so a change from the server is
                        // still drawn.
                        await redrawFromState();
                    })();
                    const queued = writing;
                    const release = () => mapSaveQueue.running.delete(queued);
                    mapSaveQueue.running.add(queued);
                    queued.then(release, release);

                    return queued;
                };

                // Set up further down on a map with route controls.
                let routeDrawing = null;

                map.on('pm:create', (e) => {
                    if (!e.layer) return;
                    if (routeDrawing) {
                        routeDrawing.beforeCreate(e.layer);
                    }
                    // Verwijder uit dotswan's gedeelde drawItems indien aanwezig.
                    if (_self.drawItems && _self.drawItems.hasLayer && _self.drawItems.hasLayer(e.layer)) {
                        _self.drawItems.removeLayer(e.layer);
                    }
                    fg.addLayer(e.layer);
                    // A shape drawn by hand can take the map over the cap as
                    // well; applyEditCap() then locks the new shape too.
                    if (!overEditCap && exceedsEditCap(fg.toGeoJSON())) {
                        overEditCap = true;
                    }
                    if (overEditCap) {
                        applyEditCap();
                    } else if (e.layer.pm) {
                        e.layer.pm.enable({ allowSelfIntersection: false });
                    }
                    syncToState();
                    if (routeDrawing) {
                        routeDrawing.afterCreate();
                    }
                });
                // Geoman fires pm:edit on the edited layer and its parent
                // groups, never on the map. Listening on the FeatureGroup
                // covers both the shapes loaded from the state and the ones
                // drawn in this session (pm:create adds those to fg).
                fg.on('pm:edit', syncToState);
                // Called for a shape the eraser of the toolbar removed, and for
                // a route removed with the route controls.
                const removeShape = (layer) => {
                    if (layer && fg.hasLayer(layer)) {
                        fg.removeLayer(layer);
                    }
                    // Removing a shape can bring the map back under the cap:
                    // unlock what is left and hide the message. With the edit
                    // mode of the toolbar on, put those shapes in it as Geoman
                    // would have done.
                    if (overEditCap && !exceedsEditCap(fg.toGeoJSON())) {
                        overEditCap = false;
                        applyEditCap();
                        if (map.pm.globalEditModeEnabled()) {
                            fg.eachLayer((shape) => {
                                if (shape.pm) {
                                    shape.pm.enable({ allowSelfIntersection: false });
                                }
                            });
                        }
                    }
                    syncToState();
                    if (routeDrawing) {
                        routeDrawing.emit();
                    }
                };
                map.on('pm:remove', (e) => removeShape(e.layer));

                // Geometry can also reach the state from the server, for
                // example a route read from an uploaded GPX file. The shapes
                // above are only read from the state once, so redraw them
                // whenever the geometries in the state differ from what this
                // map last drew or wrote itself.
                let watchRound = 0;
                const redrawFromState = async () => {
                    const state = $wire.get(_expectedStatePath) || {};
                    const wireState = state.geojson || emptyGeoJson;
                    const incoming = fingerprint(wireState);

                    if (incoming === renderedGeoJson) {
                        return;
                    }

                    renderedGeoJson = incoming;
                    const round = ++watchRound;
                    const geojson = await resolveWireRefs(wireState);
                    // A newer change arrived while this one was fetched.
                    if (round !== watchRound) {
                        return;
                    }

                    // A new shape can cross the cap either way, so decide
                    // again before drawing it.
                    overEditCap = exceedsEditCap(geojson);
                    fg.clearLayers();
                    fg.addData(geojson);
                    applyEditCap();
                    if (routeDrawing) {
                        routeDrawing.afterRedraw();
                    }

                    if (hasSize() || !window.ResizeObserver) {
                        fitToShapes();
                    } else {
                        fitPending = true;
                    }
                };
                // While this map writes, the state holds the echo of its own
                // writes; the save queue compares once more when it is done.
                $wire.watch(_expectedStatePath, () => {
                    if (writing) return;
                    redrawFromState();
                });

                // Route controls. A map that only draws lines (routes) is
                // driven by buttons under the map instead of the Geoman
                // toolbar: draw a route, finish it, undo the last point,
                // stop, adjust and remove. The buttons and the help text live
                // in their own Alpine component below the map; it sends its
                // actions as a window event for this state path and gets the
                // drawing state back the same way, like the address search.
                if (_routeDrawControls && map.pm && map.pm.Draw && map.pm.Draw.Line) {
                    const drawLine = map.pm.Draw.Line;
                    // Finishing on a double click makes Geoman turn the
                    // double click zoom off while a line is drawn, and back on
                    // afterwards. A click on the last (or any) point of the
                    // line being drawn still finishes it as well.
                    const lineDrawOptions = { finishOn: 'dblclick' };
                    // The two clicks of a double click can land a few pixels
                    // apart. When the second one misses the point the first
                    // one set, Geoman adds a second point next to it before
                    // the double click finishes the line. Such a point is
                    // dropped again, see beforeCreate().
                    const doubleClickSlackPx = 10;
                    const doubleClickSlackMs = 1000;

                    // The toolbar is replaced by the route controls.
                    map.pm.removeControls();

                    // The hint next to the cursor while a line is drawn names
                    // the ways a line finishes here (the last point or a
                    // double click); the stock text says any point, which on
                    // a map with several routes is not true. Only lines use
                    // this text. Set after removing the toolbar: setLang
                    // rebuilds the toolbar only when it is shown.
                    try {
                        map.pm.setLang('nl', { tooltips: { finishLine: 'Klik op het laatste punt of dubbelklik om af te ronden' } }, 'nl');
                    } catch (e) {
                        // Keep the stock text.
                    }

                    let workingLayer = null;
                    let lastVertexAt = 0;
                    let doubleClickAt = 0;
                    let justFinished = false;
                    let suspendedLayers = [];

                    const isDrawing = () => drawLine.enabled();
                    const pointsInDrawing = () => (isDrawing() && workingLayer) ? workingLayer.getLatLngs().length : 0;
                    const isEditing = () => map.pm.globalEditModeEnabled() || fg.getLayers().some((layer) => layer.pm && layer.pm.enabled());
                    // The points of a route, or null for a shape that is not
                    // a single line (for example a route in several parts).
                    const linePoints = (layer) => {
                        const latlngs = layer.getLatLngs ? layer.getLatLngs() : null;
                        if (!Array.isArray(latlngs) || latlngs.some((latlng) => Array.isArray(latlng))) {
                            return null;
                        }

                        return latlngs;
                    };

                    const emit = () => {
                        window.dispatchEvent(new CustomEvent('route-draw-state', {
                            detail: {
                                statePath: _expectedStatePath,
                                drawing: isDrawing(),
                                points: pointsInDrawing(),
                                routes: fg.getLayers().length,
                                editing: !isDrawing() && isEditing(),
                                locked: overEditCap,
                                justFinished,
                                routePoints: fg.getLayers().map((layer) => {
                                    const points = linePoints(layer);

                                    return points ? points.length : 0;
                                }),
                            },
                        }));
                    };

                    // While a route is drawn, the routes already on the map
                    // leave vertex editing. Their vertex markers would catch
                    // a click or double click meant for the new route, for
                    // example when it ends where another route has a point.
                    // A click on the line of another route still reaches the
                    // map, so it sets a point of the new route.
                    const suspendEditing = () => {
                        const editable = fg.getLayers().filter((layer) => layer.pm && layer.pm.enabled());
                        if (map.pm.globalEditModeEnabled()) {
                            map.pm.disableGlobalEditMode();
                        }
                        for (const layer of editable) {
                            if (layer.pm.enabled()) {
                                layer.pm.disable();
                            }
                        }
                        suspendedLayers = suspendedLayers.concat(editable);
                    };
                    const resumeEditing = () => {
                        const layers = suspendedLayers;
                        suspendedLayers = [];
                        if (overEditCap) return;
                        for (const layer of layers) {
                            if (fg.hasLayer(layer) && layer.pm && !layer.pm.enabled()) {
                                layer.pm.enable({ allowSelfIntersection: false });
                            }
                        }
                    };

                    const startDrawing = () => {
                        if (!isDrawing()) {
                            map.pm.enableDraw('Line', lineDrawOptions);
                        }
                    };

                    // Registered before Geoman's own double click handler,
                    // which is only added once drawing starts, so this one
                    // runs first.
                    map.on('dblclick', () => {
                        doubleClickAt = Date.now();
                    });

                    map.on('pm:drawstart', (e) => {
                        if (e.shape !== 'Line') return;
                        workingLayer = e.workingLayer || null;
                        lastVertexAt = 0;
                        justFinished = false;
                        if (workingLayer) {
                            workingLayer.on('pm:vertexadded', () => {
                                lastVertexAt = Date.now();
                            });
                            workingLayer.on('pm:change', emit);
                        }
                        suspendEditing();
                        emit();
                    });
                    map.on('pm:drawend', (e) => {
                        if (e.shape !== 'Line') return;
                        workingLayer = null;
                        resumeEditing();
                        emit();
                    });
                    map.on('pm:globaleditmodetoggled', emit);

                    routeDrawing = {
                        emit,
                        // Drop the extra point of a double click whose two
                        // clicks landed a few pixels apart.
                        beforeCreate(layer) {
                            if (!(layer instanceof window.L.Polyline) || layer instanceof window.L.Polygon) return;
                            const now = Date.now();
                            if (now - doubleClickAt > 50 || now - lastVertexAt > doubleClickSlackMs) return;
                            const latlngs = layer.getLatLngs();
                            if (latlngs.length < 3) return;
                            const last = map.latLngToContainerPoint(latlngs[latlngs.length - 1]);
                            const previous = map.latLngToContainerPoint(latlngs[latlngs.length - 2]);
                            if (last.distanceTo(previous) <= doubleClickSlackPx) {
                                layer.setLatLngs(latlngs.slice(0, -1));
                            }
                        },
                        afterCreate() {
                            justFinished = true;
                            emit();
                        },
                        // Shapes redrawn from the state (a GPX upload) while
                        // a route is drawn stay out of vertex editing too.
                        afterRedraw() {
                            if (isDrawing()) {
                                suspendEditing();
                            }
                            emit();
                        },
                    };

                    // The route at a position in the list below the map, or
                    // null when the index is not a valid position.
                    const routeAt = (index) => {
                        const layers = fg.getLayers();

                        return Number.isInteger(index) && index >= 0 && index < layers.length ? layers[index] : null;
                    };

                    const highlighted = new WeakMap();

                    const actions = {
                        sync: () => {},
                        start: () => startDrawing(),
                        finish: () => {
                            if (pointsInDrawing() >= 2) {
                                drawLine._finishShape();
                            }
                        },
                        undo: () => {
                            const points = pointsInDrawing();
                            if (points >= 2) {
                                drawLine._removeLastVertex();
                            } else if (points === 1) {
                                // Geoman stops drawing when its last point
                                // goes; start again, without points.
                                map.pm.disableDraw();
                                startDrawing();
                            }
                        },
                        cancel: () => {
                            if (isDrawing()) {
                                map.pm.disableDraw();
                            }
                        },
                        toggleEdit: () => {
                            if (isDrawing()) return;
                            if (isEditing()) {
                                if (map.pm.globalEditModeEnabled()) {
                                    map.pm.disableGlobalEditMode();
                                }
                                fg.eachLayer((layer) => {
                                    if (layer.pm && layer.pm.enabled()) {
                                        layer.pm.disable();
                                    }
                                });
                            } else {
                                map.pm.enableGlobalEditMode();
                            }
                        },
                        remove: (detail) => {
                            const layer = routeAt(detail.index);
                            if (layer) {
                                removeShape(layer);
                            }
                        },
                        // Takes the last point off a finished route. A line
                        // keeps at least two points, and a map above the
                        // point cap is not changed, as with dragging.
                        removeLastPoint: (detail) => {
                            const layer = routeAt(detail.index);
                            const points = layer ? linePoints(layer) : null;
                            if (overEditCap || !points || points.length <= 2) return;
                            const editing = layer.pm && layer.pm.enabled();
                            if (editing) {
                                layer.pm.disable();
                            }
                            layer.setLatLngs(points.slice(0, -1));
                            if (editing) {
                                layer.pm.enable({ allowSelfIntersection: false });
                            }
                            syncToState();
                        },
                        // The style of a route is put back from what it was
                        // before the highlight. fg.resetStyle() cannot do that
                        // for a route drawn in this session: it has no GeoJSON
                        // feature for the style function to read.
                        highlight: (detail) => {
                            const layer = routeAt(detail.index);
                            if (!layer || !layer.setStyle) return;
                            if (detail.on) {
                                if (!highlighted.has(layer)) {
                                    highlighted.set(layer, { color: layer.options.color, weight: layer.options.weight });
                                }
                                layer.setStyle({ color: '#f59e0b', weight: 6 });
                                if (layer.bringToFront) layer.bringToFront();
                            } else if (highlighted.has(layer)) {
                                layer.setStyle(highlighted.get(layer));
                                highlighted.delete(layer);
                            }
                        },
                    };

                    // Unchecking the field that shows this map and checking it
                    // again builds a new map for the same state path. The
                    // listener of the old map then removes itself, so an
                    // action is handled by the map on the page only.
                    const onAction = (e) => {
                        if (!mapEl.isConnected) {
                            window.removeEventListener('route-draw-action', onAction);
                            return;
                        }
                        if (!e.detail || e.detail.statePath !== _expectedStatePath) return;
                        const action = Object.prototype.hasOwnProperty.call(actions, e.detail.action) ? actions[e.detail.action] : null;
                        if (!action) return;
                        if (e.detail.action !== 'sync' && e.detail.action !== 'highlight') {
                            justFinished = false;
                        }
                        action(e.detail);
                        emit();
                    };
                    window.addEventListener('route-draw-action', onAction);
                    // Adding or removing a point while editing changes the
                    // number of points the controls show.
                    fg.on('pm:edit', () => emit());

                    emit();
                }

                // Geen moveend-handler: lat/lng/zoom persistentie van de
                // map-viewport hebben we niet nodig (default-center +
                // fitBounds-na-load doen de UX al goed). Wel zit hier een
                // bug-risk: bij map.fitBounds(...) firet Leaflet meteen
                // moveend, en op dat moment kan onze ...current-spread
                // de geojson-key verliezen (Livewire-3 Proxy-spread-quirk?).
                // Resultaat: state op de server wordt overschreven met
                // {lat, lng, zoom} zonder geojson, en bij reload zijn de
                // tekeningen weg. Tot we dat veilig hebben opgelost is de
                // handler eruit.
            }, 300);

            // Cleanup: een eventueel al getekende rangeCircle weg.
            // (setMarkerRange / setCoordinates / updateGeoJson / removeMap
            // zijn al hierboven, vóór attach(), genullified.)
            if (_self.rangeCircle && _self.rangeCircle.remove) {
                _self.rangeCircle.remove();
                _self.rangeCircle = null;
            }
        }"
            wire:ignore
    >
        <div
            x-ref="map"
            {{-- isolate: the map panes and controls (z-index up to 1000)
                 then stay below the confirmation modal of the route controls. --}}
            class="w-full @if($hasRouteDrawControls) isolate @endif" style="min-height: 30vh; {{ $getExtraStyle() }}">
        </div>
        <p
            x-ref="editCapMessage"
            hidden
            role="status"
            data-map-edit-cap-message
            class="mt-2 rounded-lg bg-amber-50 dark:bg-amber-900/30 px-4 py-3 text-sm text-amber-700 dark:text-amber-300"
        >
            @if($isRouteMap)
                Deze route heeft te veel punten om op de kaart aan te passen. Pas de route aan in je routeprogramma en upload het GPX-bestand opnieuw.
            @else
                Deze vorm heeft te veel punten om op de kaart aan te passen.
            @endif
        </p>
        @if($hasRouteDrawControls)
            {{-- Route controls: a help text that follows the drawing and the
                 buttons that replace the Geoman toolbar on a route map. The
                 map code above does the work; this component only shows its
                 state and sends the actions, both as window events for this
                 state path. It sits inside wire:ignore, so a Livewire render
                 leaves it and the map alone. --}}
            <div
                data-route-draw-controls
                x-data="{
                    statePath: @js($getStatePath()),
                    modalId: @js($routeConfirmModalId),
                    ready: false,
                    drawing: false,
                    points: 0,
                    routes: 0,
                    editing: false,
                    locked: false,
                    justFinished: false,
                    routePoints: [],
                    pending: null,

                    apply(state) {
                        this.ready = true;
                        this.drawing = state.drawing;
                        this.points = state.points;
                        this.routes = state.routes;
                        this.editing = state.editing;
                        this.locked = state.locked;
                        this.justFinished = state.justFinished;
                        this.routePoints = Array.isArray(state.routePoints) ? state.routePoints : [];
                    },

                    // A line keeps at least two points.
                    canRemoveLastPoint(index) {
                        return (this.routePoints[index] || 0) > 2;
                    },

                    act(action, extra = {}) {
                        window.dispatchEvent(new CustomEvent('route-draw-action', {
                            detail: { ...extra, statePath: this.statePath, action },
                        }));
                    },

                    // The buttons for starting and finishing a route hide
                    // themselves, which would drop keyboard focus to the page.
                    // Focus moves on to the given button instead, once the
                    // new state is shown. Saving the route disables every
                    // button while the request runs, which drops the focus
                    // again, so for a few seconds the focus is put back once
                    // the button is enabled. Focus the user moved elsewhere
                    // is left alone.
                    actAndFocus(action, next) {
                        const pressed = document.activeElement;
                        this.act(action);
                        const button = this.$root.querySelector('[data-route-draw-action=' + JSON.stringify(next) + ']');
                        if (!button) return;
                        let tries = 100;
                        const focusNext = () => {
                            const active = document.activeElement;
                            if (active && active !== document.body && active !== pressed && active !== button) return;
                            if (active !== button && button.offsetParent !== null && !button.disabled) {
                                button.focus();
                            }
                            if (--tries > 0) {
                                setTimeout(focusNext, 50);
                            }
                        };
                        this.$nextTick(focusNext);
                    },

                    get help() {
                        if (this.drawing) {
                            if (this.points === 0) {
                                return 'Klik op de kaart op het beginpunt van je route.';
                            }
                            if (this.points === 1) {
                                return 'Klik op de kaart op het volgende punt van je route.';
                            }

                            return 'Klik op de volgende punten langs je route. Ben je bij het eindpunt? Klik op ‘Route afronden’. Dubbelklikken op het eindpunt kan ook.';
                        }
                        if (this.routes === 0) {
                            return 'Klik op ‘Route tekenen’ en zet je route daarna punt voor punt op de kaart.';
                        }
                        if (this.locked) {
                            return this.routes > 1
                                ? 'Je routes hebben samen te veel punten om op de kaart aan te passen. Je kunt ze wel verwijderen.'
                                : 'Deze route heeft te veel punten om op de kaart aan te passen. Je kunt hem wel verwijderen.';
                        }
                        const onMap = this.routes > 1 ? 'Je routes staan op de kaart.' : 'Je route staat op de kaart.';
                        if (this.editing) {
                            // Every change is saved right away, so a route that
                            // was just finished needs no further step.
                            const adjust = 'Sleep een punt naar de goede plek, of haal het laatste punt weg met ‘Laatste punt verwijderen’.';
                            if (this.justFinished) {
                                return 'Je route is afgerond. ' + adjust;
                            }

                            return adjust + ' Klaar? Klik op ‘Klaar met aanpassen’.';
                        }

                        return onMap + ' Wil je een punt verplaatsen? Klik op ‘Route aanpassen’.';
                    },

                    askRemove(index) {
                        this.pending = { index };
                        if (index !== null) {
                            this.act('highlight', { index, on: true });
                        }
                        this.$dispatch('open-modal', { id: this.modalId });
                    },

                    get confirmHeading() {
                        if (!this.pending || this.pending.index === null || this.routes < 2) {
                            return 'Route verwijderen?';
                        }

                        return 'Route ' + (this.pending.index + 1) + ' verwijderen?';
                    },

                    get confirmText() {
                        if (this.pending && this.pending.index === null) {
                            return 'De punten die je voor deze route hebt gezet, verdwijnen van de kaart.';
                        }

                        return 'De route verdwijnt van de kaart. Dit kun je niet ongedaan maken.';
                    },

                    confirmRemove() {
                        const pending = this.pending;
                        this.pending = null;
                        if (pending) {
                            if (pending.index === null) {
                                this.act('cancel');
                            } else {
                                this.act('remove', { index: pending.index });
                            }
                        }
                        this.$dispatch('close-modal', { id: this.modalId });
                    },

                    closed() {
                        if (this.pending && this.pending.index !== null) {
                            this.act('highlight', { index: this.pending.index, on: false });
                        }
                        this.pending = null;
                    },
                }"
                x-init="act('sync')"
                x-on:route-draw-state.window="if ($event.detail.statePath === statePath) apply($event.detail)"
                x-on:modal-closed.window="if ($event.detail.id === modalId) closed()"
                x-show="ready"
                x-cloak
                class="mt-3 space-y-3"
            >
                <p
                    role="status"
                    aria-live="polite"
                    data-route-draw-help
                    x-text="help"
                    class="rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-700 ring-1 ring-gray-950/5 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10"
                ></p>

                <div class="flex flex-wrap gap-2">
                    <x-filament::button
                        icon="heroicon-m-pencil"
                        x-show="!drawing"
                        x-on:click="actAndFocus('start', 'cancel')"
                        data-route-draw-action="start"
                    >
                        <span x-text="routes > 0 ? 'Nog een route tekenen' : 'Route tekenen'">Route tekenen</span>
                    </x-filament::button>

                    <x-filament::button
                        icon="heroicon-m-check"
                        x-show="drawing"
                        x-bind:disabled="points < 2"
                        x-on:click="actAndFocus('finish', 'start')"
                        data-route-draw-action="finish"
                    >
                        Route afronden
                    </x-filament::button>

                    <x-filament::button
                        color="gray"
                        icon="heroicon-m-arrow-uturn-left"
                        x-show="drawing"
                        x-bind:disabled="points < 1"
                        x-on:click="act('undo')"
                        data-route-draw-action="undo"
                    >
                        Laatste punt verwijderen
                    </x-filament::button>

                    {{-- While drawing: stop, or remove the route being drawn.
                         Two or more points ask for confirmation first. --}}
                    <x-filament::button
                        color="gray"
                        icon="heroicon-m-x-mark"
                        x-show="drawing"
                        x-on:click="points >= 2 ? askRemove(null) : act('cancel')"
                        data-route-draw-action="cancel"
                    >
                        <span x-text="points === 0 ? 'Stoppen met tekenen' : 'Route verwijderen'">Stoppen met tekenen</span>
                    </x-filament::button>

                    <x-filament::button
                        color="gray"
                        icon="heroicon-m-pencil-square"
                        x-show="!drawing && routes > 0"
                        x-on:click="act('toggleEdit')"
                        data-route-draw-action="edit"
                    >
                        <span x-text="editing ? 'Klaar met aanpassen' : (routes > 1 ? 'Routes aanpassen' : 'Route aanpassen')">Route aanpassen</span>
                    </x-filament::button>

                    <x-filament::button
                        color="gray"
                        icon="heroicon-m-backspace"
                        x-show="editing && !locked && routes === 1"
                        x-bind:disabled="!canRemoveLastPoint(0)"
                        x-on:click="act('removeLastPoint', { index: 0 })"
                        data-route-draw-action="remove-last-point"
                    >
                        Laatste punt verwijderen
                    </x-filament::button>

                    <x-filament::button
                        color="danger"
                        outlined
                        icon="heroicon-m-trash"
                        x-show="!drawing && routes === 1"
                        x-on:click="askRemove(0)"
                        data-route-draw-action="remove"
                    >
                        Route verwijderen
                    </x-filament::button>
                </div>

                {{-- With several routes, each one gets its own remove button.
                     Pointing at a row highlights its route on the map. --}}
                <ul
                    x-show="!drawing && routes > 1"
                    data-route-draw-list
                    class="divide-y divide-gray-200 rounded-lg ring-1 ring-gray-950/5 dark:divide-white/10 dark:ring-white/10"
                >
                    <template x-for="number in routes" x-bind:key="number">
                        <li
                            class="flex items-center justify-between gap-3 px-4 py-2 text-sm text-gray-700 dark:text-gray-300"
                            x-on:mouseenter="act('highlight', { index: number - 1, on: true })"
                            x-on:mouseleave="pending || act('highlight', { index: number - 1, on: false })"
                            x-on:focusin="act('highlight', { index: number - 1, on: true })"
                            x-on:focusout="pending || act('highlight', { index: number - 1, on: false })"
                        >
                            <span x-text="'Route ' + number"></span>
                            <span class="flex flex-wrap justify-end gap-2">
                                <x-filament::button
                                    size="sm"
                                    color="gray"
                                    icon="heroicon-m-backspace"
                                    x-show="editing && !locked"
                                    x-bind:disabled="!canRemoveLastPoint(number - 1)"
                                    x-on:click="act('removeLastPoint', { index: number - 1 })"
                                    x-bind:aria-label="'Laatste punt verwijderen, route ' + number"
                                    data-route-draw-action="remove-last-point-one"
                                >
                                    Laatste punt verwijderen
                                </x-filament::button>
                                <x-filament::button
                                    size="sm"
                                    color="danger"
                                    outlined
                                    icon="heroicon-m-trash"
                                    x-on:click="askRemove(number - 1)"
                                    x-bind:aria-label="'Route ' + number + ' verwijderen'"
                                    data-route-draw-action="remove-one"
                                >
                                    Verwijderen
                                </x-filament::button>
                            </span>
                        </li>
                    </template>
                </ul>

                <x-filament::modal
                    :id="$routeConfirmModalId"
                    teleport="body"
                    icon="heroicon-o-trash"
                    icon-color="danger"
                    alignment="center"
                    width="md"
                >
                    <x-slot name="heading">
                        <span x-text="confirmHeading">Route verwijderen?</span>
                    </x-slot>

                    <x-slot name="description">
                        <span x-text="confirmText"></span>
                    </x-slot>

                    <x-slot name="footerActions">
                        <x-filament::button
                            color="gray"
                            x-on:click="$dispatch('close-modal', { id: modalId })"
                            data-route-draw-confirm="cancel"
                        >
                            Annuleren
                        </x-filament::button>
                        <x-filament::button
                            color="danger"
                            x-on:click="confirmRemove()"
                            data-route-draw-confirm="remove"
                        >
                            Verwijderen
                        </x-filament::button>
                    </x-slot>
                </x-filament::modal>
            </div>
        @endif
        <input type="text" id="{{ $getStatePath() }}_fmrest" style="display:none"/>
    </div>
</x-filament-forms::field-wrapper>
