<?php

namespace App\ValueObjects\Archiving;

/**
 * The readable form of a selectielijst class: the number and name of the
 * resultaat ("1.1 Ingericht") and, when known, of the procestype it belongs to,
 * with the year of the selectielijst that procestype comes from.
 * Stored with a destruction list item so the report never depends on the
 * Selectielijst API being reachable when it is rendered.
 */
class SelectielijstReference
{
    public function __construct(
        public readonly string $resultaatNummer,
        public readonly string $resultaatNaam,
        public readonly ?int $procestypeNummer = null,
        public readonly ?string $procestypeNaam = null,
        public readonly ?int $procestypeJaar = null,
    ) {}

    /**
     * Snapshot attributes for a DestructionListItem. Without a reference all
     * columns are null, so the report falls back to the selectielijst URL.
     *
     * @return array<string, int|string|null>
     */
    public static function itemAttributes(?self $reference): array
    {
        return [
            'selectielijst_resultaat_nummer' => $reference?->resultaatNummer,
            'selectielijst_resultaat_naam' => $reference?->resultaatNaam,
            'selectielijst_procestype_nummer' => $reference?->procestypeNummer,
            'selectielijst_procestype_naam' => $reference?->procestypeNaam,
            'selectielijst_procestype_jaar' => $reference?->procestypeJaar,
        ];
    }
}
