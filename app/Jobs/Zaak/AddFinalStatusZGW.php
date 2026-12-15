<?php

namespace App\Jobs\Zaak;

use App\Services\Zgw\ZaakClosureReader;
use App\Services\Zgw\ZaaktypeBlueprint;
use App\ValueObjects\FinishZaakObject;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Woweb\Zgw\Data\Generated\Catalogi\StatusTypeData;
use Woweb\Zgw\Facades\Zgw;

/**
 * Sets the final status of a zaak that is being finished or withdrawn.
 *
 * A zaak that already has its final status is not given a second one: a
 * zaaksysteem refuses that, and some archive the zaak on its final status, so
 * a second one is certainly an error. That happens when a second chain runs
 * for the same zaak, or when the zaak was closed in the zaaksysteem itself.
 */
class AddFinalStatusZGW implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public FinishZaakObject $finishZaakObject) {}

    /**
     * Execute the job.
     */
    public function handle(ZaakClosureReader $reader): void
    {
        $zaak = $this->finishZaakObject->zaak;
        $state = $reader->read($zaak);

        // The einddatum is filled when the final status is recorded, so the
        // catalogus does not even have to be asked.
        if ($state->hasEinddatum()) {
            return;
        }

        $connection = Zgw::connection($zaak->zgwConnectionName());

        $statustypen = $connection->catalogi()->statustypen()->index(['zaaktype' => $zaak->openzaak->zaaktype])->collect();
        $mapping = $zaak->zaaktypeMapping();
        $eind = ZaaktypeBlueprint::eindStatustype($mapping, $statustypen);

        if (! $eind) {
            throw new RuntimeException(sprintf('Geen eind-statustype gevonden voor zaak %s.', $zaak->id));
        }

        $finalStatusType = StatusTypeData::from($eind);

        if ($state->hasStatustype((string) $finalStatusType->url)) {
            return;
        }

        $connection->zaken()->statussen()->store(array_merge($this->finishZaakObject->getPartialStatusData(), ['statustype' => (string) $finalStatusType->url]));
    }
}
