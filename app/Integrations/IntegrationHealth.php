<?php

declare(strict_types=1);

namespace App\Integrations;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * The state of an integration over the status window, derived from its log.
 */
enum IntegrationHealth: string implements HasColor, HasLabel
{
    /** The integration has no log, so nothing can be said. */
    case NotLogged = 'not_logged';

    /** No requests in the window. */
    case NoTraffic = 'no_traffic';

    /** Requests in the window, none failed. */
    case Healthy = 'healthy';

    /** Requests in the window, some failed. */
    case Degraded = 'degraded';

    /** Requests in the window, all failed. */
    case Failing = 'failing';

    public function getLabel(): string
    {
        return __("admin/integrations.health.{$this->value}");
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Healthy => 'success',
            self::Degraded => 'warning',
            self::Failing => 'danger',
            self::NotLogged, self::NoTraffic => 'gray',
        };
    }
}
