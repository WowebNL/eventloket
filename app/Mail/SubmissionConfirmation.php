<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\Role;
use App\Jobs\Submit\UploadSubmissionPdfToZGW;
use App\Models\Zaak;
use App\Services\Zgw\ZgwResource;
use App\ValueObjects\ZGW\Informatieobject;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

/**
 * Bevestigingsmail naar de organisator na een geslaagde submit.
 * Vervangt OF's `send_confirmation_email`-task: zelfde intent, eigen
 * layout. Stuurt — indien beschikbaar — het PDF-inzendingsbewijs mee
 * dat door `GenerateSubmissionPdf` is geschreven.
 */
class SubmissionConfirmation extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly Zaak $zaak) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf(
                'Bevestiging aanvraag %s (%s)',
                $this->zaak->reference_data->naam_evenement ?? 'evenement',
                $this->zaak->public_id ?? '',
            ),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.submission-confirmation',
            with: [
                'zaak' => $this->zaak,
                'reference' => $this->zaak->reference_data,
            ],
        );
    }

    /**
     * The application PDF written by `GenerateSubmissionPdf`.
     *
     * The local copy is removed by {@see UploadSubmissionPdfToZGW} once it is in
     * the Documenten API, and the two jobs run independently of each other, so
     * the mail can be built after that. It then takes the PDF from the zaak's
     * documents instead. The local file is read right here rather than when
     * the mail is rendered, so it cannot disappear in between.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $path = sprintf('zaken/%s/aanvraagformulier.pdf', $this->zaak->id);
        $disk = Storage::disk('local');

        $content = $disk->exists($path) ? $disk->get($path) : null;
        $content ??= $this->submissionPdfFromDocumentenApi();

        if ($content === null) {
            return [];
        }

        return [
            Attachment::fromData(static fn (): string => $content, sprintf('aanvraagformulier-%s.pdf', $this->zaak->public_id))
                ->withMime('application/pdf'),
        ];
    }

    /**
     * The uploaded application PDF of the zaak, or null when the zaak holds none
     * or the document has no content.
     *
     * The document is picked by the uuid that {@see UploadSubmissionPdfToZGW}
     * logged for it, never by its file name: another document on the zaak can
     * carry the same name. Without such an entry there is no fallback, and the
     * list is narrowed to what the organiser may see, because a queued job
     * reads the documents without the role filter of a web request.
     *
     * A failing read of the Documenten API is not caught: the job that sends
     * this mail then fails and is retried, instead of sending the mail without
     * the PDF it is meant to carry.
     */
    private function submissionPdfFromDocumentenApi(): ?string
    {
        if (! $this->zaak->zgw_zaak_url) {
            return null;
        }

        $uuid = $this->uploadedSubmissionPdfUuid();
        if ($uuid === null) {
            return null;
        }

        $document = $this->zaak
            ->filterDocumentenForRole($this->zaak->documenten, Role::Organiser)
            ->first(fn (Informatieobject $document): bool => $document->uuid === $uuid);

        if ($document === null) {
            return null;
        }

        if ($document->inhoud === null) {
            // The Documenten API allows a document without content (no file, or
            // a file still being uploaded in parts). There is nothing to
            // download, so the mail goes without the PDF, as when the zaak
            // holds none, instead of failing on every retry.
            Log::warning('SubmissionConfirmation: application PDF has no content to download', [
                'zaak_id' => $this->zaak->id,
                'uuid' => $uuid,
            ]);

            return null;
        }

        return ZgwResource::downloadByUrl($this->zaak->zgwConnectionName(), $document->inhoud);
    }

    /**
     * The uuid of the most recent application PDF upload logged for the zaak.
     * The submission entries carry no vertrouwelijkheidaanduiding property,
     * unlike a later upload through the upload action.
     */
    private function uploadedSubmissionPdfUuid(): ?string
    {
        $uuid = Activity::query()
            ->where('log_name', 'document')
            ->where('event', 'created')
            ->where('subject_type', $this->zaak->getMorphClass())
            ->where('subject_id', $this->zaak->getKey())
            ->orderByDesc('id')
            ->get()
            ->reject(fn (Activity $activity): bool => $activity->properties->has('vertrouwelijkheidaanduiding'))
            ->first(fn (Activity $activity): bool => data_get($activity->properties, 'filename') === UploadSubmissionPdfToZGW::FILE_NAME)
            ?->properties->get('document_uuid');

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }
}
