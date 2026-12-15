<?php

declare(strict_types=1);

namespace App\Services\Zgw;

use App\Actions\UpdateZaakReferenceData;
use App\Enums\ZaakResyncOutcome;
use App\Jobs\ZaakStatusNotificationReceived;
use App\Models\Organisation;
use App\Models\Users\OrganiserUser;
use App\Models\Zaak;
use App\Notifications\ZaakStatusChanged;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use App\ValueObjects\ZGW\ZaakResyncResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;
use Woweb\Zgw\Exceptions\ApiRequestException;
use Woweb\Zgw\Exceptions\DisallowedHostException;
use Woweb\Zgw\Facades\Zgw;

/**
 * Reads a zaak again from its own ZGW connection and brings the local
 * reference data in line with it, the way a status notification would have.
 *
 * Meant for a zaak whose notifications never arrived, and for a zaak left on
 * the "being processed" placeholder after the chain that was to close it
 * failed. The placeholder is overwritten with what ZGW holds, including an
 * empty resultaat: a zaak that is still open in ZGW is open locally again, so
 * it can be finished once more.
 *
 * The zaak is read live, past the cache, so a dry run leaves the cache alone.
 * Rerunning is harmless: the read and the overwrite are idempotent, and the
 * only mail this can send hangs on a status change that the first run has
 * already recorded.
 *
 * By default nothing is sent. A resultaat mail belongs to finishing a zaak
 * inside Eventloket and carries the text of the behandelaar, and a resync does
 * not know which documents were missed, so neither of those is ever sent from
 * here. The status change mail only goes out when asked for.
 */
class ZaakResync
{
    /**
     * The text the finish and withdraw actions put in the resultaat until the
     * chain that closes the zaak in ZGW has run.
     */
    public const PLACEHOLDER = 'wordt momenteel verwerkt...';

    /**
     * The reference data fields that describe status and resultaat. The
     * values of these are reported; of every other changed field only the
     * name is.
     *
     * @var list<string>
     */
    public const TRACKED_FIELDS = ['status_name', 'statustype_url', 'resultaat', 'resultaattype_url'];

    private const EXPAND = 'status,status.statustype,eigenschappen,resultaat,resultaat.resultaattype';

    private const LOCK_SECONDS = 60;

    /**
     * Read the zaak from ZGW and update its reference data.
     *
     * Never throws for a failing read or write: the result then has the
     * outcome Failed and says why, without any response body.
     *
     * @param  bool  $dryRun  only read and compare; write nothing, leave the cache alone, send nothing
     * @param  bool  $notifyStatusChange  send the status change notification to the organiser users when
     *                                    the status name changed, as a status notification would
     * @param  bool  $withCounts  also count the documents and besluiten the zaak has in ZGW
     */
    public function run(Zaak $zaak, bool $dryRun = false, bool $notifyStatusChange = false, bool $withCounts = false): ZaakResyncResult
    {
        $connection = $zaak->zgwConnectionName();

        if (! $zaak->zgw_zaak_url) {
            return ZaakResyncResult::failed($zaak->id, $zaak->public_id, $connection, 'no ZGW zaak url');
        }

        if ($dryRun) {
            return $this->attempt($zaak, $connection, fn (): ZaakResyncResult => $this->resync($zaak, $connection, true, false, $withCounts));
        }

        $lock = Cache::lock("zaak-resync:{$zaak->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            return ZaakResyncResult::failed($zaak->id, $zaak->public_id, $connection, 'another resync of this zaak is running');
        }

        try {
            return $this->attempt($zaak, $connection, fn (): ZaakResyncResult => $this->resync($zaak, $connection, false, $notifyStatusChange, $withCounts));
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether a resultaat is the placeholder of a finish or withdraw that has
     * not (yet) reached ZGW.
     */
    public static function isPlaceholder(?string $resultaat): bool
    {
        return $resultaat !== null && in_array($resultaat, [self::PLACEHOLDER, __(self::PLACEHOLDER)], true);
    }

    /**
     * @param  callable(): ZaakResyncResult  $resync
     */
    private function attempt(Zaak $zaak, string $connection, callable $resync): ZaakResyncResult
    {
        try {
            return $resync();
        } catch (Throwable $e) {
            $failure = $this->describe($e);

            Log::warning('Reading a zaak again from ZGW failed', [
                'zaak_id' => $zaak->id,
                'connection' => $connection,
                'failure' => $failure,
            ]);

            return ZaakResyncResult::failed($zaak->id, $zaak->public_id, $connection, $failure);
        }
    }

    private function resync(Zaak $zaak, string $connection, bool $dryRun, bool $notifyStatusChange, bool $withCounts): ZaakResyncResult
    {
        if (! $dryRun) {
            // Compare against what is stored now, not against a copy that a
            // notification may have refreshed in the meantime.
            $zaak->refresh();
        }

        $openzaak = ZaakReadModel::fromArray(ZaakResultaatExpansion::complete(
            $connection,
            ZgwResource::byUrl($connection, $zaak->zgw_zaak_url.'?expand='.self::EXPAND),
        ));

        $old = $zaak->reference_data->toArray();
        $new = new ZaakReferenceData(...UpdateZaakReferenceData::build($zaak, $openzaak));
        [$changes, $changedEigenschappen] = $this->diff($old, $new->toArray());

        $documentCount = $withCounts ? $this->countDocuments($connection, $zaak->zgw_zaak_url) : null;
        $besluitCount = $withCounts ? $this->countBesluiten($connection, $zaak->zgw_zaak_url) : null;

        $hasChanges = $changes !== [] || $changedEigenschappen !== [];
        $notified = 0;

        if (! $dryRun) {
            // Also when nothing changed: documents and besluiten have no local
            // state, only the cache, and a resync is how a missed one shows up.
            $zaak->clearZgwCache();

            if ($hasChanges) {
                /** @disregard */
                $zaak->reference_data = $new; // @phpstan-ignore assign.propertyReadOnly
                $zaak->save();

                activity('zgw-resync')
                    ->performedOn($zaak)
                    ->event('resynced')
                    ->withProperties([
                        'connection' => $connection,
                        'changed_fields' => array_keys($changes),
                        'changed_eigenschappen' => $changedEigenschappen,
                    ])
                    ->log('Reference data read again from ZGW');

                if ($notifyStatusChange) {
                    $notified = $this->notifyStatusChange($zaak, $old['status_name'] ?? null);
                }
            }
        }

        return new ZaakResyncResult(
            zaakId: $zaak->id,
            publicId: $zaak->public_id,
            connection: $connection,
            outcome: match (true) {
                ! $hasChanges => ZaakResyncOutcome::Unchanged,
                $dryRun => ZaakResyncOutcome::WouldUpdate,
                default => ZaakResyncOutcome::Updated,
            },
            changes: $changes,
            changedEigenschappen: $changedEigenschappen,
            statusName: $new->status_name,
            resultaat: $new->resultaat,
            einddatum: $openzaak->einddatum,
            documentCount: $documentCount,
            besluitCount: $besluitCount,
            notified: $notified,
        );
    }

    /**
     * Compare two reference data arrays as {@see ZaakReferenceData::toArray()}
     * shapes them.
     *
     * Lists and objects are compared by their keys and values, not by key
     * order: a JSON column may hand an object back with its keys sorted.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array{0: array<string, array{old: mixed, new: mixed}>, 1: list<string>}
     */
    private function diff(array $old, array $new): array
    {
        $changes = [];
        $changedEigenschappen = [];

        foreach ($new as $field => $value) {
            $previous = $old[$field] ?? null;

            $same = is_array($previous) && is_array($value)
                ? $previous == $value
                : $previous === $value;

            if ($same) {
                continue;
            }

            if (in_array($field, self::TRACKED_FIELDS, true)) {
                $changes[$field] = ['old' => $previous, 'new' => $value];
            } else {
                $changedEigenschappen[] = $field;
            }
        }

        return [$changes, $changedEigenschappen];
    }

    /**
     * The same notification {@see ZaakStatusNotificationReceived} sends for a
     * changed status name: one per organiser user, never for the first status
     * (the submission confirmation covers that) and never when the connection
     * suppresses notifications.
     */
    private function notifyStatusChange(Zaak $zaak, ?string $oldStatus): int
    {
        $newStatus = $zaak->reference_data->status_name;

        if ($oldStatus === null || $oldStatus === '' || $oldStatus === $newStatus || $zaak->suppressesNotifications()) {
            return 0;
        }

        $organisation = $zaak->organisation;

        if (! $organisation instanceof Organisation) {
            return 0;
        }

        $users = $organisation->users;

        foreach ($users as $user) {
            /** @var OrganiserUser $user */
            $user->notify(new ZaakStatusChanged($zaak, $oldStatus));
        }

        return $users->count();
    }

    private function countDocuments(string $connection, string $zaakUrl): ?int
    {
        try {
            return Zgw::connection($connection)->zaken()->zaakinformatieobjecten()->index(['zaak' => $zaakUrl])->count();
        } catch (Throwable) {
            return null;
        }
    }

    private function countBesluiten(string $connection, string $zaakUrl): ?int
    {
        try {
            return Zgw::connection($connection)->besluiten()->besluiten()->index(['zaak' => $zaakUrl])->count();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A short reason for a failure, without the response body or the
     * exception message, either of which can hold data of the zaak.
     */
    private function describe(Throwable $e): string
    {
        return match (true) {
            $e instanceof ApiRequestException => 'HTTP '.$e->getResponse()->status(),
            $e instanceof DisallowedHostException => 'url not allowed for this connection',
            $e instanceof ConnectionException => 'no connection to the ZGW API',
            default => class_basename($e),
        };
    }
}
