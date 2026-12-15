<?php

declare(strict_types=1);

namespace App\Services\Notificaties;

use Illuminate\Support\Carbon;

/**
 * The structured result of {@see ConnectionSilenceCheck::run()}: the status plus
 * the moments that explain it. These go into the report context, never into the
 * message, so the message stays the same from one day to the next.
 */
final readonly class ConnectionSilenceResult
{
    public function __construct(
        public ConnectionSilenceStatus $status,
        public ?Carbon $lastNotificationAt = null,
        /** Start of the measuring period: the last (re)registration. */
        public ?Carbon $measuredSince = null,
        /** The oldest successful write that no notification has followed yet. */
        public ?Carbon $oldestUnansweredWriteAt = null,
    ) {}
}
