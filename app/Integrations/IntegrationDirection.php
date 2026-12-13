<?php

declare(strict_types=1);

namespace App\Integrations;

use Filament\Support\Contracts\HasLabel;

enum IntegrationDirection: string implements HasLabel
{
    /** The application calls the other system. */
    case Outgoing = 'outgoing';

    /** The other system calls the application. */
    case Incoming = 'incoming';

    public function getLabel(): string
    {
        return __("admin/integrations.directions.{$this->value}");
    }
}
