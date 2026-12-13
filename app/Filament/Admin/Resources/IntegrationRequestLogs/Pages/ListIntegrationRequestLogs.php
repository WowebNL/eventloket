<?php

namespace App\Filament\Admin\Resources\IntegrationRequestLogs\Pages;

use App\Filament\Admin\Resources\IntegrationRequestLogs\IntegrationRequestLogResource;
use Filament\Resources\Pages\ListRecords;

class ListIntegrationRequestLogs extends ListRecords
{
    protected static string $resource = IntegrationRequestLogResource::class;
}
