<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\FinishZaakRefusal;
use App\Enums\ZaakResyncOutcome;
use App\Models\Zaak;
use App\Services\Zgw\ZaakClosureReader;
use App\Services\Zgw\ZaakResync;
use App\ValueObjects\FinishZaakRefused;
use App\ValueObjects\ZGW\ZaakClosureState;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Starts finishing or withdrawing a zaak at most once.
 *
 * Both actions put a chain on the queue that writes a resultaat and a final
 * status, and then mark the zaak as being processed. A button only checks the
 * zaak when the page is rendered, so two tabs, or two requests sent close
 * together, could each start a chain for the same zaak. The second chain then
 * runs into the resultaat of the first.
 *
 * The start is therefore guarded by an atomic claim that the finish and the
 * withdraw actions share, and inside it the zaak is read again from the
 * database: a zaak that was closed in the meantime is not started again.
 *
 * The local copy can also be behind the zaaksysteem itself, for instance when
 * a zaak was closed there and the notification never arrived. So the zaak is
 * read live once more before the start:
 * - closed there (einddatum set): nothing is started and nothing is sent; the
 *   zaak is read again so Eventloket shows what the zaaksysteem holds;
 * - a resultaat of another type there: nothing is started;
 * - a resultaat of the same type without a final status: the chain starts and
 *   its jobs skip what is already there;
 * - the read fails: the chain starts as before; its jobs read again themselves.
 */
final class FinishZaak
{
    /**
     * Long enough to cover the live read, the dispatch and the local update
     * inside the claim; the claim is released as soon as those are done.
     */
    public const CLAIM_SECONDS = 120;

    public static function claimKey(Zaak $zaak): string
    {
        return "zaak-afronden:{$zaak->id}";
    }

    /**
     * Run $start for the zaak, unless another request holds the claim, the
     * zaak is closed by now, or the zaaksysteem already closed it. $start
     * dispatches the chain and marks the zaak as being processed, so once it
     * returns the zaak counts as closed.
     *
     * @param  ?string  $resultaattypeUrl  the resultaattype the chain is going to record
     * @param  Closure(): void  $start
     */
    public static function start(Zaak $zaak, ?string $resultaattypeUrl, Closure $start): ?FinishZaakRefused
    {
        $claim = Cache::lock(self::claimKey($zaak), self::CLAIM_SECONDS);

        if (! $claim->get()) {
            return new FinishZaakRefused(FinishZaakRefusal::InProgress);
        }

        try {
            $zaak->refresh();

            if ($zaak->isClosed()) {
                return new FinishZaakRefused(FinishZaakRefusal::AlreadyClosed);
            }

            $refused = self::checkZaaksysteem($zaak, $resultaattypeUrl);

            if ($refused !== null) {
                return $refused;
            }

            $start();

            return null;
        } finally {
            $claim->release();
        }
    }

    private static function checkZaaksysteem(Zaak $zaak, ?string $resultaattypeUrl): ?FinishZaakRefused
    {
        if (! $zaak->zgw_zaak_url) {
            return null;
        }

        $reader = app(ZaakClosureReader::class);

        try {
            $state = $reader->read($zaak);
        } catch (Throwable $e) {
            Log::warning('Finishing a zaak: reading it from the zaaksysteem first failed, starting anyway', [
                'zaak_id' => $zaak->id,
                'exception' => class_basename($e),
            ]);

            return null;
        }

        if ($state->hasEinddatum()) {
            return new FinishZaakRefused(
                FinishZaakRefusal::ClosedInZaaksysteem,
                self::resultaatName($reader, $zaak, $state),
                self::readAgain($zaak),
            );
        }

        if ($state->hasResultaat() && $resultaattypeUrl !== null && ! $state->hasResultaattype($resultaattypeUrl)) {
            return new FinishZaakRefused(
                FinishZaakRefusal::OtherResultaat,
                self::resultaatName($reader, $zaak, $state),
            );
        }

        return null;
    }

    private static function resultaatName(ZaakClosureReader $reader, Zaak $zaak, ZaakClosureState $state): ?string
    {
        if ($state->resultaattypeOmschrijving !== null) {
            return $state->resultaattypeOmschrijving;
        }

        return $state->resultaattypeUrl !== null
            ? $reader->resultaattypeOmschrijving($zaak, $state->resultaattypeUrl)
            : null;
    }

    /**
     * Bring the local copy in line with the zaaksysteem. Never throws: the
     * refusal stands whether or not this works.
     */
    private static function readAgain(Zaak $zaak): bool
    {
        try {
            $result = app(ZaakResync::class)->run($zaak);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return $result->outcome !== ZaakResyncOutcome::Failed;
    }
}
