<?php

namespace App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Actions;

use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Widgets\PendingArchiveUserInvitesWidget;
use App\Filament\Shared\Actions\PendingInvitesAction;
use Filament\Support\Enums\Width;

class ArchiveUserPendingInvitesAction
{
    public static function make(): PendingInvitesAction
    {
        return PendingInvitesAction::make()
            ->modalHeading(__('municipality/resources/archive_user.widgets.pending_invites.heading'))
            // Wider than the default slide-over, so both row actions fit next
            // to the archive right and the date.
            ->modalWidth(Width::FiveExtraLarge)
            ->widget(PendingArchiveUserInvitesWidget::class);
    }
}
