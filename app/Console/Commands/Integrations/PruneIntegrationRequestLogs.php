<?php

namespace App\Console\Commands\Integrations;

use App\Models\IntegrationRequestLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('integrations:prune-request-logs {--days= : Override the configured retention window (days)}')]
#[Description('Delete integration request logs older than the retention window.')]
class PruneIntegrationRequestLogs extends Command
{
    public function handle(): int
    {
        // Default to the configured retention policy; --days overrides it ad hoc.
        $days = max(1, (int) ($this->option('days') ?? config('integrations.request_log_retention_days', 14)));
        $cutoff = now()->subDays($days);

        $deleted = IntegrationRequestLog::query()->where('created_at', '<', $cutoff)->delete();

        $this->info("Pruned {$deleted} integration request log(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
