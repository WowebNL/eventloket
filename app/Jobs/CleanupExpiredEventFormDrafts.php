<?php

namespace App\Jobs;

use App\EventForm\Persistence\DraftGeometryStore;
use App\EventForm\Persistence\DraftStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class CleanupExpiredEventFormDrafts implements ShouldQueue
{
    use Queueable;

    /**
     * Execute the job.
     */
    public function handle(DraftStore $draftStore, DraftGeometryStore $geometryStore): void
    {
        $deleted = $draftStore->pruneExpired();

        Log::info("Deleted {$deleted} expired event form drafts");

        // Expired drafts are deleted in one query, without model events, so
        // their stored map geometries are removed here.
        $removed = $geometryStore->pruneOrphans();

        Log::info("Removed {$removed} orphaned event form draft geometries");
    }
}
