<?php

declare(strict_types=1);

namespace App\Jobs\Submit;

use App\Models\Zaak;
use App\Services\Zgw\ZaaktypeBlueprint;
use App\Services\Zgw\ZgwConnectionConfig;
use App\Services\Zgw\ZgwResource;
use App\Support\Uploads\DocumentUploadType;
use App\Support\Uploads\FormUploadFiles;
use App\ValueObjects\ZGW\Informatieobject;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Woweb\Zgw\Facades\Zgw;

/**
 * Uploads every file the organiser attached through a file upload field of
 * the form as a zaakinformatieobject. Per file: one POST to
 * enkelvoudiginformatieobjecten and one POST to zaakinformatieobjecten (the
 * same pattern as UploadDocumentAction).
 *
 * The file upload fields come from {@see FormUploadFiles::inValues()}, so a
 * file upload that is added to the form is picked up by this job automatically.
 *
 * Each local file is removed once it has been uploaded and linked to the zaak.
 */
final class UploadFormBijlagenToZGW implements ShouldQueue
{
    use Queueable;

    /**
     * The 'source' property of the activity entry written per uploaded file.
     */
    public const ACTIVITY_SOURCE = 'form_upload';

    public function __construct(public readonly Zaak $zaak) {}

    public function handle(): void
    {
        if (! $this->zaak->zgw_zaak_url) {
            Log::warning('UploadFormBijlagenToZGW: zaak heeft geen ZGW-url', [
                'zaak_id' => $this->zaak->id,
            ]);

            return;
        }

        $values = $this->zaak->form_state_snapshot['values'] ?? [];
        if (! is_array($values) || $values === []) {
            return;
        }

        // Flat map of stored path => original file name, read from the file
        // upload fields of the snapshot.
        $uploads = FormUploadFiles::uploadsInValues($values);
        $bestandPaden = array_map(static fn (array $upload): string => $upload['name'], $uploads);

        if ($bestandPaden === []) {
            return;
        }

        // De waarden komen ongevalideerd uit form_state_snapshot: de submit-
        // flow dehydrateert via getStateSnapshot() en draait dus géén
        // FileUpload-validatie. Een organisator kan daardoor een willekeurig
        // pad in de state injecteren dat naar de upload-map van een andere
        // organisatie wijst. We dwingen hier daarom twee checks af:
        //   1. Containment: het pad moet binnen de upload-map van DEZE zaak
        //      z'n organisatie liggen (event-form-uploads/<org_id>/...).
        //   2. Bestandstype: het MIME-type moet op de document-allowlist staan
        //      (blokkeert o.a. executables/scripts) — de check die normaal in
        //      de form-request had moeten draaien.
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');
        $toegestanePrefix = FormUploadFiles::directoryOf($this->zaak->organisation);
        /** @var array<string, string> $aanwezig  pad => originele naam */
        $aanwezig = [];
        foreach ($bestandPaden as $pad => $origineleNaam) {
            if (! FormUploadFiles::isInside($pad, $toegestanePrefix)) {
                Log::critical('UploadFormBijlagenToZGW: bijlage-pad buiten de eigen upload-map geweigerd', [
                    'zaak_id' => $this->zaak->id,
                    'organisation_uuid' => $this->zaak->organisation?->uuid,
                    'pad' => $pad,
                ]);

                continue;
            }
            if (! $disk->exists($pad)) {
                Log::warning('UploadFormBijlagenToZGW: bijlage ontbreekt op disk', [
                    'zaak_id' => $this->zaak->id,
                    'pad' => $pad,
                ]);

                continue;
            }
            $mime = (string) $disk->mimeType($pad);
            if (! DocumentUploadType::storedFileIsAllowed($disk->path($pad), $mime, $origineleNaam)) {
                Log::warning('UploadFormBijlagenToZGW: bijlage met niet-toegestaan bestandstype geweigerd', [
                    'zaak_id' => $this->zaak->id,
                    'pad' => $pad,
                    'mime' => $mime,
                ]);

                continue;
            }
            $aanwezig[$pad] = $origineleNaam;
        }
        if ($aanwezig === []) {
            return;
        }

        $informatieobjecttype = $this->resolveInformatieobjecttype();
        $connectionName = $this->zaak->zgwConnectionName();
        $connection = Zgw::connection($connectionName);

        $heldByDrafts = null;
        foreach ($aanwezig as $pad => $bestandsnaam) {
            $content = (string) $disk->get($pad);

            $info = new Informatieobject(...ZgwResource::ensureUuid($connection->documenten()->enkelvoudiginformatieobjecten()->store([
                'bronorganisatie' => $this->zaak->openzaak->bronorganisatie,
                'creatiedatum' => now()->format('Y-m-d'),
                'vertrouwelijkheidaanduiding' => ZgwConnectionConfig::systemUploadDefault($connectionName),
                'titel' => $bestandsnaam,
                'auteur' => $this->zaak->organiserUser->name ?? 'Organisator',
                'taal' => 'dut',
                'bestandsnaam' => $bestandsnaam,
                'bestandsomvang' => strlen($content),
                'formaat' => DocumentUploadType::determineFormaat($pad, $bestandsnaam) ?: 'application/octet-stream',
                'inhoud' => base64_encode($content),
                'informatieobjecttype' => $informatieobjecttype,
                'indicatieGebruiksrecht' => false,
                'status' => Informatieobject::STATUS_DEFINITIEF,
            ])));

            $connection->zaken()->zaakinformatieobjecten()->store([
                'zaak' => $this->zaak->zgw_zaak_url,
                'informatieobject' => $info->url,
            ]);

            activity('document')
                ->event('created')
                ->causedBy($this->zaak->organiserUser)
                ->performedOn($this->zaak)
                ->withProperties([
                    'document_uuid' => $info->uuid,
                    'filename' => $info->bestandsnaam,
                    'titel' => $info->titel,
                    // Which form field the file came from, so a later copy of
                    // this application can put it back into the same field.
                    'form_field' => $uploads[$pad]['field'],
                    'source' => self::ACTIVITY_SOURCE,
                ])
                ->log(__('activity/event.created'));

            // The file now lives in the Documenten API, is linked to the zaak,
            // and the entry that marks it as delivered with the application is
            // written, so the local copy has served its purpose. It is removed
            // per file and only after all three: a failure before this point
            // leaves the file in place for the retry, and a retry after a later
            // file failed does not upload this one a second time. A concept
            // that still holds the same path (copied from an earlier zaak)
            // keeps the file.
            $heldByDrafts ??= $this->zaak->organisation_id !== null
                ? FormUploadFiles::heldByDrafts($this->zaak->organisation_id)
                : [];
            if (! isset($heldByDrafts[$pad])) {
                $disk->delete($pad);
            }
        }

        $this->zaak->clearZgwCache();
    }

    /**
     * Resolve the informatieobjecttype for attachments via the blueprint:
     * the mapped bijlage-type when configured, otherwise the type whose
     * omschrijving contains "bijlage" (case-insensitive), otherwise the first.
     */
    private function resolveInformatieobjecttype(): string
    {
        $types = $this->zaak->document_types;
        if (! $types || $types->isEmpty()) {
            throw new RuntimeException(
                'Geen informatieobjecttype gevonden voor zaaktype '
                .($this->zaak->zaaktype->id ?? '?')
                .' — kan bijlagen niet uploaden.'
            );
        }

        $mapping = $this->zaak->zaaktypeMapping();
        $chosen = ZaaktypeBlueprint::bijlageInformatieobjecttype($mapping, $types);

        if (! $chosen || ! $chosen->url) {
            throw new RuntimeException(
                'Geen informatieobjecttype gevonden voor zaaktype '
                .($this->zaak->zaaktype->id ?? '?')
                .' — kan bijlagen niet uploaden.'
            );
        }

        return (string) $chosen->url;
    }
}
