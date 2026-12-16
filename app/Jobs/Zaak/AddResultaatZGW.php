<?php

namespace App\Jobs\Zaak;

use App\Exceptions\ResultaatConflictException;
use App\Services\Zgw\ZaakClosureReader;
use App\ValueObjects\FinishZaakObject;
use App\ValueObjects\ZGW\ZaakClosureState;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Woweb\Zgw\Exceptions\ValidationException;
use Woweb\Zgw\Facades\Zgw;

/**
 * Records the resultaat of a zaak that is being finished or withdrawn.
 *
 * A zaak takes one resultaat, and the local copy can be behind the zaaksysteem:
 * a second chain for the same zaak, or a zaak that was closed in the zaaksysteem
 * itself. So the zaaksysteem is asked first. A resultaat of the same type is
 * what this job would have written, and the chain goes on. A resultaat of
 * another type is a real conflict: the job fails at once, without retries,
 * and nothing after it in the chain runs.
 */
class AddResultaatZGW implements ShouldQueue
{
    use Queueable;

    /**
     * The invalid parameter a zaaksysteem reports when the zaak already has a
     * resultaat. Open Zaak names the field, other implementations report it as
     * a non-field error. Only these count; any other validation error stays an
     * error.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const UNIQUE_RESULTAAT_ERRORS = [
        ['zaak', 'unique'],
        ['nonFieldErrors', 'unique'],
    ];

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

        if ($this->resultaatAlreadyRecorded($reader, $reader->read($zaak))) {
            return;
        }

        try {
            Zgw::connection($zaak->zgwConnectionName())
                ->zaken()->resultaten()->store($this->finishZaakObject->getResultaatData());
        } catch (ValidationException $e) {
            // Another chain can have recorded the resultaat between the read
            // above and this write. Read once more and decide on what is there.
            if (self::isUniqueResultaatError($e) && $this->resultaatAlreadyRecorded($reader, $reader->read($zaak))) {
                return;
            }

            if (! self::isPermanent($e)) {
                throw $e;
            }

            // The zaaksysteem refuses this resultaat as it is sent, and sending
            // it again gets the same answer. Fail now instead of retrying.
            report($e);
            $this->fail($e);
        }
    }

    /**
     * Whether the zaak already has the resultaat this job would record. Fails
     * the job when it has a resultaat of another type, and then also answers
     * true: there is nothing left for this job to write.
     *
     * @phpstan-impure
     */
    private function resultaatAlreadyRecorded(ZaakClosureReader $reader, ZaakClosureState $state): bool
    {
        if (! $state->hasResultaat()) {
            return false;
        }

        $requested = $this->finishZaakObject->resultaattype;

        if ($state->hasResultaattype($requested)) {
            return true;
        }

        $zaak = $this->finishZaakObject->zaak;
        $existing = $state->resultaattypeOmschrijving
            ?? ($state->resultaattypeUrl !== null ? $reader->resultaattypeOmschrijving($zaak, $state->resultaattypeUrl) : null)
            ?? $state->resultaattypeUrl
            ?? 'unknown';

        $conflict = new ResultaatConflictException(
            zaakId: $zaak->id,
            existing: $existing,
            requested: $reader->resultaattypeOmschrijving($zaak, $requested) ?? $requested,
        );

        report($conflict);
        $this->fail($conflict);

        return true;
    }

    private static function isUniqueResultaatError(ValidationException $e): bool
    {
        foreach ($e->invalidParams() as $param) {
            if (in_array([$param->name, $param->code], self::UNIQUE_RESULTAAT_ERRORS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A 4xx validation error means the request itself is refused. 408 and 429
     * say "not now", so those are left to the retries.
     */
    private static function isPermanent(ValidationException $e): bool
    {
        $status = $e->getResponse()->status();

        return $status >= 400 && $status < 500 && ! in_array($status, [408, 429], true);
    }
}
