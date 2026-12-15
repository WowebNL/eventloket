<?php

declare(strict_types=1);

namespace App\EventForm\Schema\Steps;

use App\EventForm\Components\AddressNL;
use App\EventForm\Components\EventloketFileUpload;
use App\EventForm\Components\InfoText;
use App\EventForm\Schema\Hidden;
use App\EventForm\Schema\Label;
use App\EventForm\State\FormState;
use App\EventForm\Support\RouteGpxImport;
use App\EventForm\Support\RouteGrensgemeenteAanvraag;
use App\EventForm\Support\Tussenstops;
use App\EventForm\Validation\MapHoldsOnePoint;
use App\EventForm\Validation\MapHoldsShape;
use App\Filament\Forms\Components\BasemapMap;
use App\Models\Organisation;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use LogicException;

/**
 * @openforms-step-uuid 2186344f-9821-45d1-bd52-9900ae15fcb6
 *
 * @openforms-step-index 2
 */
final class LocatieVanHetEvenement2Step
{
    public const UUID = '2186344f-9821-45d1-bd52-9900ae15fcb6';

    /**
     * Alpine `x-init` for the GPX upload field: once a file has been uploaded,
     * take the files that were there before out of the upload widget. The
     * server already left them out of the state (see
     * RouteGpxImport::keepNewestUpload). A file the server refused (see
     * RouteGpxImport::hasTooManyLongLines) is taken out instead, as the state
     * path below shows it is not there. Files still being read or uploaded
     * are left alone; status 2 is a stored file, 5 a finished upload
     * (FilePond's FileStatus). FilePond fires its events on the DOM as
     * `FilePond:<event>`, with the instance in `detail.pond`.
     */
    private const KEEP_NEWEST_FILE_IN_WIDGET = <<<'JS'
        $el.addEventListener('FilePond:processfile', (event) => {
            const { pond, file, error } = event.detail ?? {};
            if (error || ! pond || ! file) {
                return;
            }
            // A file the server refused is not in the state: take it out of the
            // widget and leave the files that were there before alone.
            const files = $wire.get('data.gpxBestandVanDeRoute') ?? {};
            if (! Object.keys(files).includes(file.serverId)) {
                pond.removeFile(file.id);

                return;
            }
            pond.getFiles()
                .filter((other) => other.id !== file.id && [2, 5].includes(other.status))
                .forEach((other) => pond.removeFile(other.id));
        })
        JS;

    /**
     * Tells the organiser which route the municipality determination is based
     * on. The map field carries either a hand-drawn route or one loaded from a
     * GPX file, and both are determined the same way, so the note names the
     * map rather than the source it came from.
     */
    private const ROUTE_SOURCE_NOTE = '<p>Deze bepaling gaat over de route zoals die nu op de kaart staat, of u die nu zelf hebt ingetekend of uit een GPX bestand hebt geladen.</p>';

    public static function make(?Organisation $organisation = null): Step
    {
        return Step::make('Locatie')
            ->key(self::UUID)
            ->afterValidation(function ($livewire): void {
                // Autoritatieve gemeentebepaling: draai de volledige location-check
                // over adressen, vlakken en lijnen (met PDOK-fallback voor
                // handmatige adressen) en werk de afgeleiden bij. Zo rust de harde
                // eis "er moet een gemeente bepaald zijn" niet op het reactieve,
                // per-toetsaanslag bijgehouden mechanisme maar op deze gate.
                $livewire->runLocationGate();

                $state = $livewire->state();
                $items = $state->get('inGemeentenResponse.all.items');
                $aantalGemeenten = is_array($items) ? count($items) : 0;
                $keuze = $state->get('userSelectGemeente');

                // Meerdere gemeenten en nog geen keuze: toon de keuze-radio (die
                // wordt zichtbaar doordat de response nu in de state staat) en
                // blokkeer tot de organisator één gemeente kiest.
                if ($aantalGemeenten >= 2 && (! is_string($keuze) || $keuze === '')) {
                    Notification::make()
                        ->title('Kies een gemeente')
                        ->body('De ingevoerde locatie(s) of route valt binnen meerdere gemeenten. Kies hieronder de gemeente waarvoor u de aanvraag wilt doen voordat u verder gaat.')
                        ->warning()
                        ->send();

                    throw new Halt;
                }

                // Geen enkele gemeente bepaald (0 gevonden, of buiten de regio):
                // blokkeren zoals voorheen.
                if (empty($state->get('evenementInGemeente'))) {
                    Notification::make()
                        ->title('Gemeente niet bepaald')
                        ->body('Vul een adres, locatie of route in zodat de gemeente automatisch bepaald kan worden voordat u verder gaat.')
                        ->warning()
                        ->send();

                    throw new Halt;
                }
            })
            ->schema([
                // Second aanvraag for the other municipality of a route (issue
                // #9). The prefill drops everything that is tied to the first
                // municipality, so this step is where the organiser notices
                // that they are filling something in again. Saying up front
                // that this is the second aanvraag, for which municipality,
                // and which parts still need answering is the difference
                // between "I am repeating myself" and "I am finishing this".
                InfoText::info('routeGrensgemeenteAanvraagContext', fn (FormState $state) => self::renderRouteGrensgemeenteContext($state))
                    ->hidden(fn ($livewire): bool => ! is_string($livewire->state()->get(RouteGrensgemeenteAanvraag::BRON_ZAAK_FIELD))),
                CheckboxList::make('waarVindtHetEvenementPlaats')
                    ->label(Label::render('Waar vindt het evenement {{ watIsDeNaamVanHetEvenementVergunning }} plaats?'))
                    ->options([
                        'gebouw' => 'In een gebouw of meerdere gebouwen',
                        'buiten' => 'Buiten op één of meerdere plaatsen',
                        'route' => 'Op een route',
                    ])
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (CheckboxList $component, Get $get, Set $set, ?array $state): void {
                        if (in_array('gebouw', $state ?? [], true) && empty($get('adresVanDeGebouwEn'))) {
                            self::addFilledRepeaterItem($component, 'adresVanDeGebouwEn');
                        }

                        if (in_array('buiten', $state ?? [], true) && empty($get('locatieSOpKaart'))) {
                            $set('locatieSOpKaart', [(string) Str::uuid() => []]);
                        }

                        if (in_array('route', $state ?? [], true) && empty($get('routesOpKaart'))) {
                            $set('routesOpKaart', [(string) Str::uuid() => []]);
                        }
                    }),
                Repeater::make('adresVanDeGebouwEn')
                    ->label('Adres van de gebouw(en)')
                    ->addActionLabel('Nog een adres toevoegen')
                    ->schema([
                        TextInput::make('naamVanDeLocatieGebouw')
                            ->label('Naam van de locatie')
                            ->required()
                            ->maxLength(1000),
                        AddressNL::make('adresVanHetGebouwWaarUwEvenementPlaatsvindt1', 'Adres van het gebouw waar uw evenement plaatsvindt.'),
                    ])
                    ->hidden(Hidden::rule('adresVanDeGebouwEn')),
                Repeater::make('locatieSOpKaart')
                    ->label('Locatie(s) op kaart')
                    ->addActionLabel('Nog een locatie toevoegen')
                    ->schema([
                        TextInput::make('naamVanDeLocatieKaart')
                            ->label('Naam van de locatie')
                            ->required()
                            ->maxLength(1000),
                        BasemapMap::make('buitenLocatieVanHetEvenement')
                            ->label('Buiten locatie van het evenement')
                            ->defaultLocation(50.8514, 5.6910)
                            ->zoom(11)
                            ->maxZoom(19)
                            ->geoMan(true)
                            ->geoManEditable(true)
                            ->drawPolygon(true)
                            ->drawPolyline(false)
                            ->drawMarker(false)
                            ->drawCircle(false)
                            ->drawCircleMarker(false)
                            ->drawRectangle(false)
                            ->cutPolygon(false)
                            ->dragMode(false)
                            ->rotateMode(false)
                            ->showMarker(false)
                            ->extraStyles(['min-height: 25rem', 'border-radius: 0.5rem'])
                            ->columnSpanFull()
                            ->required(),
                    ])
                    ->hidden(Hidden::rule('locatieSOpKaart')),
                Fieldset::make('Route')
                    ->schema([
                        InfoText::info('infoGpx1', '<p>Je kunt de route op twee manieren opgeven: teken de route hieronder in op de kaart, of upload een GPX bestand van de route.</p><p>Upload je een GPX bestand, dan zetten we de route meteen op de kaart en hoef je zelf niets in te tekenen. Je kunt de ingeladen route daarna nog aanpassen op de kaart, tenzij de route te veel punten heeft. Pas de route dan aan in je routeprogramma en upload het GPX bestand opnieuw. De applicatie bepaalt aan de hand van de route op de kaart door welke gemeenten de route gaat, en informeert die gemeenten daarover.</p>'),
                        Repeater::make('routesOpKaart')
                            ->label('Route op kaart')
                            ->addActionLabel('Nog een route toevoegen')
                            ->schema([
                                BasemapMap::make('routeVanHetEvenement')
                                    ->label('Route van het evenement')
                                    ->defaultLocation(50.8514, 5.6910)
                                    ->zoom(11)
                                    ->maxZoom(19)
                                    ->geoMan(true)
                                    ->geoManEditable(true)
                                    ->drawPolygon(false)
                                    ->drawPolyline(true)
                                    ->drawMarker(false)
                                    ->drawCircle(false)
                                    ->drawCircleMarker(false)
                                    ->drawRectangle(false)
                                    ->cutPolygon(false)
                                    ->dragMode(false)
                                    ->rotateMode(false)
                                    ->showMarker(false)
                                    ->extraStyles(['min-height: 25rem', 'border-radius: 0.5rem'])
                                    ->columnSpanFull()
                                    ->required(),
                            ]),
                        EventloketFileUpload::make(RouteGpxImport::UPLOAD_FIELD, $organisation)
                            ->label('GPX bestand van de route')
                            ->helperText('De route uit het bestand komt op de kaart hierboven te staan en kan daar nog aangepast worden, tenzij de route te veel punten heeft. Pas de route dan aan in je routeprogramma en upload het bestand opnieuw.')
                            // A second file replaces the first. In single file
                            // mode the widget removes the first file on the
                            // server while it reads the second, and the state
                            // update of that removal drops the second file
                            // again. Several files avoid that removal; the
                            // server keeps the newest (see keepNewestUpload)
                            // and the listener below takes the older one out
                            // of the widget once the new one is uploaded.
                            ->multiple()
                            ->extraAlpineAttributes(['x-init' => self::KEEP_NEWEST_FILE_IN_WIDGET])
                            ->afterStateHydrated(function (FileUpload $component, Get $get, Set $set): void {
                                // Filament's own hydration, replaced by this callback.
                                $component->hydrateFiles();
                                $set(RouteGpxImport::UPLOAD_NAMES_FIELD, RouteGpxImport::storedNames($component->getRawState(), $get(RouteGpxImport::UPLOAD_NAMES_FIELD)));
                            })
                            ->live()
                            ->afterStateUpdated(function (FileUpload $component, Get $get, Set $set, $livewire): void {
                                $file = RouteGpxImport::uploadedFile($component->getRawState());
                                $mapState = $file !== null ? RouteGpxImport::mapStateFrom($file) : null;

                                // Refused before anything changes, so the file
                                // and the route that were there stay as they were.
                                if ($file !== null && $mapState !== null && RouteGpxImport::hasTooManyLongLines($mapState)) {
                                    RouteGpxImport::dropUpload($component, $file);
                                    $set(RouteGpxImport::UPLOAD_NAMES_FIELD, RouteGpxImport::storedNames($component->getRawState(), $get(RouteGpxImport::UPLOAD_NAMES_FIELD)));
                                    self::notifyTooManyLongLines();

                                    return;
                                }

                                $state = RouteGpxImport::keepNewestUpload($component);
                                $set(RouteGpxImport::UPLOAD_NAMES_FIELD, RouteGpxImport::storedNames($state, $get(RouteGpxImport::UPLOAD_NAMES_FIELD)));
                                self::importGpxRoute($set, $file, $mapState, $livewire);
                            }),
                        TextInput::make('naamVanDeRoute')
                            ->label('Naam van de route')
                            ->required()
                            ->maxLength(1000)
                            // Direct per keystroke synchroniseren naar
                            // Livewire-state. Nodig omdat de gemeente-
                            // response na route-tekenen een form-rerender
                            // triggert; debounce (500ms) en onBlur lieten
                            // beide een race-window open waarin de net
                            // getypte naam alsnog werd platgewalst.
                            ->live(),
                        Select::make('watVoorEvenementGaatPlaatsvindenOpDeRoute1')
                            ->label('Wat voor evenement gaat plaatsvinden op de route?')
                            ->options([
                                'fietstochtGeenWedstrijd' => 'Fietstocht - geen wedstrijd',
                                'fietstochtWedstrijd' => 'Fietstocht - wedstrijd',
                                'gemotoriseerdeToertochtGeenWedstrijd' => 'Gemotoriseerde toertocht - geen wedstrijd',
                                'gemotoriseerdeToertochtWedstrijd' => 'Gemotoriseerde toertocht - wedstrijd',
                                'wandeltochtGeenWedstrijd' => 'Wandeltocht - geen wedstrijd',
                                'wandeltochtWedstrijd' => 'Wandeltocht - wedstrijd',
                                'A112' => 'Carnavalsoptocht',
                                'A113' => 'Hardloopwedstijd',
                                'A114' => 'Overig',
                            ])
                            ->required()
                            ->live(),
                        Textarea::make('welkSoortRouteEvenementBetreftUwEvenementX')
                            ->label('Welk soort evenement vindt plaats op de route?')
                            ->required()
                            ->maxLength(10000)
                            ->hidden(function (Get $get, $livewire): bool {
                                $rule = $livewire->state()->isFieldHidden('welkSoortRouteEvenementBetreftUwEvenementX');
                                if ($rule !== null) {
                                    return $rule;
                                }

                                return ! ($get('watVoorEvenementGaatPlaatsvindenOpDeRoute1') === 'A114');
                            }),
                        CheckboxList::make('komtUwRouteOverWegenVanWegbeheerdersAndersDanDeBetreffendeGemeenteZoJaKruisDezeDanAan')
                            ->label('Komt uw route over wegen van wegbeheerders, anders dan de betreffende gemeente? Zo ja, kruis deze dan aan.')
                            ->options([
                                'provincie' => 'Provincie',
                                'waterschap' => 'Waterschap',
                                'rijkswaterstaat' => 'Rijkswaterstaat',
                                'staatsbosbeheer' => 'Staatsbosbeheer',
                            ])
                            ->live(),
                        InfoText::info('content1', '<p>Voor het gebruik van provinciale wegen, of in het geval van een wegwedstrijd die door meerdere gemeenten binnen de provincie voert dient er <a href="https://www.limburg.nl/@1161/wedstrijden-weg" target="_blank" rel="noopener noreferrer">een verzoek voor ontheffing van de openbare weg </a>gericht te worden aan de Provincie Limburg.</p>')
                            ->hidden(function (Get $get, $livewire): bool {
                                $rule = $livewire->state()->isFieldHidden('content1');
                                if ($rule !== null) {
                                    return $rule;
                                }

                                return ! (in_array('provincie', (array) $get('komtUwRouteOverWegenVanWegbeheerdersAndersDanDeBetreffendeGemeenteZoJaKruisDezeDanAan'), true));
                            }),
                        InfoText::info('content39', '<p>Voor het afgeven van een ontheffing voor het kruisen van wegen/waters van het Waterschap dient u een aanvraag te doen via <a href="https://www.waterschaplimburg.nl/overons/regels-wetgeving-0/melding-vergunning/" target="_blank" rel="noopener noreferrer">de website</a>.</p>')
                            ->hidden(function (Get $get, $livewire): bool {
                                $rule = $livewire->state()->isFieldHidden('content39');
                                if ($rule !== null) {
                                    return $rule;
                                }

                                return ! (in_array('waterschap', (array) $get('komtUwRouteOverWegenVanWegbeheerdersAndersDanDeBetreffendeGemeenteZoJaKruisDezeDanAan'), true));
                            }),
                        InfoText::info('content41', '<p>Voor het afgeven van een ontheffing voor het kruisen van wegen/waters van het Rijkswaterstaat dient u een aanvraag te doen via <a href="https://www.rijkswaterstaat.nl/wegen/wetten-regels-en-vergunningen/vergunningen-rijkswegen" target="_blank" rel="noopener noreferrer">de website van Rijkswaterstaat</a>.</p>')
                            ->hidden(function (Get $get, $livewire): bool {
                                $rule = $livewire->state()->isFieldHidden('content41');
                                if ($rule !== null) {
                                    return $rule;
                                }

                                return ! (in_array('rijkswaterstaat', (array) $get('komtUwRouteOverWegenVanWegbeheerdersAndersDanDeBetreffendeGemeenteZoJaKruisDezeDanAan'), true));
                            }),
                        InfoText::info('content40', '<p>Voor het afgeven van een ontheffing voor het kruisen van wegen/paden van het Staatsbosheer dient u een aanvraag te doen via <a href="https://www.staatsbosbeheer.nl/contact/evenementen-aanmelden" target="_blank" rel="noopener noreferrer">de website van Staatsbosbeheer</a>.</p>')
                            ->hidden(function (Get $get, $livewire): bool {
                                $rule = $livewire->state()->isFieldHidden('content40');
                                if ($rule !== null) {
                                    return $rule;
                                }

                                return ! (in_array('staatsbosbeheer', (array) $get('komtUwRouteOverWegenVanWegbeheerdersAndersDanDeBetreffendeGemeenteZoJaKruisDezeDanAan'), true));
                            }),
                        // Pas tonen zodra `inGemeentenResponse.line` daadwerkelijk
                        // gevuld is (dus na een ingetekende route + lookup van de
                        // doorkruiste gemeenten). De if/elif-cascade die voorheen
                        // in een template-string zat, is nu als gewone PHP-method
                        // — leesbaarder en bevat de gemeente-namen via `e()` zodat
                        // ze veilig in HtmlString belanden.
                        InfoText::info('routeStartEndContent2', fn (FormState $state) => self::renderRouteStatus($state))
                            ->hidden(function ($livewire): bool {
                                $line = $livewire->state()->get('inGemeentenResponse.line');

                                return ! is_array($line) || ! isset($line['start_end_equal']);
                            }),
                        self::tussenstopsRepeater(),
                    ])
                    ->hidden(function (Get $get, $livewire): bool {
                        $rule = $livewire->state()->isFieldHidden('route');
                        if ($rule !== null) {
                            return $rule;
                        }

                        return ! (in_array('route', (array) $get('waarVindtHetEvenementPlaats'), true));
                    }),
                InfoText::warning('NotWithin', '<h3>Let op</h3><p>Een ingevoerd adres of (een deel van) een getekende route of locatie valt buiten de gemeenten die EventLoket gebruiken.</p><p>Eventloket wordt gebruikt door de gemeenten:&nbsp;{{ alleGemeenteNamen }}</p>')
                    ->hidden(Hidden::rule('NotWithin')),
                Radio::make('userSelectGemeente')
                    ->label('De ingevoerde locatie(s) of route valt binnen of doorkruist meerdere gemeenten, wat is de gemeente waarbinnen u de aanvraag wilt doen?')
                    ->options(fn ($livewire): array => collect((array) $livewire->state()->get('inGemeentenResponse.all.items'))->mapWithKeys(fn ($item) => [(string) ($item['brk_identification'] ?? '') => (string) ($item['name'] ?? '')])->all())
                    ->required()
                    ->hidden(Hidden::rule('userSelectGemeente'))
                    ->live(),
                InfoText::info('contentRouteDoorkuistMeerdereGemeenteInfo', '<p>De ingetekende route doorkruist de volgende gemeente(n): {{ routeDoorGemeentenNamen|join:", " }} &nbsp;U gaat de vergunningaanvraag invullen voor de gemeente&nbsp;<strong> {% get_value evenementInGemeente \'name\' %}</strong>, de overige gemeente(n) die gebruik maken van Eventloket op de route zullen automatisch geïnformeerd worden.</p>')
                    ->hidden(Hidden::rule('contentRouteDoorkuistMeerdereGemeenteInfo')),
                InfoText::info('content200', '<p>U gaat verder met deze aanvraag voor de gemeente:<strong> {% get_value evenementInGemeente \'name\' %}</strong></p>')
                    ->hidden(Hidden::rule('content200')),
            ]);
    }

    /**
     * Intermediate stops on the route (see {@see Tussenstops}). Optional: the
     * list starts empty, but a stop that is added needs all three fields. It
     * sits inside the route fieldset, so it is only shown for a route event.
     *
     * The help text of the description names the things the melding scan
     * decides on (see AanvraagOfMeldingStep and
     * FormDerivedState::SCAN_VRAGEN_NEE), so the municipality where the stop
     * lies can judge from it whether the stop needs a melding or a permit of
     * its own.
     */
    private static function tussenstopsRepeater(): Repeater
    {
        return Repeater::make(Tussenstops::FIELD)
            ->label('Tussenstops')
            ->helperText('Stopt uw evenement onderweg op een vaste plek, bijvoorbeeld voor een rustpunt of een verzorgingspost? Voeg dan elke tussenstop toe. De gemeente waar de tussenstop ligt, krijgt deze informatie en kan zelf bepalen of er voor die plek een melding of vergunning nodig is. Heeft uw route geen tussenstops, dan hoeft u hier niets in te vullen.')
            ->addActionLabel('Tussenstop toevoegen')
            ->defaultItems(0)
            // Also a server-side rule (max:20) on submit and on every step.
            ->maxItems(Tussenstops::MAX)
            ->columnSpanFull()
            ->schema([
                TextInput::make(Tussenstops::NAAM_FIELD)
                    ->label('Naam van de tussenstop')
                    ->required()
                    ->maxLength(255),
                BasemapMap::make(Tussenstops::LOCATIE_FIELD)
                    ->label('Plek van de tussenstop')
                    ->helperText('Zet één punt op de kaart waar de tussenstop is. Eventloket bepaalt aan de hand van dit punt in welke gemeente de tussenstop ligt.')
                    ->defaultLocation(50.8514, 5.6910)
                    ->zoom(11)
                    ->maxZoom(19)
                    ->geoMan(true)
                    ->geoManEditable(true)
                    ->drawPolygon(false)
                    ->editPolygon(false)
                    ->drawPolyline(false)
                    ->drawMarker(true)
                    ->drawCircle(false)
                    ->drawCircleMarker(false)
                    ->drawRectangle(false)
                    ->cutPolygon(false)
                    ->dragMode(false)
                    ->rotateMode(false)
                    ->showMarker(false)
                    ->drawText(false)
                    ->deleteLayer(true)
                    ->showFullscreenControl(false)
                    ->extraStyles(['min-height: 25rem', 'border-radius: 0.5rem'])
                    ->columnSpanFull()
                    ->showMyLocationButton(false)
                    ->required()
                    ->rule(new MapHoldsShape)
                    ->rule(new MapHoldsOnePoint),
                Textarea::make(Tussenstops::OMSCHRIJVING_FIELD)
                    ->label('Omschrijving van de tussenstop')
                    ->helperText('Beschrijf wat er bij deze tussenstop gebeurt. Noem in ieder geval: hoeveel mensen er ongeveer tegelijk zijn, van hoe laat tot hoe laat de tussenstop duurt, of er muziek of ander geluid is (en tot hoe laat en hoe hard), of er iets wordt neergezet zoals een tent, podium of springkussen (hoeveel en hoe groot), of de tussenstop op de rijbaan, een fietspad of een parkeerplaats ligt, het verkeer of de hulpdiensten hindert of dat er een weg wordt afgesloten, en of er eten of drinken (zeker alcohol) wordt bereid of verkocht. Vermeld ook alles wat de gemeente verder moet weten.')
                    ->required()
                    ->rows(5)
                    ->maxLength(10000),
            ]);
    }

    /**
     * Adds a first item to a sibling repeater the way the repeater's own add
     * action does: the item's child schema is filled, so every field in it has
     * its key in the state from the start. An item seeded as an empty array
     * only gains its keys one by one while the organiser types, and Livewire
     * then sends each newly added key as an update of the enclosing object
     * instead of the field itself, which skips that field's
     * `afterStateUpdated` callbacks.
     */
    private static function addFilledRepeaterItem(Component $sibling, string $repeaterName): void
    {
        $repeater = $sibling->getContainer()->getComponentByStatePath($repeaterName, withHidden: true);

        if (! $repeater instanceof Repeater) {
            throw new LogicException("Repeater [{$repeaterName}] not found next to [{$sibling->getStatePath()}].");
        }

        $uuid = $repeater->generateUuid() ?? (string) Str::uuid();

        $repeater->rawState([$uuid => []]);
        $repeater->getChildSchema($uuid)?->fill();
    }

    /**
     * Status text below the route fieldset: one municipality or two
     * different ones. Only rendered once `inGemeentenResponse.line` is
     * filled (see the `->hidden(...)` on the matching InfoText).
     */
    private static function renderRouteStatus(FormState $state): string
    {
        $line = $state->get('inGemeentenResponse.line');
        if (! is_array($line)) {
            return '';
        }

        $startNaam = (string) ($line['start']['name'] ?? '');
        $eindNaam = (string) ($line['end']['name'] ?? '');

        if (($line['start_end_equal'] ?? null) === true) {
            return '<p>De route start en eindigt binnen de gemeente <strong>'.e($startNaam).'</strong>.</p>'
                .self::ROUTE_SOURCE_NOTE;
        }

        // Deliberately municipality-neutral about the second aanvraag: at the
        // moment this renders, the organiser has not yet chosen which of the
        // two they are filing with, so naming one of them here would be a
        // guess.
        return '<p>De route start in de gemeente <strong>'.e($startNaam).'</strong> '
            .'en eindigt in de gemeente <strong>'.e($eindNaam).'</strong>. '
            .'Beide gemeenten moeten uw evenement beoordelen, dus er zijn twee aanvragen nodig. '
            .'U vult dit formulier in voor één van beide gemeenten. Zodra u deze aanvraag heeft '
            .'ingediend, staat in Eventloket bij de aanvraag de knop "Aanvraag voor de andere '
            .'gemeente starten" klaar. Daarmee begint de tweede aanvraag met uw antwoorden al '
            .'ingevuld en de andere gemeente al gekozen; u vult dan alleen opnieuw in wat per '
            .'gemeente verschilt.</p>'
            .self::ROUTE_SOURCE_NOTE;
    }

    /**
     * The file holds more long lines than the form can carry (see
     * RouteGpxImport::hasTooManyLongLines). Nothing was taken from it.
     */
    private static function notifyTooManyLongLines(): void
    {
        Notification::make()
            ->title('GPX bestand niet ingeladen')
            ->body(sprintf(
                'Dit GPX-bestand bevat meer dan %d lange routes of routedelen en dat kan Eventloket niet in één keer op de kaart zetten. Verdeel de routes over meerdere aanvragen of upload een bestand met minder routes.',
                RouteGpxImport::maxLongLines(),
            ))
            ->danger()
            ->persistent()
            ->send();
    }

    /**
     * Context block at the top of this step in the second aanvraag: which
     * aanvraag this one continues, which municipality it is for and which end
     * of the route that municipality sits at, plus what is left to answer. The
     * municipality name and zaaknummer are presets written by the conversion,
     * so they are escaped here rather than trusted.
     */
    private static function renderRouteGrensgemeenteContext(FormState $state): string
    {
        $gemeente = $state->get(RouteGrensgemeenteAanvraag::GEMEENTE_NAAM_FIELD);
        $zaaknummer = $state->get(RouteGrensgemeenteAanvraag::BRON_ZAAKNUMMER_FIELD);
        $kant = $state->get(RouteGrensgemeenteAanvraag::KANT_FIELD);

        $kantZin = match ($kant) {
            RouteGrensgemeenteAanvraag::KANT_START => ', waar uw route start',
            RouteGrensgemeenteAanvraag::KANT_EIND => ', waar uw route eindigt',
            default => '',
        };

        $gemeenteZin = is_string($gemeente) && $gemeente !== ''
            ? 'de gemeente <strong>'.e($gemeente).'</strong>'.$kantZin
            : 'de andere gemeente op uw route';

        $bronZin = is_string($zaaknummer) && $zaaknummer !== ''
            ? ' Uw antwoorden uit aanvraag <strong>'.e($zaaknummer).'</strong> zijn overgenomen.'
            : ' Uw antwoorden uit uw eerdere aanvraag zijn overgenomen.';

        return '<p>Dit is de tweede aanvraag voor uw route-evenement, voor '.$gemeenteZin.'.'
            .$bronZin.' U herhaalt uw eerste aanvraag dus niet: u vult alleen opnieuw in '
            .'wat per gemeente verschilt.</p>'
            .'<ul>'
            .'<li>de locatiegegevens op deze pagina</li>'
            .'<li>de vragen die deze gemeente zelf stelt</li>'
            .'<li>de risicoscan en de indieningstermijn van deze gemeente</li>'
            .'</ul>'
            .'<p>Uw eerste aanvraag blijft gewoon open bij de andere gemeente op de route.</p>';
    }

    /**
     * Read an uploaded GPX file into the route map field.
     *
     * The parsed track becomes the value of the map field, which is the same
     * state the map renders, the municipality check reads and the case system
     * receives. Drawing by hand therefore stops being necessary because the
     * field is filled, not because its `required()` rule was relaxed.
     *
     * `EventFormPage::updated()` runs before Filament calls this hook, so the
     * municipality check for this round trip has already run against the state
     * as it was before the file arrived; `refreshLocationCheck()` runs it
     * again against the route that is now there.
     *
     * @param  array<string, mixed>|null  $mapState  the file read by RouteGpxImport::mapStateFrom()
     */
    private static function importGpxRoute(Set $set, ?TemporaryUploadedFile $file, ?array $mapState, mixed $livewire): void
    {
        if ($file === null) {
            return;
        }

        if ($mapState === null) {
            Notification::make()
                ->title('Geen route in het GPX bestand')
                ->body('Uit dit bestand konden we geen route halen. Het bestand blijft als bijlage bewaard; teken de route zelf in op de kaart.')
                ->warning()
                ->send();

            return;
        }

        $set(RouteGpxImport::ROUTE_FIELD, $mapState);

        if (method_exists($livewire, 'refreshLocationCheck')) {
            $livewire->refreshLocationCheck();
        }

        Notification::make()
            ->title('Route op de kaart gezet')
            ->body('De route uit het GPX bestand staat nu op de kaart en vervangt wat daar stond. U kunt de route op de kaart nog aanpassen, tenzij de route te veel punten heeft. Pas de route dan aan in uw routeprogramma en upload het bestand opnieuw.')
            ->success()
            ->send();
    }
}
