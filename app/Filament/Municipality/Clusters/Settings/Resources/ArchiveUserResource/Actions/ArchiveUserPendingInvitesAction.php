<?php

namespace App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Actions;

use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Widgets\PendingArchiveUserInvitesWidget;
use App\Filament\Shared\Actions\PendingInvitesAction;

class ArchiveUserPendingInvitesAction
{
    public static function make(): PendingInvitesAction
    {
        return PendingInvitesAction::make()
            ->modalHeading(__('municipality/resources/archive_user.widgets.pending_invites.heading'))
            ->widget(PendingArchiveUserInvitesWidget::class);
    }
}
