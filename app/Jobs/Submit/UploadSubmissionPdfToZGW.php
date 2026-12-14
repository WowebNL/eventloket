<?php

declare(strict_types=1);

namespace App\Jobs\Submit;

use App\Models\Zaak;
use App\Services\Zgw\ZaaktypeBlueprint;
use App\Services\Zgw\ZgwConnectionConfig;
use App\Services\Zgw\ZgwResource;
use App\ValueObjects\ZGW\Informatieobject;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Woweb\Zgw\Facades\Zgw;

/**
 * Upload het zojuist gegenereerde inzendingsbewijs (PDF) als
 * zaakinformatieobject naar OpenZaak. Behandelaars zien 'm dan onder
 * de "Bestanden"-tab van de zaak — net als documenten die ze zelf
 * uploaden via UploadDocumentAction.
 *
 * Wordt aan het einde van GenerateSubmissionPdf::handle() gedispatched
 * — als de PDF-write faalt slaan we deze stap automatisch over.
 *
 * The local file is removed once it has been uploaded and linked to the zaak.
 */
final class UploadSubmissionPdfToZGW implements ShouldQueue
{
    use Queueable;

    /**
     * The file name the application PDF carries in the Documenten API.
     */
    public const FILE_NAME = 'aanvraagformulier.pdf';

    /**
     * The 'source' property of the activity entry written for the upload.
     */
    public const ACTIVITY_SOURCE = 'application_pdf';

    public function __construct(public readonly Zaak $zaak) {}

    public function handle(): void
    {
        if (! $this->zaak->zgw_zaak_url) {
            Log::warning('UploadSubmissionPdfToZGW: zaak heeft geen ZGW-url', [
                'zaak_id' => $this->zaak->id,
            ]);

            return;
        }

        $path = sprintf('zaken/%s/aanvraagformulier.pdf', $this->zaak->id);
        if (! Storage::disk('local')->exists($path)) {
            // Geen PDF om te uploaden — een eerdere job heeft 'm niet
            // weggeschreven. Loggen en stilletjes terug; we willen geen
            // retry-storm op een ontbrekend bestand.
            Log::warning('UploadSubmissionPdfToZGW: PDF ontbreekt', [
                'zaak_id' => $this->zaak->id,
                'path' => $path,
            ]);

            return;
        }

        $content = (string) Storage::disk('local')->get($path);
        $informatieobjecttype = $this->resolveInformatieobjecttype();

        $connectionName = $this->zaak->zgwConnectionName();
        $connection = Zgw::connection($connectionName);
        $info = new Informatieobject(...ZgwResource::ensureUuid($connection->documenten()->enkelvoudiginformatieobjecten()->store([
            'bronorganisatie' => $this->zaak->openzaak->bronorganisatie,
            'creatiedatum' => now()->format('Y-m-d'),
            'vertrouwelijkheidaanduiding' => ZgwConnectionConfig::systemUploadDefault($connectionName),
            'titel' => 'Aanvraagformulier '.$this->zaak->reference_data->naam_evenement,
            'auteur' => 'Eventloket',
            'taal' => 'dut',
            'bestandsnaam' => self::FILE_NAME,
            'bestandsomvang' => strlen($content),
            'formaat' => 'application/pdf',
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
                'source' => self::ACTIVITY_SOURCE,
            ])
            ->log(__('activity/event.created'));

        $this->zaak->clearZgwCache();

        // The PDF now lives in the Documenten API and is linked to the zaak.
        // Removed only after the document cache was cleared, so a confirmation
        // mail that no longer finds the local file reads a document list that
        // already holds it (see SubmissionConfirmation::attachments()). A
        // failure before this point leaves the file in place for the retry.
        Storage::disk('local')->delete($path);
    }

    private function resolveInformatieobjecttype(): string
    {
        // The aanvraagformulier PDF uses its own blueprint slot, falling back
        // to the historical "first type" when none is configured.
        $mapping = $this->zaak->zaaktypeMapping();
        $chosen = ZaaktypeBlueprint::aanvraagInformatieobjecttype($mapping, $this->zaak->document_types);

        if (! $chosen || ! $chosen->url) {
            throw new RuntimeException(
                'Geen informatieobjecttype gevonden voor zaaktype '
                .($this->zaak->zaaktype->id ?? '?')
                .' — kan PDF niet uploaden.'
            );
        }

        return (string) $chosen->url;
    }
}
