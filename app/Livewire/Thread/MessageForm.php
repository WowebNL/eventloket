<?php

namespace App\Livewire\Thread;

use App\Enums\AdviceStatus;
use App\Enums\Role;
use App\Enums\ThreadType;
use App\Exceptions\DocumentVersionRejectedException;
use App\Filament\Shared\Resources\Threads\Actions\AssignAction;
use App\Filament\Shared\Resources\Threads\Actions\AssignToSelfAction;
use App\Filament\Shared\Resources\Zaken\Actions\NewDocumentVersionAction;
use App\Filament\Shared\Resources\Zaken\Actions\UploadDocumentAction;
use App\Models\Message;
use App\Models\Thread;
use App\Services\Zgw\ZgwResource;
use App\Support\Documents\DocumentVersionAuthorizer;
use App\ValueObjects\MessageDocument;
use App\ValueObjects\ZGW\Informatieobject;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * @property Schema|mixed $form
 */
class MessageForm extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    #[Locked]
    public Thread $thread;

    public ?array $data = [];

    /**
     * The documents attached to the message being written. Only the attach
     * action adds to this list, on the server; it is locked so a client cannot
     * replace it before the message is stored.
     *
     * @var array<int, array{url: string, versie: int}>
     */
    #[Locked]
    public array $documents = [];

    protected $listeners = ['thread-updated' => '$refresh'];

    public function mount(): void
    {
        $this->form->fill();
    }

    #[Computed]
    public function resolvedDocuments(): Collection
    {
        if (empty($this->documents)) {
            return collect();
        }

        return collect($this->documents)->map(function ($documentData) {
            $document = $this->thread->zaak->documenten->firstWhere('url', $documentData['url']);

            // A selected document that is no longer visible (removed from the
            // zaak, not or no longer established) is skipped.
            if ($document === null) {
                return null;
            }

            if ($document->versie !== $documentData['versie']) {
                $document = new Informatieobject(...ZgwResource::showDocumentVersion($this->thread->zaak->zgwConnectionName(), $document->uuid, (int) $documentData['versie']));
            }

            return $document ? [
                'document' => $document,
                'versie' => $documentData['versie'],
                'url' => $documentData['url'],
            ] : null;
        })->filter();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                RichEditor::make('body')
                    ->label('Plaats een reactie')
                    ->required(fn (): bool => empty($this->documents))
                    ->toolbarButtons([
                        ['bold', 'italic', 'underline', 'strike', 'link'],
                        ['h1', 'h2', 'h3', 'alignStart', 'alignCenter', 'alignEnd'],
                        ['blockquote', 'codeBlock', 'bulletList', 'orderedList'],
                    ]),
            ])
            ->statePath('data');
    }

    public function submit(): void
    {
        $this->authorize('post-message', $this->thread);

        $data = $this->form->getState();

        Message::create(array_filter([
            'thread_id' => $this->thread->id,
            'user_id' => auth()->id(),
            'body' => $data['body'] == '<p></p>' ? null : $data['body'],
            'documents' => $this->documents,
        ]));

        if ($this->thread->type === ThreadType::Advice) {

            $isAdvisor = auth()->user()->role === Role::Advisor;
            $adviceStatus = $this->thread->advice_status;

            if ($isAdvisor) {
                if (in_array($adviceStatus, [AdviceStatus::Asked, AdviceStatus::InProgress])) {
                    $this->thread->update(['advice_status' => AdviceStatus::AdvisoryReplied]);
                }
            } else {
                if (in_array($adviceStatus, [AdviceStatus::InProgress, AdviceStatus::AdvisoryReplied])) {
                    $this->thread->update(['advice_status' => AdviceStatus::Asked]);
                }
            }

        }

        $this->form->fill(); // reset form state
        $this->documents = []; // Clear attached documents

        $this->dispatch('thread-updated');

        Notification::make()
            ->title('Reactie toegevoegd')
            ->success()
            ->send();
    }

    public function attachAction(): Action
    {
        $zaak = $this->thread->zaak;

        return Action::make('attach')
            ->label('Bestand bijvoegen')
            ->icon('heroicon-o-paper-clip')
            ->color('gray')
            // Both options write a document to the zaak in ZGW, which a closed
            // zaak no longer takes.
            ->hidden(fn (): bool => $zaak->isClosed())
            ->schema([
                ToggleButtons::make('type')
                    ->hiddenLabel()
                    ->default('new')
                    ->live()
                    ->options([
                        'new' => 'Nieuw bestand',
                        'version' => 'Nieuwe versie van bestaand bestand',
                    ])
                    ->icons([
                        'new' => Heroicon::OutlinedArrowUpTray,
                        'version' => Heroicon::OutlinedPlusCircle,
                    ])
                    ->inline(),

                Section::make()
                    ->contained(false)
                    ->visible(fn (Get $get): bool => $get('type') === 'new')
                    ->schema(UploadDocumentAction::singleFileSchema($zaak)),

                Select::make('existing_document')
                    ->label('Selecteer bestaand document')
                    // Only offer documents the current user is allowed to add a
                    // new version to (own group; the aanvraagformulier and
                    // ownerless documents are admin-only). This mirrors the
                    // visibility rule on the document table's "Nieuwe versie"
                    // action; the action below enforces it server-side too.
                    ->options(fn () => $zaak->documenten
                        ->filter(fn (Informatieobject $document): bool => DocumentVersionAuthorizer::canAddVersion(auth()->user(), $zaak, $document->uuid))
                        ->pluck('titel', 'uuid')
                        ->toArray())
                    ->required()
                    ->visible(fn (Get $get): bool => $get('type') === 'version')
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set, $state) use ($zaak) {
                        if ($state) {
                            // The state comes from the browser and is only checked
                            // against the options on submit, so the title is looked
                            // up within the same set as the options; anything else
                            // gets no title.
                            $uuid = (string) $get('existing_document');
                            $documentTitle = DocumentVersionAuthorizer::canAddVersion(auth()->user(), $zaak, $uuid)
                                ? $zaak->documenten->firstWhere('uuid', $uuid)?->titel
                                : null;

                            $set('titel', $documentTitle);
                        }
                    }),

                Section::make()
                    ->contained(false)
                    ->visible(fn (Get $get): bool => $get('type') === 'version' && $get('existing_document') !== null)
                    ->schema(NewDocumentVersionAction::schema()),

            ])
            ->action(function (array $data, Action $action) {
                $this->authorize('post-message', $this->thread);

                // A new file on this route does not go through the upload
                // policy, so the closed state is checked here for both options.
                abort_if($this->thread->zaak->isClosed(), 403);

                if ($data['type'] === 'new') {
                    $document = UploadDocumentAction::uploadDocument($data, $this->thread->zaak, "mountedActions.{$action->getNestingIndex()}.data.file");
                    $this->documents[] = MessageDocument::make($document->url, (int) $document->versie)->toArray();

                    Notification::make()
                        ->title('Document toegevoegd')
                        ->success()
                        ->send();
                } elseif ($data['type'] === 'version') {
                    // Defence in depth: the options list is already filtered, but
                    // a crafted request could still target a document the user is
                    // not allowed to version.
                    abort_unless(
                        DocumentVersionAuthorizer::canAddVersion(auth()->user(), $this->thread->zaak, $data['existing_document']),
                        403,
                    );

                    try {
                        NewDocumentVersionAction::createNewDocumentVersion($data['existing_document'], $data, $this->thread->zaak, "mountedActions.{$action->getNestingIndex()}.data.file");
                    } catch (DocumentVersionRejectedException $e) {
                        // Nothing is attached to the message when the version
                        // was not stored.
                        NewDocumentVersionAction::handleRejectedVersion($e);

                        return;
                    }

                    $this->thread->zaak->refresh(); // Need to refresh to re-initialize documenten
                    $document = $this->thread->zaak->documenten->firstWhere('uuid', $data['existing_document']);

                    $this->documents[] = MessageDocument::make($document->url, (int) $document->versie)->toArray();

                    Notification::make()
                        ->title('Nieuwe versie toegevoegd')
                        ->success()
                        ->send();
                }
            });
    }

    public function assignAction(): Action
    {
        return AssignAction::make()
            ->record($this->thread);
    }

    public function assign_to_selfAction(): Action
    {
        return AssignToSelfAction::make()
            ->record($this->thread);
    }

    public function render(): View
    {
        return view('livewire.thread.message-form');
    }
}
