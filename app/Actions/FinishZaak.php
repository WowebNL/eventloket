<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\FinishZaakRefusal;
use App\Models\Zaak;
use Closure;
use Illuminate\Support\Facades\Cache;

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
 */
final class FinishZaak
{
    /**
     * Long enough to cover the dispatch and the local update inside the claim;
     * the claim is released as soon as those are done.
     */
    public const CLAIM_SECONDS = 120;

    public static function claimKey(Zaak $zaak): string
    {
        return "zaak-afronden:{$zaak->id}";
    }

    /**
     * Run $start for the zaak, unless another request holds the claim or the
     * zaak is closed by now. $start dispatches the chain and marks the zaak as
     * being processed, so once it returns the zaak counts as closed.
     *
     * @param  Closure(): void  $start
     */
    public static function start(Zaak $zaak, Closure $start): ?FinishZaakRefusal
    {
        $claim = Cache::lock(self::claimKey($zaak), self::CLAIM_SECONDS);

        if (! $claim->get()) {
            return FinishZaakRefusal::InProgress;
        }

        try {
            $zaak->refresh();

            if ($zaak->isClosed()) {
                return FinishZaakRefusal::AlreadyClosed;
            }

            $start();

            return null;
        } finally {
            $claim->release();
        }
    }
}
