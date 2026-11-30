<?php

namespace App\Services\Archiving;

use App\Enums\DataObjectDestructionStatus;
use App\Exceptions\DataObjectHostNotAllowedException;
use App\Models\Archiving\ZaakDestructionLog;
use App\Models\Message;
use App\Models\Thread;
use App\Models\Threads\AdviceThread;
use App\Models\Threads\OrganiserThread;
use App\Models\Zaak;
use App\Support\Uploads\FormUploadFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * Removes everything Eventloket itself holds about a zaak, once that zaak is
 * gone from the zaaksysteem.
 *
 * This is the other half of the destruction: the zaakdata lives in ZGW and is
 * destroyed there (by our own archive module on the main connection, or by the
 * municipality in its own instance), while threads, messages, notifications,
 * the activity log, the form submission object, the local zaak row and any
 * local copy of the application PDF and the form attachments are ours and are
 * destroyed here. Both halves are triggered by the same signal, a ZGW
 * "destroy" notification, so an external instance and our own behave alike.
 *
 * Writes exactly one {@see ZaakDestructionLog} row per zaak, which is the only
 * evidence left afterwards and what the nightly report is built from. The row
 * records what happened to the form submission object, so the report never
 * claims a removal that did not take place.
 *
 * Idempotent: a zaak that has already been destroyed is a no-op, so a replayed
 * notification costs nothing.
 */
class EventloketDataDestroyer
{
    public function __construct(private readonly ZaakDestructionService $zgw) {}

    /**
     * Destroy Eventloket's data about this zaak and record that it happened.
     *
     * Returns the log row, or null when there was nothing left to do.
     */
    public function destroy(Zaak $zaak): ?ZaakDestructionLog
    {
        $zaakUrl = (string) $zaak->zgw_zaak_url;

        if ($zaakUrl === '') {
            return null;
        }

        // Snapshot before anything is removed: afterwards there is nothing to
        // read these from.
        $entry = [
            'municipality_id' => $zaak->zaaktype?->municipality_id,
            'zgw_connection' => $zaak->zgwConnectionName(),
            'zgw_zaak_url' => $zaakUrl,
            'zaaknummer' => $zaak->public_id,
            'zaaktype_naam' => $zaak->zaaktype?->name,
            'destroyed_at' => now(),
        ];

        $entry['data_object_status'] = $this->deleteDataObject($zaak);

        // The local data only goes together with the row that records it. If
        // writing that row fails, the removal is rolled back and the failure
        // surfaces, so a retry finds the zaak again instead of a silent gap.
        return DB::transaction(function () use ($zaak, $zaakUrl, $entry): ZaakDestructionLog {
            $this->deleteLocalData($zaak);

            // firstOrCreate on the unique zgw_zaak_url: a replayed notification
            // for a zaak we already cleaned up must not add a second row, which
            // would put the same zaak on two reports.
            return ZaakDestructionLog::firstOrCreate(
                ['zgw_zaak_url' => $zaakUrl],
                $entry,
            );
        });
    }

    /**
     * The form submission object in the Objects API. Eventloket's own store, so
     * it belongs to this side of the destruction rather than to the zaakdata.
     *
     * A failure here must not strand the rest: the local data is the larger
     * exposure, and the object can be cleaned up separately. What happened is
     * returned instead, so the log row and the report can say so.
     */
    private function deleteDataObject(Zaak $zaak): DataObjectDestructionStatus
    {
        if (! $zaak->data_object_url) {
            return DataObjectDestructionStatus::NotPresent;
        }

        try {
            $this->zgw->deleteDataObject($zaak->data_object_url);
        } catch (DataObjectHostNotAllowedException $exception) {
            // Already logged as a warning by the service; nothing was sent.
            return DataObjectDestructionStatus::Refused;
        } catch (Throwable $exception) {
            report($exception);

            Log::error("Destroying the form submission object of zaak [{$zaak->public_id}] failed: ".$exception->getMessage());

            return DataObjectDestructionStatus::Failed;
        }

        return DataObjectDestructionStatus::Deleted;
    }

    private function deleteLocalData(Zaak $zaak): void
    {
        $zaak->clearZgwCache();

        // Read before the zaak row goes: the snapshot is what names the files.
        // They are only removed once the transaction this runs in commits, so a
        // rollback leaves the zaak and its files together for the retry.
        $files = $this->localFilesOf($zaak);
        DB::afterCommit(function () use ($files): void {
            $disk = Storage::disk('local');
            $disk->delete($files['files']);
            $disk->deleteDirectory($files['directory']);
        });

        DB::transaction(function () use ($zaak) {
            $threadIds = Thread::where('zaak_id', $zaak->id)->toBase()->pluck('id');
            $messageIds = Message::whereIn('thread_id', $threadIds)->toBase()->pluck('id');

            Activity::query()
                ->where(fn ($query) => $query
                    ->where(fn ($subQuery) => $subQuery->where('subject_type', Zaak::class)->where('subject_id', $zaak->id))
                    ->orWhere(fn ($subQuery) => $subQuery->whereIn('subject_type', [Thread::class, AdviceThread::class, OrganiserThread::class])->whereIn('subject_id', $threadIds))
                    ->orWhere(fn ($subQuery) => $subQuery->where('subject_type', Message::class)->whereIn('subject_id', $messageIds)))
                ->delete();

            $this->deleteNotificationsReferencing($zaak);

            // threads.zaak_id has no cascade, so threads go first; messages,
            // unread_messages and thread_user cascade from threads/messages.
            Thread::whereIn('id', $threadIds)->delete();

            // Without this the delete itself would leave a new activity log
            // entry referencing the destroyed zaak.
            $zaak->disableLogging();
            $zaak->forceDelete();
        });
    }

    /**
     * The files Eventloket keeps on its own disk for this zaak: the directory
     * with the generated application PDF, and the attachments from the form.
     *
     * Normally both are already gone once they reached the Documenten API, but
     * a failed or older upload can have left them behind. An attachment stays
     * when a concept or another zaak of the organisation still holds its path
     * (a concept copied from this zaak, or a later zaak submitted from such a
     * copy); a deelzaak of this zaak does not count, as it only holds a copy of
     * this zaak's snapshot. Only files inside the upload directory of the
     * zaak's own organisation are considered: the paths come from stored form
     * state and are not trusted.
     *
     * @return array{directory: string, files: list<string>}
     */
    private function localFilesOf(Zaak $zaak): array
    {
        $directory = sprintf('zaken/%s', $zaak->id);

        $paths = array_keys(FormUploadFiles::inValues($zaak->form_state_snapshot['values'] ?? null));
        $uploadDirectory = FormUploadFiles::directoryOf($zaak->organisation);
        $paths = array_values(array_filter($paths, fn (string $path): bool => FormUploadFiles::isInside($path, $uploadDirectory)));

        if ($paths === [] || $zaak->organisation_id === null) {
            return ['directory' => $directory, 'files' => []];
        }

        $notCounted = Zaak::withTrashed()->where('hoofdzaak_id', $zaak->id)->pluck('id')->push($zaak->id)->all();
        $held = FormUploadFiles::heldByDrafts($zaak->organisation_id)
            + FormUploadFiles::heldByZaken($zaak->organisation_id, $notCounted);

        return [
            'directory' => $directory,
            'files' => array_values(array_filter($paths, fn (string $path): bool => ! isset($held[$path]))),
        ];
    }

    private function deleteNotificationsReferencing(Zaak $zaak): void
    {
        $dataAsText = match (DB::connection()->getDriverName()) {
            'pgsql' => 'data::text',
            'mysql', 'mariadb' => 'CAST(data AS CHAR)',
            default => 'CAST(data AS TEXT)',
        };

        DB::table('notifications')
            ->whereRaw("{$dataAsText} LIKE ?", ['%'.$zaak->id.'%'])
            ->delete();
    }
}
