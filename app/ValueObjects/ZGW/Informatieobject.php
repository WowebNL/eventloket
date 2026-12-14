<?php

namespace App\ValueObjects\ZGW;

use Illuminate\Contracts\Support\Arrayable;

/** note: an informatieobject is a document */
class Informatieobject implements Arrayable
{
    /**
     * ZGW document status for a finalised document. We send this on every
     * document we push to a ZGW connection so behandelaars and downstream
     * systems treat our uploads as final rather than drafts.
     */
    public const STATUS_DEFINITIEF = 'definitief';

    /**
     * ZGW document status for a document that has been archived: its form and
     * content are frozen for archival purposes. It is emphatically not a
     * statement about availability, and the document stays retrievable until it
     * is actually destroyed or transferred (at which point it disappears from
     * the API on its own).
     */
    public const STATUS_GEARCHIVEERD = 'gearchiveerd';

    /**
     * The size in bytes the Documenten API records for the content, when it
     * sends one. Not a promoted property: it arrives among the other fields,
     * and an instance cached before it existed unserializes with null.
     */
    private ?int $bestandsomvang = null;

    public function __construct(
        public readonly string $uuid,
        public readonly string $url,
        public readonly string $creatiedatum,
        public readonly string $titel,
        public readonly string $vertrouwelijkheidaanduiding,
        public readonly string $auteur,
        public readonly string|int $versie,
        public readonly string $bestandsnaam,
        // The Documenten API allows this to be null: a document without a file,
        // or one whose file is still being uploaded in parts, has no content
        // url. Readers that download the content treat it as not retrievable.
        public readonly ?string $inhoud,
        // Optional in ZGW: OpenZaak returns an empty string, but some backends
        // (e.g. RX Mission) omit it or return null.
        public readonly ?string $beschrijving,
        public readonly string $informatieobjecttype,
        public readonly string $formaat,
        public readonly bool $locked,
        public readonly ?Besluit $besluit = null,
        public readonly ?string $status = null,
        // Added in Documenten API 1.5.0: the content is no longer valid, which
        // is independent of the status. Older API versions do not send it.
        public readonly ?bool $inhoudIsVervallen = null,
        ...$otherParams
    ) {
        $size = $otherParams['bestandsomvang'] ?? null;
        $this->bestandsomvang = is_numeric($size) ? (int) $size : null;
    }

    public function bestandsomvang(): ?int
    {
        return $this->bestandsomvang;
    }

    public function toArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'url' => $this->url,
            'creatiedatum' => $this->creatiedatum,
            'titel' => $this->titel,
            'vertrouwelijkheidaanduiding' => $this->vertrouwelijkheidaanduiding,
            'auteur' => $this->auteur,
            'versie' => $this->versie,
            'bestandsnaam' => $this->bestandsnaam,
            'inhoud' => $this->inhoud,
            'beschrijving' => $this->beschrijving,
            'informatieobjecttype' => $this->informatieobjecttype,
            'formaat' => $this->formaat,
            'locked' => $this->locked,
            'besluit' => $this->besluit?->toArray(),
            'status' => $this->status,
            'inhoudIsVervallen' => $this->readInhoudIsVervallen(),
        ];
    }

    /**
     * Whether this document may be shown to and notified about: it is
     * established (see isVastgesteld()) and its content has not expired. Who may
     * see it is a separate question, answered by the vertrouwelijkheidaanduiding
     * and the user's role.
     *
     * A document whose content has expired (inhoudIsVervallen) is hidden like a
     * draft, whatever its status: a definitief document can carry the flag as
     * well. A missing flag (API versions before 1.5.0) or false means not
     * expired.
     */
    public function isZichtbaar(): bool
    {
        return $this->isVastgesteld() && $this->readInhoudIsVervallen() !== true;
    }

    /**
     * Whether this document is established, judged on its status alone. This
     * also decides whether a besluit carrying it may be published, so a besluit
     * does not disappear when the content of its document later expires; the
     * expired document itself is left out through isZichtbaar().
     *
     * Allowlist: 'definitief', 'gearchiveerd', and documents without an explicit
     * status (our own uploads and legacy documents). The draft statuses
     * (in_bewerking, ter_vaststelling, concept) and any unknown or future status
     * stay hidden.
     *
     * 'gearchiveerd' is included deliberately. In the ZGW standard it marks a
     * document as frozen for archival purposes, not as unavailable; access is
     * governed by the vertrouwelijkheidaanduiding and authorisations, and a
     * document that may genuinely no longer be seen is destroyed or transferred
     * and then simply no longer returned by the API. Excluding it made every
     * document vanish the moment a zaak was closed on a backend that archives on
     * the final status (OneGround/RX Mission does this immediately), which hid
     * the permit and its attachments from the organiser exactly when they need
     * them, and from the behandelaar consulting a closed dossier.
     */
    public function isVastgesteld(): bool
    {
        return $this->status === null
            || $this->status === ''
            || $this->status === self::STATUS_DEFINITIEF
            || $this->status === self::STATUS_GEARCHIVEERD;
    }

    /**
     * Read through `??` because a document cached before this property existed
     * is restored without it, and reading an uninitialised property throws.
     */
    private function readInhoudIsVervallen(): ?bool
    {
        return $this->inhoudIsVervallen ?? null;
    }
}
