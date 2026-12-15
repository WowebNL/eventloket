<?php

declare(strict_types=1);

namespace App\Services\Notificaties;

/**
 * The outcome of {@see ConnectionSilenceCheck::run()}: whether notifications
 * still arrive with the credential of one connection.
 */
enum ConnectionSilenceStatus
{
    /**
     * Notifications arrive, or nothing yet says they should have.
     */
    case Healthy;

    /**
     * Not a single notification arrived with this connection's credential since
     * its abonnement was registered, and that was longer ago than the threshold.
     */
    case NeverDelivered;

    /**
     * Notifications used to arrive, but the last one is older than the threshold.
     */
    case Silent;

    /**
     * Eventloket wrote to this connection successfully and no notification came
     * back within the early-signal window. Every create and update on a ZGW
     * resource is announced, also the ones we made, so this shows a broken
     * delivery long before the day-based threshold does.
     */
    case SilentAfterWrites;

    /**
     * The credential of this connection cannot be traced back to it (a Passport
     * abonnement without a stored client), so a stamp can never arrive and
     * silence says nothing.
     */
    case NotMeasurable;

    public function isProblem(): bool
    {
        return $this === self::NeverDelivered
            || $this === self::Silent
            || $this === self::SilentAfterWrites;
    }

    /**
     * Stable description for the report. Holds no dates or counts, so the error
     * tracker keeps grouping the daily reports of the same fault as one issue.
     */
    public function description(): string
    {
        return match ($this) {
            self::NeverDelivered => 'geen enkele notificatie ontvangen sinds de registratie',
            self::Silent => 'al langere tijd geen notificatie ontvangen',
            self::SilentAfterWrites => 'geen notificatie ontvangen na geslaagde schrijfacties van Eventloket',
            self::NotMeasurable => 'stilte niet meetbaar: het webhooktoken is niet aan deze connectie te koppelen',
            self::Healthy => 'ok',
        };
    }

    /**
     * The snake_case name used in the log context.
     */
    public function key(): string
    {
        return match ($this) {
            self::Healthy => 'healthy',
            self::NeverDelivered => 'never_delivered',
            self::Silent => 'silent',
            self::SilentAfterWrites => 'silent_after_writes',
            self::NotMeasurable => 'not_measurable',
        };
    }
}
