<?php

declare(strict_types=1);

namespace App\EventForm\Persistence;

use App\Enums\Role;
use App\Jobs\Submit\UploadFormBijlagenToZGW;
use App\Jobs\Submit\UploadSubmissionPdfToZGW;
use App\Models\Organisation;
use App\Models\Users\OrganiserUser;
use App\Models\Zaak;
use App\Services\Zgw\ZgwResource;
use App\Support\Uploads\DocumentUploadType;
use App\Support\Uploads\FormUploadFiles;
use App\ValueObjects\ZGW\Informatieobject;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * Gives a concept copied from an earlier zaak ("repeat application") its own
 * copies of the files the organiser attached to that zaak.
 *
 * Once an application is submitted, its attachments live in the Documenten API
 * and the local files are removed, so the stored paths of the source zaak are
 * never carried over (see {@see PrefillLoader}). Instead every attachment is
 * downloaded from the zaak's documents and written under a newly generated
 * name in the upload directory of the organisation, as if the organiser had
 * uploaded it again. When the source zaak's own upload has not happened yet,
 * the local file is copied instead.
 *
 * Only documents the organiser may open today are considered, and only those
 * that were delivered through the form's file upload fields. A file that
 * cannot be copied is named in the result, so the organiser can be told to
 * add it again; a document that is not one of the organiser's attachments is
 * skipped without a trace.
 */
final class SourceZaakAttachmentCopier
{
    /**
     * The upload limit of the form's file upload fields (60 MB).
     */
    public const MAX_BYTES = 61440 * 1024;

    /** @var list<string> */
    private array $written = [];

    /**
     * Copy the attachments of the source zaak for a new concept.
     *
     * Returns the file upload values to put into the concept, the original
     * names of the files that could not be copied, and the paths this call
     * wrote, for the caller to remove when it cannot keep them.
     *
     * @return array{values: array<string, mixed>, missing: list<string>, written: list<string>}
     */
    public function copy(Zaak $zaak, OrganiserUser $user, Organisation $organisation): array
    {
        $this->written = [];
        $none = ['values' => [], 'missing' => [], 'written' => []];

        $uploads = FormUploadFiles::uploadsInValues($zaak->form_state_snapshot['values'] ?? null);
        $directory = FormUploadFiles::directoryOf($organisation);

        if ($uploads === [] || $directory === null
            || (int) $zaak->organisation_id !== (int) $organisation->id
            || ! $user->can('view', $zaak)) {
            return $none;
        }

        try {
            return $this->copyUploads($zaak, $user, $uploads, $directory);
        } catch (Throwable $exception) {
            // Not a single file that failed (those are handled per file) but
            // something unexpected: nothing half-written stays behind, and the
            // concept is still created, with every attachment to be added again.
            report($exception);
            $this->removeWritten();

            return [
                'values' => [],
                'missing' => array_values(array_unique(array_column($uploads, 'name'))),
                'written' => [],
            ];
        }
    }

    /**
     * @param  array<string, array{name: string, field: string, multiple: bool}>  $uploads
     * @return array{values: array<string, mixed>, missing: list<string>, written: list<string>}
     */
    private function copyUploads(Zaak $zaak, OrganiserUser $user, array $uploads, string $directory): array
    {
        try {
            $assigned = $this->documentsPerUpload($zaak, $user, $uploads);
        } catch (Throwable $exception) {
            // The documents could not be listed: only what is still on disk
            // can be copied.
            report($exception);
            $assigned = [];
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');
        $sourceDirectory = FormUploadFiles::directoryOf($zaak->organisation);
        $values = [];
        $missing = [];

        foreach ($uploads as $sourcePath => $upload) {
            $document = $assigned[$sourcePath] ?? null;

            $newPath = match (true) {
                $document === false => null,
                $document instanceof Informatieobject => $this->writeFromDocument($zaak, $document, $upload['name'], $directory, $disk),
                default => $this->writeFromLocalCopy($sourcePath, $sourceDirectory, $upload['name'], $directory, $disk),
            };

            if ($newPath === null) {
                $missing[] = $upload['name'];

                continue;
            }

            $field = $upload['field'];
            if ($upload['multiple']) {
                $values[$field][] = $newPath;
                $values["{$field}_namen"][$newPath] = $upload['name'];
            } else {
                $values[$field] = $newPath;
                $values["{$field}_namen"] = $upload['name'];
            }
        }

        return [
            'values' => $values,
            'missing' => array_values(array_unique($missing)),
            'written' => $this->written,
        ];
    }

    /**
     * Which document of the zaak belongs to which uploaded file of the source
     * snapshot. An upload without an entry has no document (it may still be on
     * disk); false marks an upload that cannot be told apart from another one
     * and is therefore not copied.
     *
     * @param  array<string, array{name: string, field: string, multiple: bool}>  $uploads
     * @return array<string, Informatieobject|false> source path => document
     */
    private function documentsPerUpload(Zaak $zaak, OrganiserUser $user, array $uploads): array
    {
        if (! $zaak->zgw_zaak_url) {
            return [];
        }

        // What this organiser may open today, nothing more: the vertrouwelijkheid
        // filter of the role is applied here explicitly, because the documents of
        // a zaak are read without it outside a web request.
        /** @var Collection<string, Informatieobject> $visible */
        $visible = $zaak->filterDocumentenForRole($zaak->documenten, Role::Organiser)
            ->filter(fn (Informatieobject $document): bool => $document->isZichtbaar()
                && $zaak->organiserCanOpenDocument($user, $document))
            ->keyBy('uuid');

        // The fields each original file name appears in.
        $fieldsByName = [];
        foreach ($uploads as $upload) {
            $fieldsByName[$upload['name']][$upload['field']] = true;
        }

        $candidates = [];
        foreach ($this->attachmentDocuments($zaak, $visible, $fieldsByName) as $uuid => $field) {
            $document = $visible->get($uuid);
            if ($document === null) {
                continue;
            }

            $name = $document->bestandsnaam;
            $fields = array_keys($fieldsByName[$name] ?? []);

            if ($field === null) {
                if ($fields === []) {
                    continue;
                }
                // A name in more than one field cannot be placed.
                $field = count($fields) === 1 ? $fields[0] : '';
            } elseif (! in_array($field, $fields, true)) {
                continue;
            }

            $candidates[$field][$name][] = $document;
        }

        $assigned = [];
        $groups = [];
        foreach ($uploads as $sourcePath => $upload) {
            $groups[$upload['field']][$upload['name']][] = $sourcePath;
        }

        foreach ($groups as $field => $byName) {
            foreach ($byName as $name => $sourcePaths) {
                $documents = $candidates[$field][$name] ?? [];
                $ambiguous = count($fieldsByName[$name]) > 1 || count($documents) > count($sourcePaths);

                foreach ($sourcePaths as $index => $sourcePath) {
                    if ($ambiguous) {
                        $assigned[$sourcePath] = false;
                    } elseif (isset($documents[$index])) {
                        $assigned[$sourcePath] = $documents[$index];
                    }
                }
            }
        }

        return $assigned;
    }

    /**
     * The documents that were delivered through the form's file upload fields,
     * each with the field it came from when that was recorded.
     *
     * Recognised through the entries the submission jobs log per uploaded
     * document. Recent entries name the field; older ones do not, and then an
     * attachment is told from the application PDF by its title, which the
     * attachment upload sets to the file name. A zaak without any such entry
     * falls back to the file names in the source snapshot, never taking the
     * application PDF.
     *
     * @param  Collection<string, Informatieobject>  $visible
     * @param  array<string, array<string, true>>  $fieldsByName
     * @return array<string, string|null> document uuid => field, null when to be found by name
     */
    private function attachmentDocuments(Zaak $zaak, Collection $visible, array $fieldsByName): array
    {
        $entries = $zaak->organiser_user_id
            ? Activity::query()
                ->where('log_name', 'document')
                ->where('event', 'created')
                ->where('subject_type', $zaak->getMorphClass())
                ->where('subject_id', $zaak->getKey())
                ->where('causer_id', $zaak->organiser_user_id)
                ->get()
                ->reject(fn (Activity $activity): bool => $activity->properties->has('vertrouwelijkheidaanduiding'))
            : collect();

        $documents = [];

        $withSource = $entries->filter(fn (Activity $activity): bool => $activity->properties->get('source') === UploadFormBijlagenToZGW::ACTIVITY_SOURCE);
        if ($withSource->isNotEmpty()) {
            foreach ($withSource as $activity) {
                $uuid = $activity->properties->get('document_uuid');
                $field = $activity->properties->get('form_field');
                if (is_string($uuid) && $uuid !== '' && is_string($field) && $field !== '') {
                    $documents[$uuid] = $field;
                }
            }

            return $documents;
        }

        if ($entries->isNotEmpty()) {
            foreach ($entries as $activity) {
                $uuid = $activity->properties->get('document_uuid');
                $filename = $activity->properties->get('filename');
                if (is_string($uuid) && $uuid !== '' && is_string($filename)
                    && $filename !== UploadSubmissionPdfToZGW::FILE_NAME
                    && $activity->properties->get('titel') === $filename) {
                    $documents[$uuid] = null;
                }
            }

            return $documents;
        }

        foreach ($visible as $uuid => $document) {
            if ($document->bestandsnaam !== UploadSubmissionPdfToZGW::FILE_NAME && isset($fieldsByName[$document->bestandsnaam])) {
                $documents[(string) $uuid] = null;
            }
        }

        return $documents;
    }

    private function writeFromDocument(Zaak $zaak, Informatieobject $document, string $name, string $directory, FilesystemAdapter $disk): ?string
    {
        $recordedSize = $document->bestandsomvang();
        if ($recordedSize !== null && $recordedSize > self::MAX_BYTES) {
            return null;
        }

        // The Documenten API allows a document without content (no file, or a
        // file still being uploaded in parts). There is nothing to download, so
        // the file is named as not copied, without an error to report.
        if ($document->inhoud === null) {
            return null;
        }

        try {
            $content = ZgwResource::downloadByUrl($zaak->zgwConnectionName(), $document->inhoud);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if (strlen($content) > self::MAX_BYTES || ($recordedSize !== null && $recordedSize !== strlen($content))) {
            return null;
        }

        $path = $this->newPath($directory, $name);
        $disk->put($path, $content);
        unset($content);

        return $this->keepIfAllowed($path, $name, $disk);
    }

    private function writeFromLocalCopy(string $sourcePath, ?string $sourceDirectory, string $name, string $directory, FilesystemAdapter $disk): ?string
    {
        if (! FormUploadFiles::isInside($sourcePath, $sourceDirectory) || ! $disk->exists($sourcePath)) {
            return null;
        }

        if ($disk->size($sourcePath) > self::MAX_BYTES) {
            return null;
        }

        // A copy of its own: the source path stays with the source zaak.
        $path = $this->newPath($directory, $name);
        $disk->copy($sourcePath, $path);

        return $this->keepIfAllowed($path, $name, $disk);
    }

    /**
     * The same content check as for a file uploaded through the form; the
     * format recorded in the Documenten API is not trusted.
     */
    private function keepIfAllowed(string $path, string $name, FilesystemAdapter $disk): ?string
    {
        $this->written[] = $path;

        if (DocumentUploadType::storedFileIsAllowed($disk->path($path), (string) $disk->mimeType($path), $name)) {
            return $path;
        }

        $disk->delete($path);
        $this->written = array_values(array_diff($this->written, [$path]));

        return null;
    }

    /**
     * A generated name in the organisation's upload directory, never the file
     * name from the Documenten API, keeping only a plain extension.
     */
    private function newPath(string $directory, string $name): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $extension = preg_match('/^[a-z0-9]{1,10}$/', $extension) === 1 ? '.'.$extension : '';

        $path = $directory.Str::ulid().$extension;

        if (! FormUploadFiles::isInside($path, $directory)) {
            throw new \LogicException('A generated upload path left the upload directory.');
        }

        return $path;
    }

    private function removeWritten(): void
    {
        if ($this->written !== []) {
            Storage::disk('local')->delete($this->written);
        }

        $this->written = [];
    }
}
