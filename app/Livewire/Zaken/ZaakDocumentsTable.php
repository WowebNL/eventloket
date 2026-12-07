<?php

namespace App\Livewire\Zaken;

use App\Enums\Role;
use App\Enums\ZaakDocumentAccess;
use App\Filament\Shared\Resources\Zaken\Actions\DownloadDocumentsAction;
use App\Filament\Shared\Resources\Zaken\Actions\NewDocumentVersionAction;
use App\Filament\Shared\Resources\Zaken\Actions\UploadDocumentAction;
use App\Models\Users\AdvisorUser;
use App\Models\Zaak;
use App\ValueObjects\ZGW\Informatieobject;
use App\ValueObjects\ZGW\ZaakDocumentSet;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Woweb\Zgw\Facades\Zgw;

class ZaakDocumentsTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    #[Locked]
    public Zaak $zaak;

    /**
     * Read-only mode for the organiser when the bestanden tab is disabled for
     * the connection: only the files delivered with the application are shown
     * and no new files can be added.
     */
    #[Locked]
    public bool $submissionOnly = false;

    /**
     * Read-only mode for an advisory that may view any zaak, when the bestanden
     * tab is disabled for the connection but read-only documents for
     * advisories are enabled: documents can be viewed and downloaded, but no
     * files or versions can be added. Derived from the zaak in mount(), never
     * passed in from outside.
     */
    #[Locked]
    public bool $readOnly = false;

    public bool $hasDocuments = false;

    /**
     * How many documents of this zaak were not handed over for a reason that may
     * pass on its own. Drives the notice above the table, so the reader is never
     * shown a short list as if it were the whole list.
     */
    public int $unavailableDocumentCount = 0;

    /**
     * Whether a document of this zaak was left out because the documents API is
     * not authorised to hand it over. A flag and not a count on purpose: those
     * documents are not shown to this reader, so a number would tell them how many
     * documents exist that they are not going to see.
     */
    public bool $hasForbiddenDocuments = false;

    private ?ZaakDocumentSet $documentSet = null;

    public function mount(Zaak $zaak, bool $submissionOnly = false): void
    {
        $this->zaak = $zaak;

        $access = $zaak->documentAccessFor(auth()->user());

        // Derived from the zaak, like readOnly below: the caller may narrow the
        // view to the submission files, never widen it.
        $this->submissionOnly = $submissionOnly || $access === ZaakDocumentAccess::SubmissionOnly;

        // The tab is hidden for an advisor without document access; refusing
        // the component as well keeps it from being loaded on its own.
        abort_if(auth()->user() instanceof AdvisorUser && $access === ZaakDocumentAccess::None, 403);

        $this->readOnly = $access === ZaakDocumentAccess::ReadOnly;
    }

    #[On('refreshTable')]
    public function refresh(): void {}

    /**
     * The documents read for this zaak, resolved once per request.
     *
     * The model caches an incomplete read only briefly, so two calls can give
     * two different answers; resolving once keeps the table, its empty state and
     * the notice above them describing one and the same read.
     */
    private function documents(): ZaakDocumentSet
    {
        return $this->documentSet ??= $this->zaak->documentenForDisplay();
    }

    /**
     * The documents shown in the table. In read-only submission mode only the
     * files the organiser delivered with the application are listed.
     *
     * @return Collection<int, Informatieobject>
     */
    private function records(): Collection
    {
        $documenten = $this->documents()->documenten;

        if ($this->submissionOnly) {
            return $documenten->filter(
                fn (Informatieobject $document) => $this->zaak->isOrganiserSubmissionDocument($document)
            )->values();
        }

        return $documenten;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): Collection => $this->records()->mapWithKeys(fn ($item) => [$item->uuid => $item->toArray()]))
            ->defaultSort('created_at', direction: 'desc')
            ->columns([
                TextColumn::make('titel'),
                TextColumn::make('informatieobjecttype')
                    ->label(__('Type document'))
                    ->formatStateUsing(fn ($state) => $this->zaak->document_types->first(fn ($type) => (string) $type->url === $state)?->omschrijving),
                TextColumn::make('creatiedatum')
                    ->date(config('app.date_format'))
                    ->sortable(),
                TextColumn::make('versie')
                    ->sortable()
                    ->visible(fn (): bool => auth()->user()->role !== Role::Organiser),
                TextColumn::make('auteur')
                    ->sortable(),
                TextColumn::make('bestandsnaam'),
            ])
            ->filters([
                // ...
            ])
            ->recordActions([
                Action::make('view')
                    ->label(__('Bekijken'))
                    ->url(fn (array $record): string => route('zaak.documents.view', [
                        'zaak' => $this->zaak->id,
                        'documentuuid' => $record['uuid'],
                        'type' => 'view',
                    ]))
                    ->openUrlInNewTab()
                    ->icon('heroicon-o-eye'),
                // Use hidden() rather than a second visible(): visible() would
                // replace the action's own visibility closure and discard the
                // DocumentVersionAuthorizer ownership check, making "Nieuwe
                // versie" appear for everyone. hidden() is a separate condition
                // that is AND-ed with that check. A closed zaak takes no new
                // versions; the authorizer refuses those as well.
                NewDocumentVersionAction::make($this->zaak)
                    ->hidden(fn (): bool => $this->submissionOnly || $this->readOnly || $this->zaak->isClosed()),
                ActionGroup::make([
                    Action::make('downloaden')
                    // ->label(__('municipality/resources/zaak.actions.download.label'))
                        ->url(fn (array $record): string => route('zaak.documents.view', [
                            'zaak' => $this->zaak->id,
                            'documentuuid' => $record['uuid'],
                            'type' => 'download',
                        ]))
                        ->openUrlInNewTab()
                        ->icon('heroicon-o-arrow-down-tray'),
                    Action::make('audittrail')
                        ->label(__('Audit trail'))
                        ->icon('heroicon-o-clock')
                        ->schema(fn (array $record) => [
                            Livewire::make(ListDocumentAuditTrails::class, ['audittrail' => Zgw::connection($this->zaak->zgwConnectionName())->documenten()->enkelvoudiginformatieobjecten()->audittrail($record['uuid'])->all()])->key('audit-trail-'.$record['uuid']),
                        ])
                        ->modalSubmitAction(false)
                        ->modalCancelAction(false),
                    Action::make('specific-version')
                        ->label(__('Specifieke versie opvragen'))
                        ->icon('heroicon-o-document')
                        ->schema(fn (array $record) => [
                            Select::make('version')
                                ->label(__('Versie'))
                                ->options(function (array $record) {
                                    $items = [];
                                    for ($i = 1; $i <= (int) $record['versie']; $i++) {
                                        $items[$i] = 'versie '.$i;
                                    }

                                    return $items;
                                })
                                ->required(),
                        ])
                        ->modalSubmitAction(fn (Action $action) => $action->label(__('Bestand bekijken')))
                        ->visible(fn (array $record): bool => (int) $record['versie'] > 1)
                        ->action(function (array $record, array $data): void {

                            $this->js("window.open('".route('zaak.documents.view', [
                                'zaak' => $this->zaak->id,
                                'documentuuid' => $record['uuid'],
                                'type' => 'view',
                                'version' => $data['version'],
                            ])."', '_blank')");

                        }),

                ])
                    ->label('Meer acties')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->visible(fn (): bool => auth()->user()->role != Role::Organiser),
            ])
            ->headerActions([
                // A closed zaak takes no new documents; the policy behind the
                // action's authorize() refuses those as well.
                UploadDocumentAction::make($this->zaak)
                    ->visible(fn (): bool => ! $this->submissionOnly && ! $this->readOnly && ! $this->zaak->isClosed()),
            ])
            ->toolbarActions([
                DownloadDocumentsAction::make($this->zaak),
            ])
            ->emptyStateHeading(fn (): string => $this->emptyStateHeading())
            ->emptyStateDescription(fn (): ?string => $this->emptyStateDescription());
    }

    /**
     * An empty table has three quite different causes, which used to be
     * indistinguishable: nothing has arrived from ZGW yet, everything that did
     * arrive is hidden by the visibility rules, or the documents API refused
     * every document there is. Saying "hold on, the files are coming" in the
     * other two cases sends the reader waiting for something that is never
     * going to appear. Submission-only mode has its own empty state, see
     * submissionOnlyEmptyStateHeading().
     */
    private function emptyStateHeading(): string
    {
        if ($this->submissionOnly) {
            return $this->submissionOnlyEmptyStateHeading();
        }

        if ($this->nothingCouldBeRead()) {
            // A heading that says "not right now" would be wrong when nothing was
            // withheld "right now": if no document failed for a reason that may
            // pass, every one of them is refused by design and will be tomorrow
            // too.
            return $this->documents()->hasUnavailable()
                ? __('resources/zaak.documents.unavailable.empty_state_heading')
                : __('resources/zaak.documents.forbidden.empty_state_heading');
        }

        return $this->zaakHasDocumentsInZgw()
            ? __('Geen bestanden om te tonen')
            : __('Een ogenblik geduld, de bestanden van de aanvraag komen zometeen beschikbaar...');
    }

    private function emptyStateDescription(): ?string
    {
        if ($this->submissionOnly) {
            // See submissionOnlyEmptyStateHeading(): anything more would describe
            // the documents outside the application.
            return null;
        }

        if ($this->nothingCouldBeRead()) {
            // The notice above the table already explains this one; repeating it
            // here would only say the same thing twice.
            return null;
        }

        return $this->zaakHasDocumentsInZgw()
            ? __('Deze zaak bevat wel bestanden, maar die zijn niet zichtbaar met uw rechten of hun status. Neem contact op met de beheerder als u ze wel zou moeten zien.')
            : null;
    }

    /**
     * In submission-only mode the organiser may only learn about the files
     * delivered with the application. Every other empty state above is decided
     * on the whole zaak (documents outside the application, documents the API
     * did not hand over), so it would tell the organiser that such documents
     * exist. An empty table here therefore only says that the application
     * files are not there yet, which is decided on those files alone.
     */
    private function submissionOnlyEmptyStateHeading(): string
    {
        return __('Een ogenblik geduld, de bestanden van de aanvraag komen zometeen beschikbaar...');
    }

    /**
     * Whether every document of this zaak was left out. Blocks the two empty
     * states that would then be untrue: "the files are still coming" (they are
     * already there) and "not visible with your rights" (the visibility rules are
     * not what kept them off the screen).
     */
    private function nothingCouldBeRead(): bool
    {
        return $this->documents()->isIncomplete() && $this->documents()->documenten->isEmpty();
    }

    /**
     * Whether the zaak holds any document at all, before the status and role
     * filters are applied. Distinguishes "nothing there yet" from "everything
     * filtered out".
     */
    private function zaakHasDocumentsInZgw(): bool
    {
        return $this->documents()->totalCount() > 0;
    }

    public function render(): View
    {
        if ($this->submissionOnly) {
            // The counts describe every document of the zaak, and a document the
            // API did not hand over cannot be told apart as an application file
            // or not. Showing them (or putting them in the component state, which
            // reaches the browser) would tell the organiser about documents
            // outside the application, so in this mode they are left out.
            $this->hasDocuments = $this->records()->isNotEmpty();
            $this->unavailableDocumentCount = 0;
            $this->hasForbiddenDocuments = false;

            return view('livewire.zaken.zaak-documents-table');
        }

        $documents = $this->documents();

        $this->hasDocuments = $documents->documenten->isNotEmpty();
        $this->unavailableDocumentCount = $documents->unavailableCount;
        $this->hasForbiddenDocuments = $documents->hasForbidden();

        return view('livewire.zaken.zaak-documents-table');
    }
}
