<?php

declare(strict_types=1);

namespace App\Jobs\Zaak;

use App\Models\User;
use App\Models\Zaak;
use App\Services\Zgw\UploadDocumentTypeResolver;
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
use Woweb\Zgw\Facades\Zgw;

final class UploadDocumentsJob implements ShouldQueue
{
    use Queueable;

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

        $user = User::find($this->userId);
        $connection = Zgw::connection($this->zaak->zgwConnectionName());
        $count = count($this->files);
        $uploaded = [];

        // Roles that do not pick a documenttype get the one the koppeling
        // configures, whatever the queued payload carries.
        $defaultInformatieobjecttype = UploadDocumentTypeResolver::isChosenByUser($user?->role)
            ? null
            : UploadDocumentTypeResolver::defaultFor($this->zaak);

        foreach ($this->files as $file) {
            $path = (string) ($file['path'] ?? '');
            if ($path === '' || ! Storage::exists($path)) {
                Log::warning('UploadDocumentsJob: bestand ontbreekt op disk', [
                    'zaak_id' => $this->zaak->id,
                    'path' => $path,
                ]);

                continue;
            }

            $formaat = DocumentUploadType::determineFormaat($path, $file['original_name'] ?? null);
            $bestandsnaam = DocumentUploadType::ensureFileNameHasExtension($file['original_name'] ?? '', $formaat);
            $titel = ($file['titel'] ?? '') !== '' ? $file['titel'] : pathinfo($bestandsnaam, PATHINFO_FILENAME);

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

            try {
                $connection->zaken()->zaakinformatieobjecten()->store([
                    'zaak' => $this->zaak->openzaak->url,
                    'informatieobject' => $informatieobject->url,
                ]);
            } catch (Throwable $linkError) {
                // A document that is not linked to the zaak is not reachable
                // from Eventloket, and every retry of this job would create
                // another one. Remove it before the error is passed on.
                $this->removeUnlinkedDocument($connection, $informatieobject);

                throw $linkError;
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
     * Delete a document that was created but could not be linked to the zaak.
     * A failure here is reported but never replaces the error of the link.
     */
    private function removeUnlinkedDocument(ZgwConnection $connection, Informatieobject $informatieobject): void
    {
        try {
            $connection->documenten()->enkelvoudiginformatieobjecten()->delete($informatieobject->uuid);
        } catch (Throwable $deleteError) {
            Log::warning('UploadDocumentsJob: could not remove a document that was not linked to the zaak', [
                'zaak_id' => $this->zaak->id,
                'document_uuid' => $informatieobject->uuid,
                'error' => $deleteError->getMessage(),
            ]);

            report($deleteError);
        }
    }
}
