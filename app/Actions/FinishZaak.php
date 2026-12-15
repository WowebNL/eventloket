<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\FinishZaakFailure;
use App\Enums\FinishZaakKind;
use App\Enums\FinishZaakRefusal;
use App\Enums\ZaakResyncOutcome;
use App\Models\User;
use App\Models\Zaak;
use App\Notifications\ZaakOutcome;
use App\Services\Zgw\ZaakClosureReader;
use App\Services\Zgw\ZaakResync;
use App\ValueObjects\FinishZaakRefused;
use App\ValueObjects\ZGW\ZaakClosureState;
use Closure;
use Illuminate\Support\Facades\Bus;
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
 *
 * The chain runs on the queue, so the page can only say that it started. Its
 * last step tells the user who started it that it is done, in a database
 * notification. When a step fails for good, the zaak is read again from the
 * zaaksysteem, so it no longer shows the "being processed" placeholder, and
 * the user is told where it stands now.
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

    /**
     * Put the chain that closes the zaak on the queue, with a last step that
     * tells $by it is done and a catch that reads the zaak again and tells $by
     * where it stands. Only ids are captured, so the queued callbacks carry no
     * data of the zaak.
     *
     * @param  array<int, mixed>  $steps  the jobs and closures of the chain
     */
    public static function dispatch(Zaak $zaak, User $by, FinishZaakKind $kind, array $steps): void
    {
        $zaakId = (string) $zaak->getKey();
        $userId = (int) $by->getKey();

        Bus::chain([
            ...$steps,
            static function () use ($zaakId, $userId, $kind): void {
                FinishZaak::succeeded($zaakId, $userId, $kind);
            },
        ])->catch(static function () use ($zaakId, $userId, $kind): void {
            FinishZaak::failed($zaakId, $userId, $kind);
        })->dispatch();
    }

    /**
     * The last step of the chain: every step before it is done.
     */
    public static function succeeded(string $zaakId, int $userId, FinishZaakKind $kind): void
    {
        $zaak = Zaak::find($zaakId);

        if ($zaak === null) {
            return;
        }

        User::find($userId)?->notify(new ZaakOutcome(
            $kind->text('succeeded.title', ['zaak' => (string) $zaak->public_id]),
            $kind->text('succeeded.body'),
            ZaakOutcome::SUCCESS,
        ));
    }

    /**
     * A step of the chain failed for good. Read the zaak again, so it shows
     * what the zaaksysteem holds instead of the placeholder, and tell the user
     * who started it where it stands. Never throws: this runs as the catch of
     * the chain, where a second failure would go unseen.
     */
    public static function failed(string $zaakId, int $userId, FinishZaakKind $kind): ?FinishZaakFailure
    {
        $zaak = Zaak::find($zaakId);

        if ($zaak === null) {
            return null;
        }

        try {
            // Also throws when the lock store itself fails, not only on a
            // failed read.
            $result = app(ZaakResync::class)->run($zaak);
        } catch (Throwable $e) {
            report($e);
            $result = null;
        }

        $zaak->refresh();

        $failure = match (true) {
            $result === null || $result->outcome === ZaakResyncOutcome::Failed => FinishZaakFailure::Unread,
            ! $zaak->isClosed() => FinishZaakFailure::Reopened,
            $result->einddatum !== null => FinishZaakFailure::Closed,
            // A resultaat without a final status reads as closed locally,
            // while the zaaksysteem has not closed it.
            default => FinishZaakFailure::HalfClosed,
        };

        Log::warning('Finishing a zaak failed; the zaak was read again', [
            'zaak_id' => $zaak->id,
            'kind' => $kind->value,
            'failure' => $failure->value,
        ]);

        try {
            User::find($userId)?->notify(new ZaakOutcome(
                $kind->text('failed.title', ['zaak' => (string) $zaak->public_id]),
                $kind->text('failed.'.$failure->value),
                ZaakOutcome::DANGER,
            ));
        } catch (Throwable $e) {
            report($e);
        }

        return $failure;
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
