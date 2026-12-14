<?php

declare(strict_types=1);

namespace App\Integrations;

/**
 * The outcome of a {@see ConnectionProbe}: whether the integration answered
 * as expected, with the HTTP status and the duration when there was an answer.
 * Never holds an address or an error text.
 */
final readonly class ProbeResult
{
    private function __construct(
        public string $outcome,
        public ?int $status = null,
        public ?int $durationMs = null,
    ) {}

    public static function fromStatus(int $status, int $durationMs): self
    {
        $outcome = match (true) {
            $status >= 200 && $status < 400 => 'reachable',
            $status === 401 || $status === 403 => 'refused',
            default => 'http_error',
        };

        return new self($outcome, $status, $durationMs);
    }

    public static function unreachable(): self
    {
        return new self('unreachable');
    }

    public static function error(): self
    {
        return new self('error');
    }

    public static function notConfigured(): self
    {
        return new self('not_configured');
    }

    public function successful(): bool
    {
        return $this->outcome === 'reachable';
    }

    /**
     * The result for people, without address or error text.
     */
    public function message(): string
    {
        return __("admin/integrations.connection_test.outcomes.{$this->outcome}", [
            'status' => $this->status,
            'duration' => $this->durationMs,
        ]);
    }
}
