<?php

namespace App\Http\Controllers;

use App\Enums\ZaakDocumentAccess;
use App\Http\Requests\DocumentRequest;
use App\Models\Users\AdvisorUser;
use App\Models\Users\OrganiserUser;
use App\Models\Zaak;
use App\Services\Zgw\ZgwResource;
use App\Support\Uploads\DocumentUploadType;
use App\ValueObjects\ZGW\Informatieobject;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

class DocumentController extends Controller
{
    public function __invoke(DocumentRequest $request, Zaak $zaak, string $documentuuid, ?string $type = 'view')
    {
        // documenten is already filtered to what the current role may see, so a
        // miss means either "no such document" or "not for this user". Both get a
        // 404: a 403 would confirm the document exists on this zaak.
        $document = $zaak->documenten->firstWhere('uuid', $documentuuid);

        abort_if($document === null, 404);

        // An advisor without access to the documents of the zaak may only open a
        // document that another tab shows them (an attachment in their own advice
        // question, or a besluit document). Anything else gets the same 404 as
        // an unknown document, for the reason given above.
        $user = $request->user();
        abort_if(
            $user instanceof AdvisorUser
                && $zaak->documentAccessFor($user) === ZaakDocumentAccess::None
                && ! $zaak->advisorCanOpenDocumentOutsideTab($user, $document),
            404,
        );

        // The same holds for an organiser who only sees the files delivered
        // with the application: a document that no screen shows them gets the
        // 404 of an unknown document, for every version.
        abort_if(
            $user instanceof OrganiserUser && ! $zaak->organiserCanOpenDocument($user, $document),
            404,
        );

        $validated = $request->validated();
        $requestedVersion = isset($validated['version']) ? (int) $validated['version'] : null;
        if ($requestedVersion !== null && $requestedVersion !== (int) $document->versie) {
            // get the specified version
            $document = new Informatieobject(...ZgwResource::showDocumentVersion($zaak->zgwConnectionName(), $documentuuid, $requestedVersion));

            // The current version already passed the visibility rule through
            // documenten; an older one has not. For the organiser who only sees
            // the application files, a draft or expired version is not found.
            abort_if(
                $user instanceof OrganiserUser
                    && $zaak->documentAccessFor($user) === ZaakDocumentAccess::SubmissionOnly
                    && ! $document->isZichtbaar(),
                404,
            );
        }

        $event = $type === 'download' ? 'download' : 'view';

        activity('document')
            ->event($event)
            ->causedBy(auth()->user())
            ->performedOn($zaak)
            ->withProperties([
                'document_uuid' => $documentuuid,
                'filename' => $document->bestandsnaam,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ])
            ->log(__('activity/event.'.$event));

        // Only trust the stored MIME type when it is on the upload allowlist;
        // anything else is served as a generic binary so disallowed content can
        // never be rendered under a permissive Content-Type.
        $mimeIsTrusted = DocumentUploadType::storedMimeTypeIsAllowed($document->formaat);
        $contentType = $mimeIsTrusted ? $document->formaat : 'application/octet-stream';

        // Viewing opens a PDF or a raster image in the browser; every other
        // type is a download. The response carries the stored file policy of
        // the SecurityHeaders middleware on top of this.
        $dispositionType = $type !== 'download' && DocumentUploadType::isInlineViewable($contentType)
            ? HeaderUtils::DISPOSITION_INLINE
            : HeaderUtils::DISPOSITION_ATTACHMENT;

        // Existing documents may have been stored without a file extension in
        // their bestandsnaam, which makes them impossible to open after download.
        // When we have a trusted MIME type we reconstruct a usable filename from it.
        $fileName = $mimeIsTrusted
            ? DocumentUploadType::ensureFileNameHasExtension($document->bestandsnaam, $document->formaat)
            : $document->bestandsnaam;

        return response(ZgwResource::downloadDocument($zaak->zgwConnectionName(), $documentuuid, $requestedVersion))->withHeaders([
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $dispositionType,
                $fileName,
                $this->asciiFileNameFallback($fileName),
            ),
            'Access-Control-Expose-Headers' => 'Content-Disposition',
            'Content-Type' => $contentType,
        ]);
    }

    /**
     * Builds an ASCII-only fallback filename for the Content-Disposition header.
     *
     * HTTP headers may only carry ASCII, so a bestandsnaam containing characters
     * such as "ö" makes {@see HeaderUtils::makeDisposition()} throw unless an ASCII
     * fallback is supplied. The full UTF-8 name is still sent via the RFC 6266
     * "filename*" field, so modern browsers keep the original characters; this
     * fallback is only used by legacy clients.
     */
    private function asciiFileNameFallback(string $fileName): string
    {
        // Transliterate accented characters (ö -> o), then strip anything Symfony
        // rejects in the fallback: non-printable ASCII, "%", and path separators.
        $fallback = Str::ascii($fileName);
        $fallback = (string) preg_replace('/[^\x20-\x7e]/', '', $fallback);
        $fallback = str_replace(['%', '/', '\\'], '', $fallback);
        $fallback = trim($fallback);

        return $fallback !== '' ? $fallback : 'document';
    }
}
