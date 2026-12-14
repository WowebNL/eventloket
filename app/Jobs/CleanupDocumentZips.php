<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Zaak\CreateDocumentsZipJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Removes the document archives that {@see CreateDocumentsZipJob} leaves in
 * private storage.
 *
 * An archive can only be downloaded through its token, and that token expires
 * after a day, so an archive older than that can no longer be reached and only
 * holds a copy of documents that live in the Documenten API.
 */
class CleanupDocumentZips implements ShouldQueue
{
    use Queueable;

    public const DIRECTORY = 'zips';

    public const MAX_AGE_HOURS = 24;

    public function handle(): void
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subHours(self::MAX_AGE_HOURS)->getTimestamp();
        $deleted = 0;

        foreach ($disk->files(self::DIRECTORY) as $path) {
            if ($disk->lastModified($path) >= $cutoff) {
                continue;
            }

            if ($disk->delete($path)) {
                $deleted++;
            }
        }

        Log::info("Deleted {$deleted} expired document archive(s)");
    }
}
