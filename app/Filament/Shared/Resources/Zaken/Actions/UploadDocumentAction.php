<?php

namespace App\Filament\Shared\Resources\Zaken\Actions;

use App\Enums\Role;
use App\Jobs\Zaak\UploadDocumentsJob;
use App\Models\Zaak;
use App\Services\Zgw\DocumentAudience;
use App\Services\Zgw\UploadDocumentTypeResolver;
use App\Services\Zgw\ZgwConnectionConfig;
use App\Services\Zgw\ZgwResource;
use App\Support\Uploads\DocumentUploadType;
use App\ValueObjects\ZGW\Informatieobject;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Woweb\Zgw\Facades\Zgw;

class UploadDocumentAction
{
    public static function make(Zaak $zaak): Action
    {
        return Action::make('upload')
            ->label(__('Nieuw bestand toevoegen'))
            ->icon('heroicon-o-arrow-up-tray')
            ->tooltip(__('Wanneer je voor de eerste keer een bestand toevoegt, kies dan voor "Nieuw bestand". Indien je eerder een bestand toegevoegd hebt en je wilt dit nogmaals toevoegen als een nieuwe versie, kies dan voor "Nieuwe versie"'))
            ->modalSubmitAction(fn (Action $action) => $action->label(__('Bestand(en) toevoegen')))
            ->schema(self::schema($zaak))
            ->modalAutofocus(false)
            ->authorize(fn (): bool => auth()->user()->can('uploadDocument', $zaak))
            ->action(function (array $data, Action $action) use ($zaak): void {
                $vertrouwelijkheidaanduiding = $data['vertrouwelijkheidaanduiding']
                    ?? ZgwConnectionConfig::uploadDefaultForRole($zaak->zgwConnectionName(), auth()->user()->role);

                // Roles that do not pick a documenttype get the one the
                // koppeling configures; the submitted value is ignored so a
                // hidden field cannot be supplied from the client.
                $userChoosesType = UploadDocumentTypeResolver::isChosenByUser(auth()->user()->role);
                $defaultType = $userChoosesType ? null : UploadDocumentTypeResolver::defaultFor($zaak);

                $fileNames = (array) ($data['file_names'] ?? []);
                $metadata = array_values((array) ($data['document_metadata'] ?? []));

                // Filament stores the uploads before firing the action, so
                // $data['files'] holds their storage paths. Only those paths are
                // used, and only when every value is one: no other submitted
                // value may point the job at a file, and without a stored
                // upload there is nothing to queue.
                $storedPaths = DocumentUploadType::ensureStoredUploadPaths(
                    (array) ($data['files'] ?? []),
                    "mountedActions.{$action->getNestingIndex()}.data.files",
                );

                $fileData = [];
                foreach ($storedPaths as $index => $path) {
                    $meta = $metadata[$index] ?? [];
                    $fileData[] = [
                        'path' => $path,
                        'titel' => (string) ($meta['titel'] ?? ''),
                        'original_name' => $fileNames[$path] ?? basename($path),
                        'informatieobjecttype' => $userChoosesType
                            ? (string) ($meta['informatieobjecttype'] ?? '')
                            : (string) ($defaultType ?? ''),
                    ];
                }

                $fileData = array_filter($fileData, fn (array $f) => $f['path'] !== '');

                UploadDocumentsJob::dispatch(
                    $zaak,
                    array_values($fileData),
                    $vertrouwelijkheidaanduiding,
                    (int) auth()->id(),
                );

                $count = count($fileData);
                Notification::make()
                    ->title(trans_choice(
                        '{1} Document wordt verwerkt op de achtergrond.|[2,*] :count documenten worden verwerkt op de achtergrond.',
                        $count,
                        ['count' => $count],
                    ))
                    ->success()
                    ->send();

                $action->getLivewire()->dispatch('refreshTable');
            });
    }

    /** @return array<int, mixed> */
    public static function schema(Zaak $zaak): array
    {
        $userRole = auth()->user()->role;
        $userChoosesType = UploadDocumentTypeResolver::isChosenByUser($userRole);

        $fields = [];

        $fields[] = FileUpload::make('files')
            ->label(__('Bestanden'))
            ->required()
            ->multiple()
            ->maxSize(61440) // 60MB per file
            ->mimeTypeMap(config('app.document_mime_type_mappings'))
            ->rule(DocumentUploadType::fileUploadRule())
            ->directory(DocumentUploadType::STORED_UPLOAD_DIRECTORY)
            ->visibility('private')
            ->storeFileNamesIn('file_names')
            // Only accept files uploaded in this request.
            ->preventFilePathTampering()
            ->live()
            ->afterStateUpdated(function (?array $state, Set $set, Get $get): void {
                if (empty($state)) {
                    $set('document_metadata', []);

                    return;
                }
                // afterStateUpdated fires with Livewire temp paths, not final stored paths.
                // Use the temp path only as a stable session key so metadata survives
                // re-renders. The actual file paths are read from $data['files'] in the action.
                $existing = collect($get('document_metadata') ?? [])->keyBy('_temp_path');
                $entries = array_map(function ($file) use ($existing): array {
                    $isTemp = $file instanceof TemporaryUploadedFile;
                    $tempPath = $isTemp ? $file->getRealPath() : (string) $file;
                    $originalName = $isTemp ? $file->getClientOriginalName() : null;

                    return [
                        '_temp_path' => $tempPath,
                        'titel' => $existing->get($tempPath)['titel']
                            ?? ($originalName !== null ? pathinfo($originalName, PATHINFO_FILENAME) : ''),
                        'informatieobjecttype' => $existing->get($tempPath)['informatieobjecttype'] ?? null,
                    ];
                }, $state);
                $set('document_metadata', $entries);
            });

        if ($userChoosesType) {
            $fields[] = Select::make('bulk_informatieobjecttype')
                ->label(__('Documenttype voor alle bestanden instellen'))
                ->options(fn () => $zaak->document_types->mapWithKeys(fn ($type) => [(string) $type->url => $type->omschrijving])->toArray())
                ->placeholder(__('Kies een type om dit voor alle bestanden tegelijk in te stellen'))
                ->visible(fn (Get $get): bool => ! empty($get('document_metadata')))
                ->live()
                ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                    if ($state === null) {
                        return;
                    }
                    $set('document_metadata', array_map(
                        fn (array $entry) => [
                            ...$entry,
                            'informatieobjecttype' => $state,
                        ],
                        (array) ($get('document_metadata') ?? []),
                    ));
                });
        }

        if ($vertrouwelijkheid = self::vertrouwelijkheidSelect($zaak)) {
            $fields[] = $vertrouwelijkheid
                ->visible(fn (Get $get): bool => ! empty($get('document_metadata')));
        }

        $metadataFields = [
            TextInput::make('titel')
                ->label(__('Titel'))
                ->required()
                ->maxLength(255),
        ];

        if ($userChoosesType) {
            $metadataFields[] = Select::make('informatieobjecttype')
                ->label(__('Type document'))
                ->options(fn () => $zaak->document_types->mapWithKeys(fn ($type) => [(string) $type->url => $type->omschrijving])->toArray())
                ->required();
        }

        $metadataFields[] = Hidden::make('_temp_path');

        $fields[] = Repeater::make('document_metadata')
            ->label(__('Documenten'))
            ->schema($metadataFields)
            ->visible(fn (Get $get): bool => ! empty($get('document_metadata')))
            ->deletable(false)
            ->addable(false)
            ->reorderable(false)
            ->columns($userChoosesType ? 2 : 1);

        return $fields;
    }

    /** @return array<int, mixed> */
    public static function singleFileSchema(Zaak $zaak): array
    {
        $userRole = auth()->user()->role;

        $fields = [];

        if (UploadDocumentTypeResolver::isChosenByUser($userRole)) {
            $fields[] = Select::make('informatieobjecttype')
                ->label(__('Type document'))
                ->options(fn () => $zaak->document_types->mapWithKeys(fn ($type) => [(string) $type->url => $type->omschrijving])->toArray())
                ->required();
        }

        if ($vertrouwelijkheid = self::vertrouwelijkheidSelect($zaak)) {
            $fields[] = $vertrouwelijkheid;
        }

        $fields[] = FileUpload::make('file')
            ->label(__('Bestand'))
            ->required()
            ->maxSize(61440) // 60MB
            ->mimeTypeMap(config('app.document_mime_type_mappings'))
            ->rule(DocumentUploadType::fileUploadRule())
            ->directory(DocumentUploadType::STORED_UPLOAD_DIRECTORY)
            ->visibility('private')
            ->storeFileNamesIn('file_name')
            // Only accept a file uploaded in this request.
            ->preventFilePathTampering()
            ->live()
            ->afterStateUpdated(function (TemporaryUploadedFile|string|null $state, Get $get, Set $set): void {
                if ($state === null || $state === '') {
                    return;
                }
                if ($get('titel') !== null && $get('titel') !== '') {
                    return;
                }
                // Until the form is submitted the state is a Livewire temporary
                // upload. Its path is a random temporary file name, and the
                // stored file names are only written on submit, so the name the
                // browser sent is the only source of the original file name.
                if ($state instanceof TemporaryUploadedFile) {
                    $name = $state->getClientOriginalName();
                } else {
                    $fileName = $get('file_name');
                    $name = is_string($fileName) ? $fileName : basename($state);
                }
                $set('titel', pathinfo($name, PATHINFO_FILENAME));
            });

        $fields[] = TextInput::make('titel')
            ->label(__('Titel'))
            ->required()
            ->maxLength(255);

        return $fields;
    }

    /**
     * The "who may see this document" select, or null when it should not be
     * shown at all.
     *
     * The options and their labels come from the vertrouwelijkheid map of the
     * connection this zaak runs on, so each level is labelled with the role
     * groups that will actually see it. The select is left out entirely when the
     * current user may not choose (an organiser never does), and when the levels
     * on offer reach exactly the same audience: a choice that changes nothing is
     * a promise the filtering does not keep. In both cases the connection's
     * upload default applies, which the action already falls back to when no
     * value is submitted.
     */
    private static function vertrouwelijkheidSelect(Zaak $zaak): ?Select
    {
        $userRole = auth()->user()->role;

        if (! in_array($userRole, [Role::Reviewer, Role::ReviewerMunicipalityAdmin, Role::Coordinator, Role::MunicipalityAdmin, Role::Admin], true)) {
            return null;
        }

        $options = DocumentAudience::uploadOptions($zaak->zgwConnectionName(), $userRole);

        if ($options === []) {
            return null;
        }

        return Select::make('vertrouwelijkheidaanduiding')
            ->label(__('Wie mag dit document inzien?'))
            ->options($options)
            ->required();
    }

    /**
     * Upload a single document to OpenZaak and link it to the zaak.
     * Preserved for backward compatibility with tests and other callers.
     *
     * $fileErrorKey is where a validation error on the file lands, so a
     * caller in a form passes the state path of its upload field.
     */
    public static function uploadDocument(array $data, Zaak $zaak, string $fileErrorKey = 'file'): Informatieobject
    {
        [$data['file']] = DocumentUploadType::ensureStoredUploadPaths([$data['file'] ?? null], $fileErrorKey);
        DocumentUploadType::ensureStoredUploadIsAllowed($data['file'], $data['file_name'] ?? null, $fileErrorKey);

        $connectionName = $zaak->zgwConnectionName();
        $connection = Zgw::connection($connectionName);

        $vertrouwelijkheidaanduiding = $data['vertrouwelijkheidaanduiding']
            ?? ZgwConnectionConfig::uploadDefaultForRole($connectionName, auth()->user()->role);

        $informatieobjecttype = $data['informatieobjecttype'] ?? null;
        if (! UploadDocumentTypeResolver::isChosenByUser(auth()->user()->role)) {
            $informatieobjecttype = UploadDocumentTypeResolver::defaultFor($zaak) ?? $informatieobjecttype;
        }

        $formaat = DocumentUploadType::determineFormaat($data['file'], $data['file_name'] ?? null);
        $bestandsnaam = DocumentUploadType::ensureFileNameHasExtension($data['file_name'] ?? '', $formaat);

        $informatieobject = new Informatieobject(...ZgwResource::ensureUuid($connection->documenten()->enkelvoudiginformatieobjecten()->store([
            'bronorganisatie' => $zaak->openzaak->bronorganisatie,
            'creatiedatum' => now()->format('Y-m-d'),
            'vertrouwelijkheidaanduiding' => $vertrouwelijkheidaanduiding,
            'titel' => $data['titel'],
            'auteur' => auth()->user()->name,
            'taal' => 'dut',
            'bestandsnaam' => $bestandsnaam,
            'bestandsomvang' => Storage::size($data['file']),
            'formaat' => $formaat,
            'inhoud' => base64_encode(Storage::get($data['file'])),
            'informatieobjecttype' => $informatieobjecttype,
            'indicatieGebruiksrecht' => false,
            'status' => Informatieobject::STATUS_DEFINITIEF,
        ])));

        $connection->zaken()->zaakinformatieobjecten()->store([
            'zaak' => $zaak->openzaak->url,
            'informatieobject' => $informatieobject->url,
        ]);

        Storage::delete($data['file']);

        Cache::forget("zaak.{$zaak->id}.documenten");

        activity('document')
            ->event('created')
            ->causedBy(auth()->user())
            ->performedOn($zaak)
            ->withProperties([
                'document_uuid' => $informatieobject->uuid,
                'filename' => $informatieobject->bestandsnaam,
                'titel' => $informatieobject->titel,
                'vertrouwelijkheidaanduiding' => $informatieobject->vertrouwelijkheidaanduiding,
            ])
            ->log(__('activity/event.created'));

        return $informatieobject;
    }
}
