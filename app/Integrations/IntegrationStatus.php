<?php

declare(strict_types=1);

namespace App\Integrations;

use Carbon\CarbonInterface;

/**
 * Request figures of one integration (or one ZGW connection of it) over the
 * status window, read by {@see IntegrationStatusReader}.
 */
final readonly class IntegrationStatus
{
    public function __construct(
        public bool $logged,
        public int $requests = 0,
        public int $failures = 0,
        public ?CarbonInterface $lastSuccessAt = null,
    ) {}

    public static function notLogged(): self
    {
        return new self(logged: false);
    }

    /**
     * The share of failed requests in the window as a percentage with one
     * decimal, or null when there were no requests.
     */
    public function errorRate(): ?float
    {
        if ($this->requests === 0) {
            return null;
        }

        return round($this->failures / $this->requests * 100, 1);
    }

    public function health(): IntegrationHealth
    {
        return match (true) {
            ! $this->logged => IntegrationHealth::NotLogged,
            $this->requests === 0 => IntegrationHealth::NoTraffic,
            $this->failures === 0 => IntegrationHealth::Healthy,
            $this->failures >= $this->requests => IntegrationHealth::Failing,
            default => IntegrationHealth::Degraded,
        };
    }

    /**
     * The error rate in a few words, for narrow places such as a table cell.
     */
    public function shortSummary(): ?string
    {
        if (! $this->logged || $this->requests === 0) {
            return null;
        }

        return __('admin/integrations.status.error_rate_short', [
            'rate' => number_format((float) $this->errorRate(), 1, ',', '.'),
            'failures' => $this->failures,
            'requests' => $this->requests,
        ]);
    }

    /**
     * One line for people: the error rate and the last successful request.
     */
    public function summary(): ?string
    {
        if (! $this->logged) {
            return null;
        }

        $lastSuccess = $this->lastSuccessAt !== null
            ? __('admin/integrations.status.last_success', ['time' => $this->lastSuccessAt->diffForHumans()])
            : __('admin/integrations.status.no_success');

        if ($this->requests === 0) {
            return $lastSuccess;
        }

        return __('admin/integrations.status.error_rate', [
            'rate' => number_format((float) $this->errorRate(), 1, ',', '.'),
            'failures' => $this->failures,
            'requests' => $this->requests,
        ]).' · '.$lastSuccess;
    }
}
