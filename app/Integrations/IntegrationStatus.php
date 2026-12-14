<?php

declare(strict_types=1);

namespace App\Integrations;

use Carbon\CarbonInterface;

/**
 * Request figures of one integration (or one ZGW connection of it) over the
 * status window, read by {@see IntegrationStatusReader}.
 *
 * The rules, the same for the ZGW request log and the integration request log:
 *  - A failure is a request without a response (a connection failure), a 5xx,
 *    or a 401, 403 or 429. These point at a problem with the integration or its
 *    configuration.
 *  - Any other 4xx (404, 409, 422 and so on) is an answer of the domain, not a
 *    failure. Those are counted apart as "other 4xx responses".
 *  - No requests in the window: no traffic.
 *  - Every request in the window a failure: failing.
 *  - A failure share of at least the configured percentage
 *    (integrations.status_degraded_percentage, default 5), or at least one
 *    connection failure: degraded.
 *  - Otherwise healthy, also with a failure below that percentage; the failure
 *    count is still shown.
 */
final readonly class IntegrationStatus
{
    public function __construct(
        public bool $logged,
        public int $requests = 0,
        public int $failures = 0,
        public ?CarbonInterface $lastSuccessAt = null,
        public int $connectionFailures = 0,
        public int $otherClientErrors = 0,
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
            $this->failures >= $this->requests => IntegrationHealth::Failing,
            $this->connectionFailures > 0,
            $this->failures * 100 >= self::degradedPercentage() * $this->requests => IntegrationHealth::Degraded,
            default => IntegrationHealth::Healthy,
        };
    }

    /**
     * The failure share, in percent, from which an integration is degraded.
     */
    public static function degradedPercentage(): float
    {
        $value = config('integrations.status_degraded_percentage', 5);

        return is_numeric($value) && (float) $value > 0 ? (float) $value : 5.0;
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
            : __('admin/integrations.status.no_success', ['days' => IntegrationStatusReader::LAST_SUCCESS_DAYS]);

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
