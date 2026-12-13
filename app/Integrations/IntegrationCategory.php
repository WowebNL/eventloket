<?php

declare(strict_types=1);

namespace App\Integrations;

use Filament\Support\Contracts\HasLabel;

enum IntegrationCategory: string implements HasLabel
{
    case Zgw = 'zgw';
    case Pdok = 'pdok';
    case Other = 'other';

    public function getLabel(): string
    {
        return __("admin/integrations.categories.{$this->value}");
    }
}
