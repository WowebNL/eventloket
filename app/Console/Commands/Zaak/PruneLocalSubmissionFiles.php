<?php

declare(strict_types=1);

namespace App\Console\Commands\Zaak;

use App\EventForm\Persistence\Draft;
use App\Jobs\Submit\UploadSubmissionPdfToZGW;
use App\Models\Organisation;
use App\Models\Zaak;
use App\Services\Zgw\ZgwResource;
use App\Support\Uploads\FormUploadFiles;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Throwable;
use Woweb\Zgw\Exceptions\ApiRequestException;
use Woweb\Zgw\Facades\Zgw;

/**
 * Clears out the local copies of submission files that were left behind after
 * their upload to the Documenten API, from before the upload jobs removed
 * them themselves.
 *
 * Looks at two places on the local disk: the form attachments under
 * `event-form-uploads/` and the generated application PDFs under
 * `zaken/{zaak id}/`. A file is only removed when that is shown to be safe:
 *
 * - it belongs to a submitted zaak, and the zaak's documents in the Documenten
 *   API hold a document with the same file name and the same size; or
 * - nothing refers to it: no concept, no zaak, and it is older than a day, so
 *   an upload that is still being saved into a concept is left alone.
 *
 * Everything else stays and is reported: files of concepts that are still
 * open, files that could not be found in the Documenten API, and any doubtful
 * case. Without --force nothing is removed and the command only reports what
 * it would do.
 */
class PruneLocalSubmissionFiles extends Command
{
    protected $signature = 'zaak:prune-local-submission-files
        {--force : Actually remove the files; without it the command only reports}';

    protected $description = 'Remove local copies of submission files that are in the Documenten API, or that nothing refers to.';

    private const MIN_ORPHAN_AGE_HOURS = 24;

    private const REMOVE_IN_ZGW = 'removed: in the Documenten API';

    private const REMOVE_ORPHAN = 'removed: not referred to';

    private const KEEP_DRAFT = 'kept: held by an open concept';

    private const KEEP_NOT_IN_ZGW = 'kept: not found in the Documenten API';

    private const KEEP_RECENT = 'kept: not referred to, but less than a day old';

    private const KEEP_DOUBT = 'kept: doubtful';

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, list<array{name: string, size: int|null}>|null> zaak id => documents, null when unreadable */
    private array $documentsByZaak = [];

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $disk = Storage::disk('local');
        $orphanCutoff = now()->subHours(self::MIN_ORPHAN_AGE_HOURS)->getTimestamp();

        foreach ([self::REMOVE_IN_ZGW, self::REMOVE_ORPHAN, self::KEEP_DRAFT, self::KEEP_NOT_IN_ZGW, self::KEEP_RECENT, self::KEEP_DOUBT] as $category) {
            $this->counts[$category] = 0;
        }

        $heldByDrafts = $this->pathsHeldByDrafts();
        $heldByZaken = $this->pathsHeldByZaken();

        foreach ($disk->allFiles(FormUploadFiles::DIRECTORY) as $path) {
            [$category, $reason] = $this->judgeUpload($disk, $path, $heldByDrafts, $heldByZaken, $orphanCutoff);
            $this->settle($disk, $path, $category, $reason, $force);
        }

        foreach ($disk->allFiles('zaken') as $path) {
            [$category, $reason] = $this->judgeSubmissionPdf($disk, $path, $orphanCutoff);
            $this->settle($disk, $path, $category, $reason, $force);

            if ($force && $this->isRemoval($category) && $disk->files(dirname($path)) === [] && $disk->directories(dirname($path)) === []) {
                $disk->deleteDirectory(dirname($path));
            }
        }

        $this->newLine();
        $this->table(['Category', 'Files'], collect($this->counts)->map(fn (int $count, string $category) => [$category, $count])->values()->all());

        $this->info($force
            ? 'Done; the files counted as removed are gone.'
            : 'Dry run: nothing was removed. Run again with --force to remove the files counted as removed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, true>  $heldByDrafts
     * @param  array<string, list<array{id: string, hoofdzaak_id: string|null, directory: string|null, name: string}>>  $heldByZaken
     * @return array{0: string, 1: string}
     */
    private function judgeUpload(Filesystem $disk, string $path, array $heldByDrafts, array $heldByZaken, int $orphanCutoff): array
    {
        if (isset($heldByDrafts[$path])) {
            return [self::KEEP_DRAFT, ''];
        }

        if (! isset($heldByZaken[$path])) {
            return $disk->lastModified($path) < $orphanCutoff
                ? [self::REMOVE_ORPHAN, '']
                : [self::KEEP_RECENT, ''];
        }

        // A deelzaak only holds a copy of its hoofdzaak's snapshot; the upload
        // was done for the hoofdzaak, so that is where the document has to be.
        $owners = array_values(array_filter($heldByZaken[$path], fn (array $zaak): bool => $zaak['hoofdzaak_id'] === null));
        if ($owners === []) {
            return [self::KEEP_DOUBT, 'only held by deelzaken'];
        }

        // The upload job only takes files from the zaak's own organisation, so a
        // path elsewhere never reached the Documenten API through this zaak.
        foreach ($owners as $owner) {
            if (! FormUploadFiles::isInside($path, $owner['directory'])) {
                return [self::KEEP_DOUBT, "outside the upload directory of zaak {$owner['id']}"];
            }
        }

        $size = $disk->size($path);

        // Held by more than one zaak (a zaak submitted from a copy of another):
        // the file goes only when every one of them has it.
        foreach ($owners as $owner) {
            $verdict = $this->zgwHolds($owner['id'], $owner['name'], $size);
            if ($verdict !== self::REMOVE_IN_ZGW) {
                return [$verdict, "zaak {$owner['id']}"];
            }
        }

        return [self::REMOVE_IN_ZGW, ''];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function judgeSubmissionPdf(Filesystem $disk, string $path, int $orphanCutoff): array
    {
        $segments = explode('/', $path);
        if (count($segments) !== 3 || $segments[2] !== UploadSubmissionPdfToZGW::FILE_NAME) {
            return [self::KEEP_DOUBT, 'unexpected file'];
        }

        $zaakId = $segments[1];
        if (! Zaak::withTrashed()->whereKey($zaakId)->exists()) {
            return $disk->lastModified($path) < $orphanCutoff
                ? [self::REMOVE_ORPHAN, '']
                : [self::KEEP_RECENT, ''];
        }

        $verdict = $this->zgwHolds($zaakId, UploadSubmissionPdfToZGW::FILE_NAME, $disk->size($path));

        return [$verdict, $verdict === self::REMOVE_IN_ZGW ? '' : "zaak {$zaakId}"];
    }

    /**
     * Whether the zaak's documents in the Documenten API hold a document with
     * this file name and this size. Returns the category for the file.
     */
    private function zgwHolds(string $zaakId, string $name, int $size): string
    {
        $documents = $this->documentsOf($zaakId);
        if ($documents === null) {
            return self::KEEP_DOUBT;
        }

        foreach ($documents as $document) {
            if ($document['name'] === $name && $document['size'] === $size) {
                return self::REMOVE_IN_ZGW;
            }
        }

        return self::KEEP_NOT_IN_ZGW;
    }

    /**
     * The file name and size of every document linked to the zaak, or null
     * when the zaak is not submitted or its documents could not be read.
     *
     * @return list<array{name: string, size: int|null}>|null
     */
    private function documentsOf(string $zaakId): ?array
    {
        if (array_key_exists($zaakId, $this->documentsByZaak)) {
            return $this->documentsByZaak[$zaakId];
        }

        $zaak = Zaak::withTrashed()->find($zaakId);
        if ($zaak === null || ! $zaak->zgw_zaak_url) {
            return $this->documentsByZaak[$zaakId] = null;
        }

        try {
            $connectionName = $zaak->zgwConnectionName();
            $links = Zgw::connection($connectionName)->zaken()->zaakinformatieobjecten()->index(['zaak' => $zaak->zgw_zaak_url]);

            $documents = [];
            foreach ($links as $link) {
                $document = ZgwResource::byUrl($connectionName, (string) $link['informatieobject']);
                $documents[] = [
                    'name' => (string) ($document['bestandsnaam'] ?? ''),
                    'size' => isset($document['bestandsomvang']) ? (int) $document['bestandsomvang'] : null,
                ];
            }
        } catch (Throwable $exception) {
            // Class and status only: a message can carry urls or response text.
            $status = $exception instanceof ApiRequestException ? ' ['.$exception->getResponse()->status().']' : '';
            $this->warn("Could not read the documents of zaak {$zaakId}: ".class_basename($exception).$status);

            return $this->documentsByZaak[$zaakId] = null;
        }

        return $this->documentsByZaak[$zaakId] = $documents;
    }

    private function settle(Filesystem $disk, string $path, string $category, string $reason, bool $force): void
    {
        $this->counts[$category]++;

        if ($this->isRemoval($category)) {
            if ($force) {
                $disk->delete($path);
            }

            return;
        }

        // Only what stays is listed, so it can be looked into. Older uploads
        // were stored under their original file name, which can be personal
        // data, so by default a file is only named by a short hash of its
        // path; -v prints the path itself.
        if ($category !== self::KEEP_DRAFT) {
            $label = $this->output->isVerbose() ? $path : 'file '.substr(hash('sha256', $path), 0, 12);
            $this->line("  {$category}: {$label}".($reason !== '' ? " ({$reason})" : ''));
        }
    }

    private function isRemoval(string $category): bool
    {
        return $category === self::REMOVE_IN_ZGW || $category === self::REMOVE_ORPHAN;
    }

    /**
     * @return array<string, true>
     */
    private function pathsHeldByDrafts(): array
    {
        $held = [];
        foreach (Draft::query()->select(['id', 'state'])->lazyById(100) as $draft) {
            foreach (array_keys(FormUploadFiles::inValues($draft->state['values'] ?? null)) as $path) {
                $held[$path] = true;
            }
        }

        return $held;
    }

    /**
     * Each path held by a zaak, with the zaak and the original file name it
     * was uploaded under.
     *
     * @return array<string, list<array{id: string, hoofdzaak_id: string|null, directory: string|null, name: string}>>
     */
    private function pathsHeldByZaken(): array
    {
        $held = [];
        $directories = [];
        $zaken = Zaak::withTrashed()
            ->whereNotNull('form_state_snapshot')
            ->select(['id', 'hoofdzaak_id', 'organisation_id', 'form_state_snapshot']);

        foreach ($zaken->lazyById(100) as $zaak) {
            /** @var Zaak $zaak */
            $uploads = FormUploadFiles::inValues($zaak->form_state_snapshot['values'] ?? null);
            if ($uploads === []) {
                continue;
            }

            $organisationId = $zaak->organisation_id;
            if ($organisationId !== null && ! array_key_exists($organisationId, $directories)) {
                $directories[$organisationId] = FormUploadFiles::directoryOf(Organisation::find($organisationId));
            }

            foreach ($uploads as $path => $name) {
                $held[$path][] = [
                    'id' => (string) $zaak->id,
                    'hoofdzaak_id' => $zaak->hoofdzaak_id !== null ? (string) $zaak->hoofdzaak_id : null,
                    'directory' => $organisationId !== null ? $directories[$organisationId] : null,
                    'name' => $name,
                ];
            }
        }

        return $held;
    }
}
