<?php

declare(strict_types=1);

namespace App\Notifications;

use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Notification;

/**
 * A database notification about the outcome of work on a zaak that ran on
 * the queue, for the user who started it: finishing, withdrawing or uploading
 * documents. The texts are composed by the caller, so this carries no data of
 * the zaak beyond what they say.
 */
class ZaakOutcome extends Notification
{
    public const SUCCESS = 'success';

    public const WARNING = 'warning';

    public const DANGER = 'danger';

    /**
     * @param  self::SUCCESS|self::WARNING|self::DANGER  $status
     */
    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly string $status,
    ) {}

    /** @return array<int, string> */
    public function via(mixed $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(mixed $notifiable): array
    {
        return FilamentNotification::make()
            ->title($this->title)
            ->body($this->body)
            ->status($this->status)
            ->getDatabaseMessage();
    }
}
