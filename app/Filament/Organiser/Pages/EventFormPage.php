<?php

declare(strict_types=1);

namespace App\Filament\Organiser\Pages;

use App\Enums\MunicipalityFormQuestionType;
use App\EventForm\Components\AddressNL;
use App\EventForm\Components\VerticalWizard;
use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftGeometryStore;
use App\EventForm\Persistence\DraftStore;
use App\EventForm\Schema\EventFormSchema;
use App\EventForm\Services\ServiceFetcher;
use App\EventForm\State\FormDerivedState;
use App\EventForm\State\FormState;
use App\EventForm\Submit\ResolveZaaktype;
use App\EventForm\Submit\SubmitEventForm;
use App\EventForm\Support\ExtraQuestions;
use App\EventForm\Support\LocationKinds;
use App\EventForm\Support\Tussenstops;
use App\Exceptions\GemeenteLocatieMismatchException;
use App\Filament\Organiser\Resources\Zaken\ZaakResource;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Users\OrganiserUser;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;

/**
 * Volledige Filament-variant van het evenementformulier. State-derivatie
 * loopt via pure-functionele klasses (FormDerivedState,
 * FormFieldVisibility, FormStepApplicability, FormSystemDerivedState);
 * service-calls (BAG-lookup, gemeente-fetch, evenementen-overlap) gaan
 * direct via ServiceFetcher in `updated()`. De oude RulesEngine met 144
 * JsonLogic-rules is verwijderd.
 */
class EventFormPage extends Page implements HasForms
{
    use InteractsWithForms;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * Livewire kan alleen primitives/arrays over de wire serializeren, dus
     * houden we een snapshot bij als array. `$state` (niet Livewire-synced)
     * wordt per request vanuit deze snapshot gehydrateerd.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $stateSnapshot = [];

    /** Unix timestamp van de laatste draft-save. Gebruikt voor throttling. */
    #[Locked]
    public int $lastDraftSaveAt = 0;

    /**
     * Idempotency-guard: zodra een submit-poging start, gaat deze op true.
     * Een tweede submit-call binnen dezelfde Livewire-component-lifetime
     * doet dan niets en voorkomt dat een zaak twee keer wordt aangemaakt
     * als de gebruiker dubbelklikt of een tab refresht tijdens submit.
     * Filament's button heeft `wire:loading.attr=disabled` ingebakken,
     * maar dat dekt alleen de "browser-knop is even bevroren"-flow —
     * niet bv. een netwerkglitch waardoor twee POSTs binnenkomen.
     */
    #[Locked]
    public bool $submitting = false;

    /** Id van het actieve concept (route-param `{draft}`). */
    #[Locked]
    public ?int $draftId = null;

    /**
     * Pure UUID (zonder `form.`-prefix) van de stap waar de gebruiker
     * is. Server-side bijgehouden via updateCurrentStep() omdat
     * `request()->query('step')` tijdens Livewire-roundtrips naar
     * `/livewire/update` wijst en de browser-query-string daar ontbreekt.
     */
    #[Locked]
    public ?string $currentStepKey = null;

    /** Weergavetekst van de laatste autosave, voor de indicator in de wizard. */
    public ?string $lastSavedLabel = null;

    /**
     * Set once the draft of this page was submitted or removed in the current
     * request, so the last response stores no geometry for it any more.
     */
    private bool $draftRemoved = false;

    protected FormState $state;

    public function state(): FormState
    {
        return $this->state;
    }

    protected static ?string $slug = 'aanvraag/{draft}';

    /**
     * Bereikbaar via het concepten-overzicht (EventFormDraftsPage), niet
     * via de navigatie — de route heeft immers een draft-id nodig.
     */
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.organiser.pages.event-form-page';

    /**
     * De default route-naam zou `aanvraag.{draft}` worden (slug met `/`
     * vervangen door `.`); dit geeft een nette, stabiele naam.
     */
    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'aanvraag.formulier';
    }

    public function mount(int|string $draft): void
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        /** @var Organisation $tenant */
        $tenant = Filament::getTenant();

        $draftModel = app(DraftStore::class)->findFor($user, $tenant, $draft);
        if (! $draftModel instanceof Draft) {
            // 404 i.p.v. 403: lekt niet of een concept van iemand anders bestaat.
            abort(404);
        }

        $this->draftId = $draftModel->id;
        $this->currentStepKey = $draftModel->current_step_key;

        $this->state = FormState::fromSnapshot($draftModel->state ?? []);
        $this->state->setSystem('authUser', $user);
        $this->state->setSystem('authOrganisation', $tenant);

        $this->notifyResumedDraft($draftModel);

        $this->state->setVariable('alleGemeenteNamen', Municipality::orderBy('name')->pluck('name')->implode(', '));

        app(ServiceFetcher::class)->fetch('eventloketSession', $this->state);

        // Sessie-prefill: als de organisator nog geen draft heeft, vullen
        // we user/organisation-velden met wat we uit `eventloketSession`
        // weten. Vervangt de OF-rules `RuleF56a54dd`, `AlsBoolEn`,
        // `AlsBoolEnIsN` etc. die dit elke roundtrip deden — wij doen 't
        // één keer bij mount zodat user-edits niet overschreven worden.
        $this->applySessionPrefill();

        // Een gehydrateerde draft kan al een ingevulde locatie hebben
        // (gebruiker keert terug naar een halve aanvraag). In dat geval
        // moeten we `inGemeentenResponse`, `gemeenteVariabelen` en
        // `evenementenInDeGemeente` proactief fetchen — anders blijven
        // labels als "Is het aantal aanwezigen minder dan {{ aanwezigen }}
        // personen?" leeg tot de gebruiker een veld aanraakt.
        $this->refreshFetchesFromExistingState();

        $this->stateSnapshot = $this->serializableSnapshot($this->state);
        $this->form->fill($this->withoutServerOwnedState($this->state->fields()));

        // Filament's $form->fill() filtert complex value-objects soms weg
        // wanneer een veld z'n schema niet rendert (bv. de Locatie-stap is
        // nog niet actief op het moment van fill). Voor onze Map::make()-
        // velden willen we wél dat de polygon-/lijn-state direct in
        // $this->data zit — anders gaat een page-reload na enkel tekenen
        // (zonder Volgende-klik) verloren. Herstel hand-handig.
        $values = $this->state->fields();
        foreach (['locatieSOpKaart', 'routesOpKaart', 'adresVanDeGebouwEn'] as $mapKey) {
            if (array_key_exists($mapKey, $values) && ! empty($values[$mapKey]) && empty($this->data[$mapKey])) {
                // Alleen overschrijven als form->fill() het veld niet heeft gevuld.
                // Als form->fill() wel heeft verwerkt, heeft afterStateHydrated al
                // UUID-string-keys toegewezen. Overschrijven met snapshot-data (die
                // integer-keys kan hebben) breekt Filament's getChildSchema()-lookup:
                // filled(0) === false, waardoor getChildSchema(0) null retourneert.
                $this->data[$mapKey] = $values[$mapKey];
            }
        }

        $this->hydrateAanvullendeVragenState();
    }

    /**
     * Maak de stille autosave expliciet wanneer de gebruiker een eerder
     * gevuld concept opent: een notificatie met naam + laatste
     * bewerkingsmoment, en een initiële waarde voor de autosave-
     * indicator. Een vers (leeg) concept krijgt geen melding.
     *
     * When the user arrives through "Nieuwe aanvraag met deze gegevens"
     * (`?bron=hergebruik`, set by EventFormDraftsPage), the concept is filled
     * but brand new, so the notification names the reuse of an earlier
     * aanvraag instead of saying "concept resumed".
     *
     * `?bron=route-grensgemeente` is that same reuse with a reason: the second
     * aanvraag for the other municipality of a route. That one stays until the
     * user dismisses it, because it explains why they are looking at this form
     * for the second time.
     */
    private function notifyResumedDraft(Draft $draft): void
    {
        $values = $draft->state['values'] ?? [];
        if (! is_array($values) || $values === []) {
            return;
        }

        $this->lastSavedLabel = $this->formatSavedAt($draft->updated_at ?? now());

        if (request()->query('bron') === EventFormDraftsPage::BRON_ROUTE_GRENSGEMEENTE) {
            Notification::make()
                ->info()
                ->title('Tweede aanvraag voor de andere gemeente')
                ->body('Uw route start en eindigt in verschillende gemeenten, en beide moeten uw evenement beoordelen. Dit formulier is de tweede aanvraag: uw antwoorden zijn overgenomen en de juiste gemeente is al gekozen. U vult alleen opnieuw in wat per gemeente verschilt, zoals de locatiegegevens, de vragen van deze gemeente en de risicoscan.')
                ->persistent()
                ->send();

            // The attachments of the earlier aanvraag are copied for this one
            // as for any reuse, so a file that could not be copied is named
            // here as well.
            $this->notifyAttachmentsNotCopied($draft);

            return;
        }

        if (request()->query('bron') === 'hergebruik') {
            Notification::make()
                ->info()
                ->title('Eerdere aanvraag hergebruikt')
                ->body('Dit formulier is vooraf ingevuld met de gegevens van uw eerdere aanvraag. Controleer alle stappen en pas aan waar nodig. Uw antwoorden worden automatisch opgeslagen als nieuw concept.')
                ->send();

            $this->notifyAttachmentsNotCopied($draft);

            return;
        }

        Notification::make()
            ->info()
            ->title('Concept hervat')
            ->body(sprintf(
                'U gaat verder met uw concept "%s", laatst bewerkt op %s. Uw antwoorden worden automatisch opgeslagen.',
                $draft->display_name,
                $draft->updated_at?->format('d-m-Y \o\m H:i'),
            ))
            ->send();
    }

    /**
     * The session key under which the drafts page leaves the names of the
     * attachments it could not copy from the earlier aanvraag.
     */
    public static function attachmentsNotCopiedSessionKey(Draft $draft): string
    {
        return "event_form.attachments_not_copied.{$draft->getKey()}";
    }

    /**
     * Name the attachments of the earlier aanvraag that could not be copied
     * into this concept, so the organiser knows to upload them again. Stays on
     * screen until dismissed; shown once.
     */
    private function notifyAttachmentsNotCopied(Draft $draft): void
    {
        $names = session()->pull(self::attachmentsNotCopiedSessionKey($draft));
        if (! is_array($names)) {
            return;
        }

        $names = array_values(array_filter($names, fn (mixed $name): bool => is_string($name) && $name !== ''));
        if ($names === []) {
            return;
        }

        $items = implode('', array_map(fn (string $name): string => '<li>'.e($name).'</li>', $names));

        Notification::make()
            ->warning()
            ->persistent()
            ->title(__('organiser/pages/event-form.attachments_not_copied.title'))
            // The body is rendered as sanitised html; the names are escaped.
            ->body('<p>'.e(__('organiser/pages/event-form.attachments_not_copied.body')).'</p>'
                .'<ul class="list-disc ps-5">'.$items.'</ul>')
            ->send();
    }

    /** Tijd voor de autosave-indicator: alleen tijdstip als 't vandaag is. */
    private function formatSavedAt(CarbonInterface $moment): string
    {
        return $moment->isToday() ? $moment->format('H:i') : $moment->format('d-m-Y H:i');
    }

    /**
     * Triggert de service-fetches op basis van wat al in de state staat
     * (uit draft of prefill). Idempotent: ServiceFetcher's interne
     * input-hash-cache zorgt dat een ongewijzigde input niets opnieuw
     * doet.
     */
    private function refreshFetchesFromExistingState(): void
    {
        $fetcher = app(ServiceFetcher::class);

        // Heeft de state al een locatie / route / adres ingetekend?
        // Dan opnieuw door BAG-lookup zodat `inGemeentenResponse`
        // beschikbaar is voor de afgeleiden.
        $heeftLocatieInput = ! empty($this->state->get('locatieSOpKaart'))
            || ! empty($this->state->get('routesOpKaart'))
            || ! empty($this->state->get('adresVanDeGebouwEn'));
        if ($heeftLocatieInput) {
            $fetcher->fetch('inGemeentenResponse', $this->state);
        }

        // Een geselecteerde gemeente betekent dat we
        // `gemeenteVariabelen` + `evenementenInDeGemeente` kunnen
        // fetchen. Werkt ook zonder eerdere BAG-lookup als de gemeente
        // al via prefill bekend is.
        if (! empty($this->state->get('evenementInGemeente.brk_identification'))) {
            $fetcher->fetch('gemeenteVariabelen', $this->state);
            $fetcher->fetch('evenementenInDeGemeente', $this->state);
        }
    }

    /**
     * Eenmalige kopie van eventloketSession-data naar user/organisation-
     * velden in de FormState. Alleen velden die nog leeg zijn worden
     * gevuld — daarmee respecteert de prefill een halverwege-ingevulde
     * draft (anders zou een refresh user-input overschrijven).
     */
    private function applySessionPrefill(): void
    {
        $copy = function (string $sessionPath, string $field): void {
            $existing = $this->state->get($field);
            if ($existing !== null && $existing !== '') {
                return; // user heeft 't al ingevuld of een rule eerder; niet overschrijven
            }
            $value = $this->state->get($sessionPath);
            if ($value === null || $value === '' || $value === 'None') {
                return;
            }
            $this->state->setVariable($field, $value);
        };

        // Een persoonlijke organisatie draagt de placeholder-naam "Mijn
        // omgeving". Die wordt niet meer voorgevuld, maar concepten van
        // vóór die wijziging hebben 'm nog in hun opgeslagen state staan.
        // De hele fieldset "Organisatie informatie" is verborgen zolang er
        // geen KvK-nummer is, dus de organisator kan hier zelf nooit iets
        // hebben ingevuld: wat er staat is altijd oude prefill.
        $organisation = $this->state->get('authOrganisation');
        if ($organisation instanceof Organisation && $organisation->isPersonal()) {
            $this->state->setVariable('watIsDeNaamVanUwOrganisatie', '');
        }

        // OF-rule RuleF56a54dd — user-velden uit session.
        $copy('eventloketSession.user_first_name', 'watIsUwVoornaam');
        $copy('eventloketSession.user_last_name', 'watIsUwAchternaam');
        $copy('eventloketSession.user_email', 'watIsUwEMailadres');
        $copy('eventloketSession.user_phone', 'watIsUwTelefoonnummer');
        $copy('eventloketSession.kvk', 'watIsHetKamerVanKoophandelNummerVanUwOrganisatie');

        // OF-rule AlsBoolEnIsNie — organisatie-naam.
        $copy('eventloketSession.organisation_name', 'watIsDeNaamVanUwOrganisatie');
        // OF-rule AlsBoolEnIsN — organisatie-email.
        $copy('eventloketSession.organisation_email', 'emailadresOrganisatie');
        // OF-rule AlsBoolEnIsN0f284f5c — organisatie-telefoon.
        $copy('eventloketSession.organisation_phone', 'telefoonnummerOrganisatie');

        // OF-rule AlsBoolEn — organisatie-adres uitgeplozen.
        $copy('eventloketSession.organisation_address.postcode', 'postcode1');
        $copy('eventloketSession.organisation_address.houseNumber', 'huisnummer1');
        $copy('eventloketSession.organisation_address.houseLetter', 'huisletter1');
        $copy('eventloketSession.organisation_address.houseNumberAddition', 'huisnummertoevoeging1');
        $copy('eventloketSession.organisation_address.streetName', 'straatnaam1');
        $copy('eventloketSession.organisation_address.city', 'plaatsnaam1');
    }

    public function hydrate(): void
    {
        // Large map geometries travel as references (see dehydrate()); put
        // them back first, so everything in this request sees the full route.
        $this->restoreMapGeometry();

        // Rehydrate $state op elke Livewire-roundtrip vanuit de snapshot zodat
        // updated() en submit() met de correcte state werken.
        $this->state = FormState::fromSnapshot($this->stateSnapshot);

        // Re-attach non-serializable systeem-waarden (user + tenant).
        if (Filament::auth()->check()) {
            /** @var User $user */
            $user = Filament::auth()->user();
            $this->state->setSystem('authUser', $user);
        }
        if ($tenant = Filament::getTenant()) {
            $this->state->setSystem('authOrganisation', $tenant);
        }
    }

    /**
     * Keep large map geometries out of the snapshot that goes to the browser.
     *
     * Livewire sends the public properties to the browser and back on every
     * request, and the answers live there twice (`$data` and
     * `$stateSnapshot`). A route read from a GPX file can have tens of
     * thousands of positions, which takes every request past the size
     * Livewire accepts. Each feature above the vertex cap of the map is
     * stored with the draft and replaced by a reference; hydrate() puts it
     * back. Livewire calls this after the methods and the render of the
     * request, so nothing on the server works with the references.
     */
    public function dehydrate(): void
    {
        if ($this->draftId === null) {
            return;
        }

        $store = app(DraftGeometryStore::class);
        $persist = ! $this->draftRemoved;

        $this->data = $store->toWire($this->data ?? [], $this->draftId, $persist);

        if (is_array($this->stateSnapshot['values'] ?? null)) {
            $this->stateSnapshot['values'] = $store->toWire($this->stateSnapshot['values'], $this->draftId, $persist);
        }
    }

    /**
     * The geometry behind a reference in the map state, for the map to draw.
     *
     * Runs on this page so it has the same login, tenant and draft scope as
     * the form itself: only a geometry stored for the draft of this page and
     * owned by the user is ever returned. Anything else gives null.
     *
     * @return array<string, mixed>|null
     */
    #[Renderless]
    public function loadMapGeometry(string $ref): ?array
    {
        $draft = $this->activeDraft();
        if ($draft === null) {
            return null;
        }

        return app(DraftGeometryStore::class)->load($draft->id, $ref);
    }

    /**
     * Replace the references to large map geometries in `$data` and the
     * state snapshot by the stored geometry. `$data` comes from the browser,
     * so a reference that does not belong to this draft drops its feature.
     */
    private function restoreMapGeometry(): void
    {
        if ($this->draftId === null) {
            return;
        }

        $store = app(DraftGeometryStore::class);

        $this->data = $store->fromWire($this->data ?? [], $this->draftId);

        if (is_array($this->stateSnapshot['values'] ?? null)) {
            $this->stateSnapshot['values'] = $store->fromWire($this->stateSnapshot['values'], $this->draftId);
        }
    }

    /**
     * Merge formulier-data terug in de state, zonder de state-keys die de
     * server bezit. Elke absorb-aanroep gaat hier doorheen.
     *
     * @param  array<string, mixed>  $data
     */
    private function absorbFormData(array $data): void
    {
        $this->state->absorbFields($this->withoutServerOwnedState($data));
    }

    /**
     * Haalt de door de server berekende state-keys uit een array die van (of
     * via) de client komt: de service-responses van {@see ServiceFetcher} en
     * de afgeleide variabelen van {@see FormDerivedState}.
     *
     * Beide groepen worden berekend uit de ingevulde velden, maar leven in
     * dezelfde values-bag als die velden. Daardoor belandden ze via
     * `$form->fill()` ook in Livewire's `$data`, waar niets ze nog bijwerkt:
     * `$data` houdt de waarde van het moment dat de pagina werd geopend. Een
     * absorb van `$data` (of van `getStateSnapshot()`, dat `$data` teruggeeft)
     * zette de verse locatiecheck daarmee terug naar de oude — bij indienen
     * kwam de aanvraag dan in de gemeente van die oude check terecht, ongeacht
     * de keuze van de organisator. Zichtbaar bij een gekopieerde aanvraag (die
     * begint met de check van de bron-aanvraag) en bij een hervat concept
     * waarvan de locatie daarna wijzigt.
     *
     * Meteen ook een integriteitsgrens: `$data` komt van de client, dus zonder
     * deze filter kan een aangepaste `inGemeentenResponse` de aanvraag naar een
     * willekeurige gemeente sturen — inclusief langs de controle in
     * {@see ResolveZaaktype}, die tegen diezelfde response vergelijkt.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutServerOwnedState(array $data): array
    {
        return array_diff_key(
            $data,
            array_flip(ServiceFetcher::FETCHED_VARIABLES),
            FormDerivedState::COMPUTED_KEYS,
            [Tussenstops::BEPAALD_VARIABLE => true],
        );
    }

    /**
     * Verwijder niet-serialiseerbare waarden (Eloquent-modellen) uit de
     * snapshot die via de wire gaat.
     *
     * @return array<string, mixed>
     */
    private function serializableSnapshot(FormState $state): array
    {
        $snap = $state->toSnapshot();
        foreach (['authUser', 'authOrganisation'] as $k) {
            unset($snap['system'][$k]);
        }

        return $snap;
    }

    public function form(Schema $form): Schema
    {
        /** @var Organisation|null $organisation */
        $organisation = Filament::getTenant();

        return $form
            ->schema([
                VerticalWizard::make(EventFormSchema::steps($organisation, $this->hasAanvullendeVragen()))
                    ->stepApplicability(fn (string $stepKey): bool => $this->state->isStepApplicable($stepKey))
                    // Resume bij terugkeer: als de organisator weg is geweest
                    // (bv. naar Dashboard) en geen `?step=`-query-param meer
                    // heeft, opent de wizard op de step waar 'ie gebleven
                    // was via de in mount() geladen `currentStepKey`.
                    // Filament's eigen `getStartStep()` checkt eerst de
                    // query-param; alleen wanneer die afwezig is wordt deze
                    // closure geëvalueerd.
                    ->startOnStep(fn (): int => $this->resolveStartStep())
                    ->submitAction(
                        Action::make('submit')
                            ->label('Aanvraag indienen')
                            // UI-niveau guard: knop blijft uitgeschakeld zodra
                            // submit() is gestart, óók nadat de Livewire-
                            // roundtrip klaar is en vóór de redirect heeft
                            // plaatsgevonden. Filament's eigen
                            // wire:loading.attr=disabled dekt alleen het
                            // request-in-flight-moment; daarna zou de knop
                            // weer klikbaar zijn voordat de pagina
                            // doorlinkt naar de zojuist aangemaakte zaak.
                            ->disabled(fn () => $this->submitting)
                            ->action('submit'),
                    ),
            ])
            ->statePath('data');
    }

    public function updated(string $propertyName): void
    {
        if (! str_starts_with($propertyName, 'data')) {
            return;
        }

        // A map writes its state back with the references it received, so
        // resolve those before anything reads the update. Livewire calls this
        // hook before the afterStateUpdated hooks of the schema.
        if ($this->draftId !== null) {
            $this->data = app(DraftGeometryStore::class)->fromWire($this->data ?? [], $this->draftId);
        }

        $this->runAddressLookupForObjectUpdate($propertyName);

        $this->absorbFormData($this->data ?? []);

        // Service-fetches die voorheen door fetch-rules in de RulesEngine
        // werden afgevuurd, staan nu hier direct. Per veld dat verandert
        // bepalen we welke fetches aan-kunnen — ServiceFetcher cachet
        // intern op input-hash, dus dezelfde state → geen werk.
        $this->triggerFetchesFor($propertyName);

        // Na de fetches, want die kunnen een nieuwe vragenlijst opleveren —
        // en na absorb, want een gewijzigd antwoord kan het aanvraagpad
        // omzetten en daarmee andere vragen van toepassing maken.
        $this->hydrateAanvullendeVragenState();

        $this->stateSnapshot = $this->serializableSnapshot($this->state);

        // Map state is always saved right away: a drawing cannot wait for
        // the throttle window, and a reload, Previous or Next typically
        // follows within it. The throttle exists for typed input, which
        // sends an update per keystroke; a map sends one update per finished
        // action (placing, erasing or moving a shape).
        $isMapUpdate = str_contains($propertyName, 'locatieSOpKaart')
            || str_contains($propertyName, 'routesOpKaart')
            || $this->isMapStatePath($propertyName);

        $now = time();
        if (! $isMapUpdate && $now - $this->lastDraftSaveAt < 10) {
            return;
        }
        $this->persistDraft();
        $this->lastDraftSaveAt = $now;
    }

    /**
     * Runs the address auto-fill when an edit to an address arrives as an
     * update of the whole address object rather than of one of its fields
     * (see `AddressNL::lookupFieldPathForObjectUpdate()`). The update is
     * handed to the schema as an update of the changed lookup field, so the
     * field's own `afterStateUpdated` callback runs as it would for a
     * per-field update.
     */
    private function runAddressLookupForObjectUpdate(string $propertyName): void
    {
        foreach ($this->getCachedSchemas() as $schema) {
            $lookupFieldPath = AddressNL::lookupFieldPathForObjectUpdate(
                $schema,
                $propertyName,
                $this->getOldSchemaState($propertyName),
                data_get($this, $propertyName),
            );

            if ($lookupFieldPath !== null) {
                $schema->callAfterStateUpdated($lookupFieldPath);
            }
        }
    }

    /**
     * Persisteer de huidige draft direct, los van de updated()-throttle.
     * Aangeroepen vanuit JS (Volgende-knop in de vertical-wizard) om te
     * garanderen dat de meest recente kaart-tekening en andere deferred-
     * gesynchroniseerde velden in de DB staan vóór de step-change.
     */
    public function saveDraftNow(): void
    {
        $this->absorbFormData($this->data ?? []);
        $this->hydrateAanvullendeVragenState();
        $this->stateSnapshot = $this->serializableSnapshot($this->state);
        $this->persistDraft();
        $this->lastDraftSaveAt = time();
    }

    /**
     * Run the reactive location check again after the route geometry changed
     * outside the usual field update.
     *
     * Livewire calls `updated()` before Filament calls the `afterStateUpdated`
     * hooks of the schema, so a hook that writes a geometry into a map field
     * arrives after the fetches for this round trip have already run against
     * the previous state. The location step's GPX import calls this to bring
     * the municipality check, the derived state and the stored draft back in
     * line with what the map now holds.
     */
    public function refreshLocationCheck(): void
    {
        $this->absorbFormData($this->data ?? []);
        $this->triggerFetchesFor('data.'.LocationKinds::FIELD_BY_KIND[LocationKinds::ROUTE]);
        $this->hydrateAanvullendeVragenState();
        $this->stateSnapshot = $this->serializableSnapshot($this->state);

        // Map state is never deferred: a route cannot wait for the throttle
        // window, and Next typically follows within it.
        $this->persistDraft();
        $this->lastDraftSaveAt = time();
    }

    private function persistDraft(): void
    {
        $draft = $this->activeDraft();
        if ($draft === null) {
            // Concept in een andere tab verwijderd: stil overslaan, de
            // gebruiker krijgt bij z'n volgende page-load een 404.
            return;
        }

        app(DraftStore::class)->save($draft, $this->state, $this->currentStepKey);

        $this->lastSavedLabel = $this->formatSavedAt(now());
        $this->dispatch('event-form-draft-saved', time: $this->lastSavedLabel);
    }

    /**
     * Het actieve concept, ownership-scoped opgehaald zodat een
     * gemanipuleerd draftId nooit andermans concept raakt.
     */
    private function activeDraft(): ?Draft
    {
        $user = $this->state->get('authUser');
        $org = $this->state->get('authOrganisation');
        if (! ($user instanceof User) || ! ($org instanceof Organisation) || $this->draftId === null) {
            return null;
        }

        return app(DraftStore::class)->findFor($user, $org, $this->draftId);
    }

    /**
     * Door de wizard-JS aangeroepen bij elke stap-wissel (Volgende,
     * Vorige én sidebar-kliks). Houdt de huidige stap server-side bij
     * en persisteert 'm zodat hervatten op de juiste stap opent.
     */
    public function updateCurrentStep(string $stepKey): void
    {
        $clean = str_starts_with($stepKey, 'form.') ? substr($stepKey, 5) : $stepKey;
        if (! in_array($clean, EventFormSchema::stepUuidsInOrder(), true)) {
            return; // onbekende key uit een gemanipuleerde call negeren
        }

        $this->currentStepKey = $clean;

        $draft = $this->activeDraft();
        if ($draft !== null) {
            app(DraftStore::class)->saveStep($draft, $clean);
        }
    }

    /**
     * 1-based positie van de step waar de wizard moet openen. Wordt
     * door Filament's `Wizard::getStartStep()` aangeroepen wanneer
     * 'r geen `?step=`-query-param in de URL staat — dat is precies
     * de "resume bij terugkeer"-case waarvoor we hier de in mount()
     * geladen `currentStepKey` uit het concept pakken.
     *
     * Defaultet naar 1 (Contactgegevens) bij geen bewaarde / onbekende
     * step-key zodat een verse organisator gewoon vanaf het begin
     * start.
     */
    private function resolveStartStep(): int
    {
        $key = $this->currentStepKey;
        if ($key === null || $key === '') {
            return 1;
        }
        // De draft slaat de pure UUID op; defensieve strip voor het
        // geval een legacy-draft de `form.`-prefix nog meeschrijft.
        $cleanKey = str_starts_with($key, 'form.') ? substr($key, 5) : $key;

        // Dezelfde conditie als in form(): laat de wizard de stap
        // "Aanvullende vragen" weg en deze lijst niet, dan liggen alle
        // posities daarna er één naast en opent het concept op de
        // verkeerde stap.
        foreach (EventFormSchema::stepUuidsInOrder($this->hasAanvullendeVragen()) as $index => $uuid) {
            if ($uuid === $cleanKey) {
                return $index + 1;
            }
        }

        return 1;
    }

    /**
     * Of de stap "Aanvullende vragen" in de wizard hoort: alleen wanneer de
     * gemeente minstens één actieve vraag heeft die op het huidige
     * aanvraagpad van toepassing is.
     */
    private function hasAanvullendeVragen(): bool
    {
        return ExtraQuestions::hasAny($this->state);
    }

    /**
     * Vuur de juiste ServiceFetcher::fetch()-calls af op basis van welk
     * veld zojuist veranderde. Vervangt de fetch-rules die voorheen
     * dezelfde mapping in de RulesEngine deden (`AlsBool47620576`,
     * `AlsBoolEnBoolEnBoolEvenementingemeenteBrkIdentificat`,
     * `AlsBoolEnIsNietGelijkAanNone*`). De ServiceFetcher cachet intern
     * op een input-hash, dus over-fetchen kost geen extra werk.
     */
    /**
     * Geef elke aanvullende meerkeuzevraag een lege array als er nog geen
     * antwoord is.
     *
     * De stap bouwt z'n componenten uit de state, dus een CheckboxList kan
     * pas halverwege het invullen ontstaan — en dan heeft `$form->fill()`
     * z'n sleutel in `$this->data` nooit aangemaakt. Livewire ziet dan `null`
     * in plaats van een array en bindt de hele groep als één boolean: één
     * optie aanvinken zet ze allemaal aan, en de samenvatting toont `1`
     * (de boolean als string) in plaats van de gekozen opties.
     *
     * Dit draait bewust bij élke roundtrip en niet alleen na een
     * gemeente-fetch. De set toepasselijke vragen hangt namelijk óók van het
     * aanvraagpad af: een vraag die alleen bij een vooraankondiging hoort,
     * ontstaat pas zodra de organisator dat pad kiest — lang nadat de
     * gemeente bekend werd.
     *
     * Radio en Textarea hebben dit probleem niet; die werken gewoon met `null`.
     */
    private function hydrateAanvullendeVragenState(): void
    {
        foreach (ExtraQuestions::forState($this->state) as $question) {
            if (($question['type'] ?? null) !== MunicipalityFormQuestionType::Checkboxes->value) {
                continue;
            }

            $key = ExtraQuestions::fieldKey($question);

            if (is_array($this->data[$key] ?? null)) {
                continue;
            }

            $this->data[$key] = [];
            $this->state->setField($key, []);
        }
    }

    private function triggerFetchesFor(string $propertyName): void
    {
        $field = $this->fieldKeyFromProperty($propertyName);
        if ($field === null) {
            return;
        }

        $fetcher = app(ServiceFetcher::class);

        // userSelectGemeente bepaalt via FormDerivedState welke gemeente
        // er gekozen is, dus z'n update triggert dezelfde fetches als
        // een directe wijziging op evenementInGemeente.brk_identification.
        if (in_array($field, ['userSelectGemeente', 'evenementInGemeente'], true)) {
            $fetcher->fetch('gemeenteVariabelen', $this->state);
        }

        if (in_array($field, ['EvenementStart', 'EvenementEind', 'userSelectGemeente', 'evenementInGemeente'], true)) {
            $fetcher->fetch('evenementenInDeGemeente', $this->state);
        }

        // `waarVindtHetEvenementPlaats` belongs in this list even though it
        // holds no location itself: unticking a kind removes its address,
        // area or route from the check (see `LocationKinds`), and nothing
        // else changes at that moment. Without it, the municipality of the
        // kind just dropped stays in the choice list until the organiser
        // happens to touch a location field again.
        if (in_array($field, [LocationKinds::QUESTION, 'locatieSOpKaart', 'routesOpKaart', 'adresVanDeGebouwEn'], true)) {
            // Reactieve check tijdens het typen/tekenen: adressen tellen alleen
            // mee als hun gemeente al uit de auto-fill bekend is, zodat deze
            // synchrone call nooit een trage PDOK-lookup voor een adres doet.
            // De autoritatieve, volledige check draait op de gate (Volgende) in
            // `runLocationGate()`. Kaart-items (vlak/lijn) worden hier gewoon
            // reactief gedetecteerd — die hebben de invoer-race niet.
            $fetcher->fetch('inGemeentenResponse', $this->state, authoritativeAddresses: false);
            $this->resetStaleGemeenteKeuze();

            // Na een succesvolle BAG-lookup kan FormDerivedState een
            // gemeente afleiden (1 gemeente gevonden, of een eerder
            // gekozen userSelectGemeente). Trigger ook de afhankelijke
            // fetches — die zelfs zonder Livewire-update voor de afgeleide
            // `evenementInGemeente` moeten draaien anders blijven labels
            // als "Is het aantal aanwezigen minder dan {{ aanwezigen }}
            // personen?" leeg. ServiceFetcher cachet op input-hash, dus
            // een herhaalde no-op fetch is goedkoop.
            $fetcher->fetch('gemeenteVariabelen', $this->state);
            $fetcher->fetch('evenementenInDeGemeente', $this->state);
        }
    }

    /**
     * Autoritatieve gemeentebepaling op de gate (Volgende in de locatiestap).
     * Draait de volledige location-check over alle huidige inputs (adressen,
     * vlakken én lijnen), inclusief de PDOK-fallback voor handmatig ingevoerde
     * adressen zonder bekende gemeente, en werkt de dependent-fetches en de
     * state-snapshot bij zodat de afgeleide `evenementInGemeente` en de
     * zichtbaarheidsregels (keuze-radio, bevestigingstekst) direct kloppen.
     *
     * De locatiestap (`LocatieVanHetEvenement2Step::afterValidation`) roept dit
     * aan en beslist daarna op basis van `evenementInGemeente` of de gebruiker
     * verder mag.
     */
    public function runLocationGate(): void
    {
        $this->absorbFormData($this->data ?? []);

        $fetcher = app(ServiceFetcher::class);
        $fetcher->fetch('inGemeentenResponse', $this->state);
        $this->resetStaleGemeenteKeuze();
        $fetcher->fetch('gemeenteVariabelen', $this->state);
        $fetcher->fetch('evenementenInDeGemeente', $this->state);

        $this->hydrateAanvullendeVragenState();

        $this->stateSnapshot = $this->serializableSnapshot($this->state);
    }

    /**
     * Cleart `userSelectGemeente` wanneer de zojuist berekende gemeente-
     * intersectie de eerdere keuze van de organisator ongeldig maakt: de
     * gekozen gemeente zit niet langer tussen de gevonden gemeenten. Dat
     * gebeurt wanneer de organisator z'n route of locatie zo verlegt dat
     * die gemeente er niet meer bij is, en bij "Nieuwe aanvraag met deze
     * gegevens" waarbij de keuze van de bron-aanvraag nog in de state stond.
     * Zonder deze reset zou een stale brk_identification de
     * `evenementInGemeente`-derivation blijven aansturen; die levert dan
     * `null` op en de gate blokkeert met de misleidende melding "Gemeente
     * niet bepaald" i.p.v. om een nieuwe keuze te vragen.
     *
     * Bewust idempotent: een keuze die nog in de gevonden set zit blijft
     * staan, hoe vaak deze check ook draait. De gate (`runLocationGate()`)
     * roept 'm aan bij élke Volgende-klik, dus een niet-idempotente reset
     * betekent een oneindige lus tussen "keuze gewist" en "kies een
     * gemeente".
     *
     * Wijkt bewust af van OF-rule `be547255-4a1b-4f37-96e8-919d5351e7a5`
     * (AlsIsGelijkAanTrueEnReductieVanEvenemen), die wiste zodra een route
     * in dezelfde gemeente start en eindigt terwijl 'ie door ≥2 gemeenten
     * gaat. Die regel heeft in OF nooit gevuurd: z'n trigger vergeleek
     * `inGemeentenResponse.line.start_end_equal` (bool) met de string
     * `"True"` en eiste daarnaast `userSelectGemeente11`, een veld dat in
     * de hele OF-export niet als component of variabele bestaat. Letterlijk
     * overnemen maakte er live logica van die precies de meest voorkomende
     * routevorm (rondje dat net over een gemeentegrens komt) onindienbaar
     * maakte.
     */
    private function resetStaleGemeenteKeuze(): void
    {
        $pick = $this->state->get('userSelectGemeente');
        if (! is_string($pick) || $pick === '') {
            return;
        }

        // `gemeenten` is `inGemeentenResponse.all.object`: de gevonden
        // gemeenten gekeyed op brk_identification, exact de optie-keys van
        // de keuze-radio.
        $gemeenten = $this->state->get('gemeenten');
        if (! is_array($gemeenten) || $gemeenten === []) {
            // Nog geen (geslaagde) location-check, dus niets om de keuze
            // tegen af te zetten. Laten staan; de gate blokkeert alsnog
            // wanneer er geen gemeente bepaald kan worden.
            return;
        }

        if (array_key_exists($pick, $gemeenten)) {
            return; // keuze is nog steeds geldig
        }

        $this->state->setVariable('userSelectGemeente', '');
        if (is_array($this->data)) {
            $this->data['userSelectGemeente'] = '';
        }
    }

    /**
     * Whether a Livewire property path points into the state of a map field,
     * at any depth (a point map sits inside a Repeater item, and Livewire
     * sends a changed map as updates of its nested keys). A map field's state
     * is the only form state that carries a `geojson` member, so this walks
     * the already loaded data along the path and needs no schema lookup.
     */
    private function isMapStatePath(string $propertyName): bool
    {
        if (! str_starts_with($propertyName, 'data.')) {
            return false;
        }

        $node = $this->data;
        foreach (explode('.', substr($propertyName, 5)) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return false;
            }
            $node = $node[$segment];
            if (is_array($node) && isset($node['geojson']) && is_array($node['geojson'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pak de root-veldnaam uit een Livewire-property-pad. Voor
     * `data.locatieSOpKaart.0.naamVanDeLocatieKaart` is dat
     * `locatieSOpKaart`. Geeft null wanneer de input geen `data.`-prefix
     * heeft of geen segment erachter.
     */
    private function fieldKeyFromProperty(string $propertyName): ?string
    {
        if (! str_starts_with($propertyName, 'data.')) {
            return null;
        }
        $rest = substr($propertyName, 5);
        $dot = strpos($rest, '.');

        return $dot === false ? $rest : substr($rest, 0, $dot);
    }

    public function submit(): void
    {
        // Idempotency-guard: een tweede submit-aanroep binnen dezelfde
        // component-lifetime is altijd een dubbele-klik of race, nooit
        // een legitieme actie — een succesvolle submit redirect immers
        // direct weg van deze pagina.
        if ($this->submitting) {
            return;
        }

        // Server-side hervalidatie vóór verwerking. De wizard valideert
        // stap-voor-stap bij navigatie, maar een directe Livewire-aanroep
        // van submit() kan die stappen omzeilen.
        // Alleen applicabele stappen worden gevalideerd: niet-applicabele
        // stappen (bijv. vergunning-stappen in een melding-flow) hebben
        // lege verplichte velden die een geldige indiening zouden blokkeren.
        // Bewust VOOR $this->submitting = true: bij een validatiefout
        // mag de knop niet permanent uitgeschakeld blijven.
        $this->validateApplicableSteps();

        $this->submitting = true;

        // `getStateSnapshot()` roept intern NIET `callBeforeStateDehydrated()`
        // aan (in tegenstelling tot `getState()`). Daardoor wordt de
        // `beforeStateDehydrated`-hook van BaseFileUpload — die
        // `saveUploadedFiles()` aanroept — overgeslagen. Zonder die call
        // blijven TemporaryUploadedFile-objecten in `livewire-tmp/` staan
        // en worden ze nooit naar de definitieve opslag verplaatst.
        //
        // Oplossing: roep eerst `callBeforeStateDehydrated()` expliciet aan.
        // Dat triggert `saveUploadedFiles()` voor elk FileUpload-veld, dat
        // op zijn beurt de bestanden verplaatst en `$this->data` bijwerkt
        // met de permanente schijfpaden via `rawState()`. Daarna leest
        // `getStateSnapshot()` de bijgewerkte `$this->data` en retourneert
        // de correcte paden.
        $dehydrationState = [];
        $this->form->callBeforeStateDehydrated($dehydrationState);
        $this->absorbFormData($this->form->getStateSnapshot());
        $this->pruneStateToVisible();

        $user = $this->state->get('authUser');
        $org = $this->state->get('authOrganisation');

        if (! $user instanceof OrganiserUser || ! $org instanceof Organisation) {
            $this->submitting = false;

            Notification::make()
                ->danger()
                ->title('Aanvraag niet ingediend')
                ->body('We konden uw gebruiker of organisatie niet terugvinden. Log opnieuw in en probeer het nog eens.')
                ->send();

            return;
        }

        try {
            $zaak = app(SubmitEventForm::class)->execute($this->state, $user, $org, $this->activeDraft());
        } catch (GemeenteLocatieMismatchException $e) {
            report($e);
            $this->submitting = false;

            // Opnieuw proberen lost dit nooit op: de gemeente in de state hoort
            // niet bij de opgegeven locatie. De generieke "probeer het opnieuw"
            // zou de organisator op een doodlopend pad zetten.
            Notification::make()
                ->danger()
                ->title('Aanvraag niet ingediend')
                ->body('De gemeente in uw aanvraag hoort niet bij de locatie die u heeft opgegeven. Ga terug naar de stap "Locatie", controleer het adres en bepaal de gemeente opnieuw.')
                ->persistent()
                ->send();

            return;
        } catch (\Throwable $e) {
            report($e);
            // Reset zodat de gebruiker kan retry'en nu de fout zichtbaar is —
            // anders zit hij vast op een doodlopend formulier.
            $this->submitting = false;

            Notification::make()
                ->danger()
                ->title('Aanvraag niet ingediend')
                ->body('Er is een fout opgetreden bij het indienen. Probeer het opnieuw of neem contact op met de beheerder.')
                ->persistent()
                ->send();

            return;
        }

        // The draft was removed with the submission.
        $this->draftRemoved = true;

        Notification::make()
            ->success()
            ->title('Aanvraag ingediend')
            ->body(sprintf('Uw aanvraag is aangemaakt met zaaknummer %s.', $zaak->public_id))
            ->send();

        $this->redirect(
            ZaakResource::getUrl('view', ['record' => $zaak]),
            navigate: true,
        );
    }

    /**
     * Valideer alle applicabele wizard-stappen. Stappen die op basis van
     * `FormState::isStepApplicable()` niet van toepassing zijn (bijv.
     * vergunning-stappen in een melding-flow) worden overgeslagen zodat lege
     * verplichte velden in die stappen een geldige indiening niet blokkeren.
     *
     * Werpt een `ValidationException` zodra een stap met fouten stuit; Livewire
     * vangt dat af en stuurt de fouten naar de client.
     */
    private function validateApplicableSteps(): void
    {
        $components = $this->form->getComponents(withHidden: true);
        $wizard = $components[0] ?? null;
        if ($wizard === null) {
            return;
        }

        foreach ($wizard->getChildSchema()->getComponents() as $step) {
            if (! $this->state->isStepApplicable(self::stepUuid($step))) {
                continue;
            }
            $step->getChildSchema()->validate();
        }
    }

    /**
     * Bring the state back in line with the answers the form is actually
     * collecting, so that everything built from it describes the application
     * the organiser is submitting.
     *
     * A field that was filled in and later became hidden keeps its value:
     * `absorbFields()` merges and never drops a key. The value is invisible in
     * the interface from that moment on, but it still reaches the outputs, so
     * an application can carry an answer that was withdrawn or that came along
     * with a copied application. Filament already leaves a hidden field out of
     * its own dehydration, so the visible set below is exactly what the
     * organiser sees; this only stops the merge from putting the stale value
     * back.
     *
     * Step applicability is a second layer, because it is not a Filament
     * concept: a step the answers make irrelevant is only dimmed in the step
     * list, its fields stay rendered and would therefore count as visible.
     *
     * Two boundaries are respected. Nested values (repeater rows and the like)
     * are not addressed here: the whole top-level value is replaced on absorb,
     * so Filament's own pruning of those already survives. And keys the server
     * owns are never dropped, for the same reason {@see absorbFormData} never
     * lets the client write them: they are computed, not answered.
     */
    private function pruneStateToVisible(): void
    {
        $this->state->forgetFields($this->stateKeysNotBeingAsked());
    }

    /**
     * The state as the form is currently asking for it: everything that has
     * been filled in, minus the answers to questions that are no longer being
     * put to the organiser.
     *
     * The components that show back what has been filled in read this instead
     * of the raw state. Without it they print a value the organiser can no
     * longer see or correct — the same stale value {@see pruneStateToVisible}
     * keeps out of the submitted application — so the overview and the
     * application would disagree about what was asked.
     *
     * The state itself is deliberately left untouched. Only submitting settles
     * what the answers are; until then a question that comes back has to show
     * what was typed before, and a stored draft keeps its own bag.
     */
    public function stateAsAsked(): FormState
    {
        $shown = FormState::fromSnapshot($this->state->toSnapshot());
        $shown->forgetFields($this->stateKeysNotBeingAsked());

        return $shown;
    }

    /**
     * The top-level state keys the wizard owns but is not currently asking
     * for: hidden fields, and fields of a step the answers do not apply to.
     *
     * @return list<string>
     */
    private function stateKeysNotBeingAsked(): array
    {
        $wizard = $this->form->getComponents(withHidden: true)[0] ?? null;
        if (! $wizard instanceof Component) {
            return [];
        }

        $wizardSchema = $wizard->getChildSchema();
        if ($wizardSchema === null) {
            return [];
        }

        /** @var array{owned: list<string>, answerable: list<string>} $keys */
        $keys = Component::withVisibilityCache(function () use ($wizardSchema): array {
            $owned = [];
            $answerable = [];

            foreach ($wizardSchema->getComponents(withHidden: true) as $step) {
                $stepSchema = $step->getChildSchema();
                if ($stepSchema === null) {
                    continue;
                }

                $owned = [...$owned, ...$this->fieldStateKeys($this->fieldsOf($stepSchema, withHidden: true))];

                if (! $this->state->isStepApplicable(self::stepUuid($step))) {
                    continue;
                }

                $answerable = [...$answerable, ...$this->fieldStateKeys($this->fieldsOf($stepSchema, withHidden: false))];
            }

            return ['owned' => $owned, 'answerable' => $answerable];
        });

        // A key can be owned by more than one step, so a field is only dropped
        // when no step offers it to the organiser at all.
        $forget = array_diff(
            $keys['owned'],
            $keys['answerable'],
            ServiceFetcher::FETCHED_VARIABLES,
            array_keys(FormDerivedState::COMPUTED_KEYS),
        );

        return array_values(array_unique($forget));
    }

    /**
     * The fields of a schema, optionally including the ones it is currently
     * hiding.
     *
     * Deliberately not `getFlatFields()`: that memoises its result per
     * visibility flag on the schema, and the schema outlives the moment the
     * answers change. The overviews ask for the visible set while the page
     * renders, submitting asks for it again after the last answer is in, and a
     * memoised set would hand the second caller the first caller's world. This
     * walk mirrors what Filament does but evaluates the visibility every time
     * it is asked.
     *
     * @return list<Field>
     */
    private function fieldsOf(Schema $schema, bool $withHidden): array
    {
        $fields = [];

        foreach ($schema->getComponents(withActions: false, withHidden: $withHidden) as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            if ($component instanceof Field) {
                $fields[] = $component;
            }

            foreach ($component->getChildSchemas($withHidden) as $childSchema) {
                $fields = [...$fields, ...$this->fieldsOf($childSchema, $withHidden)];
            }
        }

        return $fields;
    }

    /**
     * The top-level state keys the given fields write to.
     *
     * @param  list<Field>  $fields
     * @return list<string>
     */
    private function fieldStateKeys(array $fields): array
    {
        $prefix = $this->form->getStatePath();
        $prefix = filled($prefix) ? $prefix.'.' : '';

        $keys = [];

        foreach ($fields as $field) {
            $path = (string) $field->getStatePath();

            if ($prefix !== '') {
                if (! str_starts_with($path, $prefix)) {
                    continue;
                }

                $path = substr($path, strlen($prefix));
            }

            if ($path === '' || str_contains($path, '.')) {
                continue;
            }

            $keys[] = $path;
        }

        return $keys;
    }

    /**
     * Filament prefixes a step key with the name of the schema binding
     * ("form."); the applicability rules are keyed on the bare UUID. The same
     * strip lives in vertical-wizard.blade.php.
     */
    private static function stepUuid(Component $step): string
    {
        $key = (string) $step->getKey();

        return str_starts_with($key, 'form.') ? substr($key, 5) : $key;
    }

    public function getTitle(): string
    {
        return 'Nieuwe aanvraag';
    }

    public static function getNavigationLabel(): string
    {
        return __('Nieuwe aanvraag');
    }

    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    /**
     * Header-actions op de aanvraag-pagina. "Concept verwijderen" gooit
     * alleen het actieve concept weg en stuurt terug naar het concepten-
     * overzicht; opnieuw of parallel beginnen loopt via dat overzicht,
     * zodat een nieuwe aanvraag nooit een ander concept sloopt.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('conceptVerwijderen')
                ->label('Concept verwijderen')
                ->icon('heroicon-o-trash')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Concept verwijderen?')
                ->modalDescription('Hiermee verwijdert u dit concept en alle ingevulde gegevens. Dit kan niet ongedaan gemaakt worden.')
                ->modalSubmitActionLabel('Ja, verwijderen')
                ->action(function () {
                    $draft = $this->activeDraft();
                    if ($draft !== null) {
                        app(DraftStore::class)->delete($draft);
                        $this->draftRemoved = true;
                    }
                    // Volledige page-reload naar het overzicht zodat de
                    // gebruiker daar een schoon concept kan starten of een
                    // ander concept kan kiezen.
                    $this->redirect(EventFormDraftsPage::getUrl(['tenant' => Filament::getTenant()]), navigate: false);
                }),
        ];
    }
}
