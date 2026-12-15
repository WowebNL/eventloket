<?php

declare(strict_types=1);

namespace App\ValueObjects;

use App\Enums\FinishZaakKind;
use App\Enums\FinishZaakRefusal;
use Filament\Notifications\Notification;

/**
 * Finishing or withdrawing a zaak was not started, and why.
 */
final readonly class FinishZaakRefused
{
    /**
     * @param  ?string  $resultaat  the resultaat the zaaksysteem holds, when that is the reason
     * @param  bool  $updated  whether Eventloket was brought in line with the zaaksysteem
     */
    public function __construct(
        public FinishZaakRefusal $reason,
        public ?string $resultaat = null,
        public bool $updated = false,
    ) {}

    /**
     * The warning for the user who tried, in the words of the action.
     */
    public function notification(FinishZaakKind $kind): Notification
    {
        $key = "refused.{$this->reason->value}";
        $resultaat = $this->resultaat ?? $kind->text('refused.unknown_resultaat');

        $body = match ($this->reason) {
            FinishZaakRefusal::ClosedInZaaksysteem => $kind->text($key.($this->updated ? '.body' : '.body_not_updated'), ['resultaat' => $resultaat]),
            FinishZaakRefusal::OtherResultaat => $kind->text($key.'.body', ['resultaat' => $resultaat]),
            default => $kind->text($key.'.body'),
        };

        return Notification::make()
            ->title($kind->text($key.'.title'))
            ->body($body)
            ->warning()
            ->persistent();
    }
}
