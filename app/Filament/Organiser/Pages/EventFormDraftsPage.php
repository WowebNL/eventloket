<?php

declare(strict_types=1);

namespace App\Filament\Organiser\Pages;

use App\Enums\MunicipalityFormQuestionType;
use App\Enums\ZaaktypeRole;
use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftLimitReached;
use App\EventForm\Persistence\DraftStore;
use App\EventForm\Persistence\PrefillLoader;
use App\EventForm\Persistence\SourceZaakAttachmentCopier;
use App\EventForm\Schema\EventFormSchema;
use App\EventForm\Schema\Steps\Vragenboom2Step;
use App\EventForm\State\FormState;
use App\EventForm\Support\ExtraQuestions;
use App\EventForm\Support\RouteGrensgemeenteAanvraag;
use App\Models\MunicipalityFormQuestion;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Users\OrganiserUser;
use App\Models\Zaak;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Selection screen in front of the event form: shows the autosaved drafts
 * of the logged-in organiser, so they can continue where they left off,
 * discard a draft or start a new (parallel) aanvraag. Without drafts a fresh
 * draft is created right away and the user is sent on to the form, so they
 * never notice this screen.
 *
 * The `?prefill_from_zaak=` contract ("Nieuwe aanvraag met deze gegevens" on
 * a submitted zaak) lands here as well: the prefill goes into a new draft, so
 * existing drafts are never overwritten.
 */
class EventFormDraftsPage extends Page implements HasTable
{
    use InteractsWithTable;

    /**
     * Marker on the prefill url that asks for the route follow-up conversion
     * (issue #9). Without it a prefill is the plain "start from these data"
     * case, so the generic repeat action keeps doing what its tooltip says
     * even on a zaak where the follow-up is on offer. The marker only switches
     * the conversion on; whether it is allowed stays
     * {@see RouteGrensgemeenteAanvraag::isOfferedFor()}'s answer.
     */
    public const CONVERSIE_ROUTE_GRENSGEMEENTE = 'route-grensgemeente';

    /** Value of `?bron=` that makes the form explain that follow-up. */
    public const BRON_ROUTE_GRENSGEMEENTE = 'route-grensgemeente';

    protected static ?string $slug = 'aanvraag';

    protected static ?int $navigationSort = 1;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-plus';

    protected string $view = 'filament.organiser.pages.event-form-drafts-page';

    public function mount(): void
    {
        $user = $this->authUser();
        $tenant = $this->tenant();
        $store = app(DraftStore::class);

        $sourceZaakId = request()->query('prefill_from_zaak');

        $prefill = app(PrefillLoader::class)->load(
            $sourceZaakId,
            $user,
            $tenant,
        );

        if ($prefill instanceof FormState) {
            // Same ownership guard as PrefillLoader: never trust the raw
            // query param beyond the organisation of the current tenant.
            $sourceZaak = Zaak::query()
                ->where('id', $sourceZaakId)
                ->where('organisation_id', $tenant->id)
                ->first();

            // `hergebruik` is the plain "start from these data" case. A
            // conversion narrows that to a specific follow-up and tells the
            // form which one, so the organiser reads why this second form is
            // there instead of thinking the first one got copied by accident.
            $bron = 'hergebruik';

            // No conversion presets for a vooraankondiging that already
            // has a definitive aanvraag (the convert action is hidden
            // then, but the URL can be crafted); plain prefill still works.
            if ($sourceZaak?->isVooraankondiging() && $sourceZaak->opgevolgdDoor()->doesntExist()) {
                $this->applyVooraankondigingConversion($prefill, $sourceZaak);
            } elseif ($this->asksForRouteGrensgemeenteConversion() && $sourceZaak instanceof Zaak && RouteGrensgemeenteAanvraag::isOfferedFor($sourceZaak)) {
                $this->applyRouteGrensgemeenteConversion($prefill, $sourceZaak);
                $bron = self::BRON_ROUTE_GRENSGEMEENTE;
            }

            try {
                $draft = $store->create($user, $tenant, $prefill, sourceZaakId: $sourceZaak?->id);
            } catch (DraftLimitReached) {
                $this->notifyLimitReachedForHergebruik();

                return;
            }

            // Only for a concept made just now: create() hands back an existing
            // empty concept in some cases, and that one gets nothing copied.
            if ($draft->wasRecentlyCreated && $sourceZaak !== null && $user instanceof OrganiserUser) {
                $this->copyAttachmentsOfSourceZaak($draft, $prefill, $sourceZaak, $user, $tenant);
            }

            // `bron` tells the form which notification fits: the data of an
            // earlier aanvraag, or the second aanvraag for the other
            // municipality of a route, rather than the plain "Concept hervat"
            // one.
            $this->redirect(
                EventFormPage::getUrl(['draft' => $draft, 'bron' => $bron]),
                navigate: false,
            );

            return;
        }

        if ($store->listFor($user, $tenant)->isEmpty()) {
            // No drafts: skip the selection screen and start a fresh draft
            // right away. create() cannot hit the cap here.
            $draft = $store->create($user, $tenant, FormState::empty());
            $this->redirect(EventFormPage::getUrl(['draft' => $draft]), navigate: false);
        }
    }

    /**
     * Give the new concept its own copies of the source zaak's attachments, and
     * keep the names of the files that could not be copied for the form to
     * show (in the session, not in the url).
     */
    private function copyAttachmentsOfSourceZaak(Draft $draft, FormState $state, Zaak $sourceZaak, OrganiserUser $user, Organisation $tenant): void
    {
        $result = app(SourceZaakAttachmentCopier::class)->copy($sourceZaak, $user, $tenant);
        $missing = $result['missing'];

        if ($result['values'] !== []) {
            foreach ($result['values'] as $key => $value) {
                $state->setField($key, $value);
            }

            try {
                app(DraftStore::class)->save($draft, $state, $draft->current_step_key);
            } catch (Throwable $exception) {
                // The concept keeps the rest of the data; the copies it could
                // not store do not stay behind as orphans.
                report($exception);
                Storage::disk('local')->delete($result['written']);
                $missing = array_values(array_unique(array_merge($missing, $this->namesIn($result['values']))));
            }
        }

        if ($missing !== []) {
            session()->put(EventFormPage::attachmentsNotCopiedSessionKey($draft), $missing);
        }
    }

    /**
     * The original file names in a set of file upload values.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    private function namesIn(array $values): array
    {
        $names = [];
        foreach ($values as $key => $value) {
            if (! str_ends_with($key, '_namen')) {
                continue;
            }
            foreach (is_array($value) ? $value : [$value] as $name) {
                if (is_string($name) && $name !== '') {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    public function table(Table $table): Table
    {
        return $table
            // Without `state`: the table is sorted, see Draft::LIST_COLUMNS.
            ->query(Draft::query()->select(Draft::LIST_COLUMNS)->ownedBy($this->authUser(), $this->tenant()))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('display_name')
                    ->label('Evenement')
                    ->weight('semibold'),
                TextColumn::make('current_step_key')
                    ->label('Voortgang')
                    // Per draft, because the "Aanvullende vragen" step only
                    // counts when the municipality of that draft has
                    // configured questions for it.
                    ->formatStateUsing(function (?string $state, Draft $record): string {
                        $uuids = EventFormSchema::stepUuidsInOrder($this->draftHasAanvullendeVragen($record));

                        return sprintf(
                            'Stap %d van %d',
                            $this->stepPosition($state, $uuids),
                            count($uuids),
                        );
                    })
                    // Without a default Filament renders an empty cell for a
                    // null state and skips formatStateUsing.
                    ->default(''),
                TextColumn::make('updated_at')
                    ->label('Laatst bewerkt')
                    ->dateTime('d-m-Y H:i'),
            ])
            ->recordActions([
                Action::make('doorgaan')
                    ->label('Doorgaan')
                    ->icon('heroicon-o-arrow-right')
                    ->url(fn (Draft $record): string => EventFormPage::getUrl(['draft' => $record])),
                Action::make('verwijderen')
                    ->label('Verwijderen')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Concept verwijderen?')
                    ->modalDescription('Hiermee verwijdert u dit concept en alle ingevulde gegevens. Dit kan niet ongedaan gemaakt worden.')
                    ->modalSubmitActionLabel('Ja, verwijderen')
                    ->action(fn (Draft $record) => app(DraftStore::class)->delete($record)),
            ])
            ->emptyStateHeading('Geen opgeslagen concepten')
            ->emptyStateDescription('Start een nieuwe aanvraag om te beginnen. Uw antwoorden worden tijdens het invullen automatisch opgeslagen.')
            ->paginated(false);
    }

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('startNieuweAanvraag')
                ->label('Start nieuwe aanvraag')
                ->icon('heroicon-o-plus')
                ->action(function () {
                    $store = app(DraftStore::class);

                    try {
                        $draft = $store->create($this->authUser(), $this->tenant(), FormState::empty());
                    } catch (DraftLimitReached) {
                        $this->notifyLimitReached();

                        return;
                    }

                    $this->redirect(EventFormPage::getUrl(['draft' => $draft]), navigate: false);
                }),
        ];
    }

    public function getTitle(): string
    {
        return 'Nieuwe aanvraag';
    }

    public function getSubheading(): ?string
    {
        return 'U heeft opgeslagen concepten. Ga verder waar u gebleven was, of start een nieuwe aanvraag. Uw antwoorden worden tijdens het invullen automatisch opgeslagen.';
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
     * "Definitieve aanvraag indienen" on a vooraankondiging: the copied
     * snapshot still says the organiser wants a vooraankondiging, which
     * would route the new aanvraag straight into the vooraankondiging
     * path again. Flip that choice to a regular aanvraag and preset the
     * link fields in Vragenboom2Step so the vooraankondiging is coupled
     * and its zaaknummer shows up locked in the form.
     */
    private function applyVooraankondigingConversion(FormState $prefill, Zaak $vooraankondiging): void
    {
        $prefill->setVariable('waarvoorWiltUEventloketGebruiken', 'evenement');
        $prefill->setVariable(Vragenboom2Step::HEEFT_VOORAANKONDIGING_FIELD, 'Ja');
        $prefill->setVariable(Vragenboom2Step::VOORAANKONDIGING_ZAAK_FIELD, $vooraankondiging->id);
        $prefill->setVariable(Vragenboom2Step::VOORAANKONDIGING_ZAAKNUMMER_FIELD, $vooraankondiging->public_id);

        $this->restoreExtraQuestionAnswers($prefill, $vooraankondiging);
    }

    /**
     * The generic prefill drops every answer to the municipality's own extra
     * questions, because a plain copy can end up at another municipality with
     * different questions. A conversion is the same event at the same
     * municipality, so the answers given in the vooraankondiging are put back.
     *
     * Only answers to questions the municipality of the vooraankondiging
     * still has active, matched on question id, and only for questions that
     * are asked on the vergunning path. A choice answer keeps only the options
     * the question still offers, so an option that was removed in the meantime
     * is not carried over.
     */
    private function restoreExtraQuestionAnswers(FormState $prefill, Zaak $vooraankondiging): void
    {
        $sourceValues = $vooraankondiging->form_state_snapshot['values'] ?? null;
        $municipality = $vooraankondiging->municipality;

        if (! is_array($sourceValues) || $municipality === null) {
            return;
        }

        $questions = $municipality->formQuestions()->where('is_active', true)->get();

        foreach ($questions as $question) {
            $applies = ExtraQuestions::appliesTo(
                ['show_for_aanvraag_types' => $question->show_for_aanvraag_types],
                ZaaktypeRole::Vergunning,
            );
            if (! $applies) {
                continue;
            }

            $key = ExtraQuestions::fieldKey(['id' => $question->id]);
            if (! array_key_exists($key, $sourceValues)) {
                continue;
            }

            $answer = $this->stillValidAnswer($question, $sourceValues[$key]);
            if ($answer !== null) {
                $prefill->setField($key, $answer);
            }
        }
    }

    /**
     * The copied answer in the shape the question currently expects, or null
     * when nothing of it is still answerable.
     *
     * @return string|list<string>|null
     */
    private function stillValidAnswer(MunicipalityFormQuestion $question, mixed $answer): string|array|null
    {
        $options = is_array($question->options) ? $question->options : [];

        return match ($question->type) {
            MunicipalityFormQuestionType::Text => is_string($answer) && trim($answer) !== '' ? $answer : null,
            MunicipalityFormQuestionType::Radio => is_string($answer) && in_array($answer, $options, true) ? $answer : null,
            MunicipalityFormQuestionType::Checkboxes => is_array($answer)
                ? (array_values(array_filter($answer, fn (mixed $option): bool => is_string($option) && in_array($option, $options, true))) ?: null)
                : null,
        };
    }

    /**
     * Whether this prefill url carries the route follow-up marker. Read from
     * the query string rather than inferred from the source zaak: both the
     * generic repeat action and the follow-up action point at this page with
     * the same source, and only the marker tells them apart.
     */
    private function asksForRouteGrensgemeenteConversion(): bool
    {
        return request()->query('conversie') === self::CONVERSIE_ROUTE_GRENSGEMEENTE;
    }

    /**
     * "Aanvraag voor de andere gemeente starten" on a route aanvraag whose
     * route runs between two municipalities (issue #9). The prefill has
     * already dropped everything that belongs to the first municipality, so
     * what is preset here is only what makes this the second aanvraag: the
     * source it continues and the municipality it is meant for.
     *
     * `userSelectGemeente` is the seam the form itself uses when a location
     * spans several municipalities: a set choice wins over the automatic one,
     * as long as it is among the municipalities found for the location that is
     * on the form now. The route travels with the prefill, so the counterpart
     * municipality is by definition among them.
     */
    private function applyRouteGrensgemeenteConversion(FormState $prefill, Zaak $bron): void
    {
        $grensGemeente = RouteGrensgemeenteAanvraag::counterpartMunicipalityFor($bron);
        if ($grensGemeente === null) {
            return;
        }

        $prefill->setVariable('userSelectGemeente', $grensGemeente['brk_identification']);
        $prefill->setVariable(RouteGrensgemeenteAanvraag::GEMEENTE_FIELD, $grensGemeente['brk_identification']);
        $prefill->setVariable(RouteGrensgemeenteAanvraag::GEMEENTE_NAAM_FIELD, $grensGemeente['name']);
        $prefill->setVariable(RouteGrensgemeenteAanvraag::KANT_FIELD, $grensGemeente['kant']);
        $prefill->setVariable(RouteGrensgemeenteAanvraag::BRON_ZAAK_FIELD, $bron->id);
        $prefill->setVariable(RouteGrensgemeenteAanvraag::BRON_ZAAKNUMMER_FIELD, $bron->public_id);
    }

    /**
     * 1-based position of a step UUID in the wizard; unknown or empty is step 1.
     *
     * @param  list<string>  $uuids
     */
    private function stepPosition(?string $stepKey, array $uuids): int
    {
        if ($stepKey === null || $stepKey === '') {
            return 1;
        }

        $index = array_search($stepKey, $uuids, true);

        return $index === false ? 1 : $index + 1;
    }

    /**
     * Whether the wizard for this draft contains the "Aanvullende vragen"
     * step. Same check as `EventFormPage::hasAanvullendeVragen()`, but on the
     * stored state of the draft.
     *
     * The table rows are loaded without `state` (see Draft::LIST_COLUMNS),
     * so the state is read here with its own query by primary key, which
     * does not sort. The query has the same ownership scope as the table,
     * so it can only ever read a draft of the current user and tenant.
     */
    private function draftHasAanvullendeVragen(Draft $draft): bool
    {
        $snapshot = Draft::query()
            ->ownedBy($this->authUser(), $this->tenant())
            ->whereKey($draft->getKey())
            ->value('state');

        if (! is_array($snapshot)) {
            return false;
        }

        return ExtraQuestions::hasAny(FormState::fromSnapshot($snapshot));
    }

    private function notifyLimitReached(): void
    {
        Notification::make()
            ->danger()
            ->title('Maximum aantal concepten bereikt')
            ->body(sprintf(
                'U heeft het maximum van %d concepten bereikt. Verwijder eerst een concept om een nieuwe aanvraag te starten.',
                DraftStore::MAX_DRAFTS,
            ))
            // Stays until the user dismisses it: the text is too long to read
            // within the default auto-dismiss.
            ->persistent()
            ->send();
    }

    /**
     * Cap notification specific to "Nieuwe aanvraag met deze gegevens": makes
     * explicit that reuse needs a new draft as well, so it is not possible
     * while the maximum is reached.
     */
    private function notifyLimitReachedForHergebruik(): void
    {
        Notification::make()
            ->danger()
            ->title('Hergebruik niet mogelijk')
            ->body(sprintf(
                'Een nieuwe aanvraag met gegevens van een eerdere aanvraag wordt als nieuw concept gestart, en u heeft al het maximum van %d openstaande concepten. Verwijder hieronder eerst een concept dat u niet meer nodig heeft en probeer het daarna opnieuw.',
                DraftStore::MAX_DRAFTS,
            ))
            // Stays until the user dismisses it: the text is too long to read
            // within the default auto-dismiss.
            ->persistent()
            ->send();
    }

    private function authUser(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }

    private function tenant(): Organisation
    {
        /** @var Organisation $tenant */
        $tenant = Filament::getTenant();

        return $tenant;
    }
}
