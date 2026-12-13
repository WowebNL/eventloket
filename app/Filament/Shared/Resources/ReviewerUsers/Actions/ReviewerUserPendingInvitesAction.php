<?php

namespace App\Filament\Shared\Resources\ReviewerUsers\Actions;

use App\Filament\Shared\Actions\PendingInvitesAction;
use App\Filament\Shared\Resources\ReviewerUsers\Widgets\PendingReviewerUserInvitesWidget;
use Filament\Support\Enums\Width;

class ReviewerUserPendingInvitesAction
{
    public static function make(): PendingInvitesAction
    {
        return PendingInvitesAction::make()
            ->modalHeading(__('municipality/resources/user.widgets.pending_invites.heading'))
            // Wider than the default slide-over, so both row actions fit next
            // to the role and the date.
            ->modalWidth(Width::FiveExtraLarge)
            ->widget(PendingReviewerUserInvitesWidget::class);
    }
}
