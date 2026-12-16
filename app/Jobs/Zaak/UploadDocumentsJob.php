<?php

declare(strict_types=1);

namespace App\Jobs\Zaak;

use App\Models\User;
use App\Models\Zaak;
use App\Notifications\ZaakOutcome;
use App\Services\Zgw\UploadDocumentTypeResolver;
use App\Services\Zgw\ZaakClosureReader;
use App\Services\Zgw\ZaakResync;
use App\Services\Zgw\ZgwResource;
use App\Support\Uploads\DocumentUploadType;
use App\ValueObjects\ZGW\Informatieobject;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use Woweb\Zgw\Connection\ZgwConnection;
use Woweb\Zgw\Exceptions\ApiRequestException;
use Woweb\Zgw\Facades\Zgw;

final class UploadDocumentsJob implements ShouldQueue
{
    use Queueable;

    /**
     * Refusals of the content itself (bad request, permission denied on the
     * zaak, conflict, too large, unsupported type, unprocessable), after which
     * the stored uploads are removed. 401 and 404 are not in here: they point
     * at the connection or the address, not at the files.
     */
    private const CONTENT_REFUSAL_STATUSES = [400, 403, 409, 413, 415, 422];

    /**
     * @param  array<int, array{path: string, titel: string, original_name: string, informatieobjecttype: string}>  $files
     */
    public function __construct(
        public readonly Zaak $zaak,
        public readonly array $files,
        public readonly string $vertrouwelijkheidaanduiding,
        public readonly int $userId,
    ) {}

    public function handle(): void
    {
        // The zaak can have been closed between queueing and running this job.
        // A closed zaak takes no new documents, and creating the document first
        // would leave it in the Documenten API without a zaak once the link is
        // refused. The stored uploads only exist to be sent, so they go too.
        if ($this->zaak->isClosed()) {
            Log::warning('UploadDocumentsJob: zaak is closed, documents not uploaded', [
                'zaak_id' => $this->zaak->id,
                'count' => count($this->files),
            ]);

            foreach ($this->files as $file) {
                $path = (string) ($file['path'] ?? '');
                if ($path !== '') {
                    Storage::delete($path);
                }
            }

            return;
        }

        if ($this->closedInZaaksysteem()) {
            return;
        }

        $user = User::find($this->userId);
        $connection = Zgw::connection($this->zaak->zgwConnectionName());
        $count = count($this->files);
        $uploaded = [];

        // Roles that do not pick a documenttype get the one the koppeling
        // configures, whatever the queued payload carries.
        $defaultInformatieobjecttype = UploadDocumentTypeResolver::isChosenByUser($user?->role)
            ? null
            : UploadDocumentTypeResolver::defaultFor($this->zaak);

        foreach (array_values($this->files) as $index => $file) {
            $path = (string) ($file['path'] ?? '');
            if ($path === '' || ! Storage::exists($path)) {
                Log::warning('UploadDocumentsJob: bestand ontbreekt op disk', [
                    'zaak_id' => $this->zaak->id,
                    'path' => $path,
                ]);

                continue;
            }

            // The upload field checked the file; this is the second check,
            // on the stored bytes, before anything is sent.
            if (! DocumentUploadType::storedUploadIsAllowed($path, $file['original_name'] ?? null)) {
                Log::warning('UploadDocumentsJob: file type not allowed, document not uploaded', [
                    'zaak_id' => $this->zaak->id,
                    'path' => $path,
                ]);
                Storage::delete($path);

                continue;
            }

            $formaat = DocumentUploadType::determineFormaat($path, $file['original_name'] ?? null);
            $bestandsnaam = DocumentUploadType::ensureFileNameHasExtension($file['original_name'] ?? '', $formaat);
            $titel = ($file['titel'] ?? '') !== '' ? $file['titel'] : pathinfo($bestandsnaam, PATHINFO_FILENAME);

            try {
                $informatieobject = new Informatieobject(...ZgwResource::ensureUuid($connection->documenten()->enkelvoudiginformatieobjecten()->store([
                    'bronorganisatie' => $this->zaak->openzaak->bronorganisatie,
                    'creatiedatum' => now()->format('Y-m-d'),
                    'vertrouwelijkheidaanduiding' => $this->vertrouwelijkheidaanduiding,
                    'titel' => $titel,
                    'auteur' => $user !== null ? $user->name : 'Onbekend',
                    'taal' => 'dut',
                    'bestandsnaam' => $bestandsnaam,
                    'bestandsomvang' => Storage::size($path),
                    'formaat' => $formaat,
                    'inhoud' => base64_encode((string) Storage::get($path)),
                    'informatieobjecttype' => $defaultInformatieobjecttype ?? $file['informatieobjecttype'],
                    'indicatieGebruiksrecht' => false,
                    'status' => Informatieobject::STATUS_DEFINITIEF,
                ])));
            } catch (Throwable $createError) {
                if (self::isPermanentRefusal($createError)) {
                    $this->giveUp($createError, $index, $uploaded);

                    return;
                }

                throw $createError;
            }

            try {
                $connection->zaken()->zaakinformatieobjecten()->store([
                    'zaak' => $this->zaak->openzaak->url,
                    'informatieobject' => $informatieobject->url,
                ]);
            } catch (Throwable $linkError) {
                // A refused link was certainly not created. After a time-out
                // or a server error it may have been created all the same, so
                // ask the API before treating the link as missing.
                $linked = self::isPermanentRefusal($linkError) ? false : $this->isLinked($connection, $informatieobject);

                if ($linked !== true) {
                    // Without the link the document is not part of the zaak,
                    // so remove it before a retry creates another one. When it
                    // is unknown whether the link exists, keep the document: a
                    // loose copy is better than removing a document the zaak
                    // refers to.
                    if ($linked === false) {
                        $this->removeUnlinkedDocument($connection, $informatieobject);
                    }

                    // A refusal gets the same answer on every attempt, and each
                    // attempt would create the document again first.
                    if (self::isPermanentRefusal($linkError)) {
                        $this->giveUp($linkError, $index, $uploaded);

                        return;
                    }

                    throw $linkError;
                }
            }

            Storage::delete($path);

            activity('document')
                ->event('created')
                ->causedBy($user)
                ->performedOn($this->zaak)
                ->withProperties([
                    'document_uuid' => $informatieobject->uuid,
                    'filename' => $informatieobject->bestandsnaam,
                    'titel' => $informatieobject->titel,
                    'vertrouwelijkheidaanduiding' => $informatieobject->vertrouwelijkheidaanduiding,
                ])
                ->log(__('activity/event.created'));

            $uploaded[] = $informatieobject;
        }

        Cache::forget("zaak.{$this->zaak->id}.documenten");

        if ($count > 1) {
            activity('document')
                ->event('multi_upload')
                ->causedBy($user)
                ->performedOn($this->zaak)
                ->withProperties(['count' => $count, 'uploaded' => count($uploaded)])
                ->log(__('activity/event.multi_upload', ['count' => $count]));
        }
    }

    /**
     * Whether the zaaksysteem closed the zaak, read live: the local copy can be
     * behind it when a notification did not arrive. A closed zaak takes no new
     * documents, and creating one first would leave it in the Documenten API
     * without a zaak. Then nothing is sent, the stored uploads go, the zaak is
     * read again so it shows as closed, and the uploader is told.
     *
     * When the zaak cannot be read, the upload goes ahead: the zaaksysteem
     * still refuses a document for a closed zaak, and that refusal is handled
     * below.
     */
    private function closedInZaaksysteem(): bool
    {
        try {
            $einddatum = app(ZaakClosureReader::class)->einddatum($this->zaak);
        } catch (Throwable) {
            return false;
        }

        if ($einddatum === null) {
            return false;
        }

        foreach ($this->files as $file) {
            $path = (string) ($file['path'] ?? '');
            if ($path !== '') {
                Storage::delete($path);
            }
        }

        try {
            app(ZaakResync::class)->run($this->zaak);
        } catch (Throwable $e) {
            report($e);
        }

        Log::warning('UploadDocumentsJob: zaak is closed in the zaaksysteem, documents not uploaded', [
            'zaak_id' => $this->zaak->id,
            'count' => count($this->files),
        ]);

        $count = count($this->files);
        User::find($this->userId)?->notify(new ZaakOutcome(
            __('shared/upload-documents.closed_in_zaaksysteem.title', ['zaak' => (string) $this->zaak->public_id]),
            trans_choice('shared/upload-documents.closed_in_zaaksysteem.body', $count, ['count' => $count]),
            ZaakOutcome::WARNING,
        ));

        return true;
    }

    /**
     * Stop for good after the Documenten or Zaken API refused a document or
     * its link. Retrying gets the same answer, and every attempt would create
     * a new document before it is refused again. So the job fails without
     * retries. Documents uploaded before the refusal stay.
     *
     * The stored uploads that were not sent only go when the API refused the
     * content itself: nothing will send them any more. On any other 4xx, such
     * as a 401 from a misconfigured connection or a 404, they stay, so they
     * can still be sent once that is fixed.
     *
     * @param  list<Informatieobject>  $uploaded
     */
    private function giveUp(Throwable $refusal, int $fromIndex, array $uploaded): void
    {
        $removeFiles = self::isContentRefusal($refusal);

        if ($removeFiles) {
            foreach (array_slice(array_values($this->files), $fromIndex) as $file) {
                $path = (string) ($file['path'] ?? '');
                if ($path !== '') {
                    Storage::delete($path);
                }
            }
        }

        if ($uploaded !== []) {
            Cache::forget("zaak.{$this->zaak->id}.documenten");
        }

        Log::warning('UploadDocumentsJob: the zaaksysteem refused a document, not retrying', [
            'zaak_id' => $this->zaak->id,
            'count' => count($this->files),
            'uploaded' => count($uploaded),
            'files_removed' => $removeFiles,
        ]);

        report($refusal);
        $this->fail($refusal);
    }

    /**
     * Whether the API refused the document or the link for what it holds, as
     * opposed to who sends it or where it is sent. Only then is sending the
     * same files again pointless.
     */
    private static function isContentRefusal(Throwable $e): bool
    {
        return $e instanceof ApiRequestException
            && in_array($e->getResponse()->status(), self::CONTENT_REFUSAL_STATUSES, true);
    }

    /**
     * A 4xx answer means the API refuses the document or the link as it is
     * sent, so it was not created. 408 (request timeout) and 429 (too many
     * requests) say "not now" and leave it open whether it was stored.
     */
    private static function isPermanentRefusal(Throwable $e): bool
    {
        if (! $e instanceof ApiRequestException) {
            return false;
        }

        $status = $e->getResponse()->status();

        return $status >= 400 && $status < 500 && ! in_array($status, [408, 429], true);
    }

    /**
     * Whether the document is linked to this zaak, or null when the API
     * cannot tell.
     */
    private function isLinked(ZgwConnection $connection, Informatieobject $informatieobject): ?bool
    {
        $zaakUrl = $this->zaak->openzaak->url;

        try {
            // Match on both urls instead of trusting the filter: a backend
            // that ignores a query parameter would otherwise report another
            // document's link as this one.
            return $connection->zaken()->zaakinformatieobjecten()->index([
                'zaak' => $zaakUrl,
                'informatieobject' => $informatieobject->url,
            ])->contains(fn (array $link): bool => ($link['informatieobject'] ?? null) === $informatieobject->url
                && ($link['zaak'] ?? null) === $zaakUrl);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Delete a document that was created but is not linked to the zaak. A
     * failure here is reported but never replaces the error of the link.
     */
    private function removeUnlinkedDocument(ZgwConnection $connection, Informatieobject $informatieobject): void
    {
        // Take the uuid from the url the document was created at, not from the
        // response body, so this can only ever remove that document.
        $uuid = basename((string) parse_url($informatieobject->url, PHP_URL_PATH));

        try {
            $connection->documenten()->enkelvoudiginformatieobjecten()->delete($uuid);
        } catch (Throwable $deleteError) {
            Log::warning('UploadDocumentsJob: could not remove a document that was not linked to the zaak', [
                'zaak_id' => $this->zaak->id,
                'document_uuid' => $uuid,
            ]);

            report($deleteError);
        }
    }
}
