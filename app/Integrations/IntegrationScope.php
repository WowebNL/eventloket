<?php

declare(strict_types=1);

namespace App\Integrations;

use Filament\Support\Contracts\HasLabel;

enum IntegrationScope: string implements HasLabel
{
    /** One configuration for the whole platform. */
    case Global = 'global';

    /**
     * The shared main connection, plus an own connection per municipality
     * (MunicipalityZgwConnection) that overrides it.
     */
    case PerMunicipality = 'per_municipality';

    public function getLabel(): string
    {
        return __("admin/integrations.scopes.{$this->value}");
    }
}
