<?php

namespace App\Filament\Shared\Resources\MunicipalityAdminUsers\Actions;

use App\Filament\Shared\Actions\PendingInvitesAction;
use App\Filament\Shared\Resources\MunicipalityAdminUsers\Widgets\PendingMunicipalityAdminUserInvitesWidget;
use Filament\Support\Enums\Width;

class MunicipalityAdminUserPendingInvitesAction
{
    public static function make(): PendingInvitesAction
    {
        return PendingInvitesAction::make()
            ->modalHeading(__('municipality/resources/municipality_admin.widgets.pending_invites.heading'))
            // Wider than the default slide-over, so both row actions fit next
            // to the role and the date.
            ->modalWidth(Width::FiveExtraLarge)
            ->widget(PendingMunicipalityAdminUserInvitesWidget::class);
    }
}
