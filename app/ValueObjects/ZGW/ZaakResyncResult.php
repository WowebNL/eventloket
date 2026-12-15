<?php

declare(strict_types=1);

namespace App\ValueObjects\ZGW;

use App\Enums\ZaakResyncOutcome;
use App\Services\Zgw\ZaakResync;

/**
 * Outcome of reading one zaak again from its ZGW connection, see
 * {@see ZaakResync::run()}.
 *
 * It carries no eigenschap values: of the eigenschappen only the names of the
 * changed ones are kept, since those values can identify people. The status
 * and the resultaat are descriptions from the catalogus and are kept as is.
 */
final readonly class ZaakResyncResult
{
    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes  the changed status and resultaat fields
     *                                                                 ({@see ZaakResync::TRACKED_FIELDS}), old and new value
     * @param  list<string>  $changedEigenschappen  names of the other reference data fields that changed
     * @param  ?string  $statusName  the status after the read (null when the read failed)
     * @param  ?string  $resultaat  the resultaat after the read, null when the zaak is open in ZGW or the read failed
     * @param  ?string  $einddatum  the einddatum ZGW holds for the zaak
     * @param  ?int  $documentCount  number of documents linked to the zaak in ZGW, null when not counted
     * @param  ?int  $besluitCount  number of besluiten of the zaak in ZGW, null when not counted
     * @param  int  $notified  number of organiser users a status change notification was sent to
     * @param  ?string  $failure  why the zaak failed, without any response body
     */
    public function __construct(
        public string $zaakId,
        public ?string $publicId,
        public string $connection,
        public ZaakResyncOutcome $outcome,
        public array $changes = [],
        public array $changedEigenschappen = [],
        public ?string $statusName = null,
        public ?string $resultaat = null,
        public ?string $einddatum = null,
        public ?int $documentCount = null,
        public ?int $besluitCount = null,
        public int $notified = 0,
        public ?string $failure = null,
    ) {}

    public static function failed(string $zaakId, ?string $publicId, string $connection, string $failure): self
    {
        return new self($zaakId, $publicId, $connection, ZaakResyncOutcome::Failed, failure: $failure);
    }

    public function failedRead(): bool
    {
        return $this->outcome === ZaakResyncOutcome::Failed;
    }

    public function hasChanges(): bool
    {
        return $this->changes !== [] || $this->changedEigenschappen !== [];
    }

    /**
     * Whether ZGW holds a resultaat for the zaak, which is what makes a zaak
     * count as closed. False when the read failed: then it is unknown.
     */
    public function isClosedInZgw(): bool
    {
        return ! $this->failedRead() && $this->resultaat !== null && $this->resultaat !== '';
    }
}
