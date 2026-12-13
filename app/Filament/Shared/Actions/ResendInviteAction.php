<?php

namespace App\Filament\Shared\Actions;

use App\Models\AdminInvite;
use App\Models\AdvisoryInvite;
use App\Models\MunicipalityInvite;
use App\Models\OrganisationInvite;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * Sends a pending invite again with a fresh expiry period, for whoever the
 * policy of the invite allows to send it again.
 */
class ResendInviteAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'resend';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('shared/actions.pending_invites.resend.label'));

        $this->icon('heroicon-o-paper-airplane');

        $this->requiresConfirmation();

        $this->modalDescription(__('shared/actions.pending_invites.resend.description'));

        $this->authorize('resend');

        $this->action(function (AdminInvite|AdvisoryInvite|MunicipalityInvite|OrganisationInvite $record): void {
            $record->resend();

            Notification::make()
                ->title(__('shared/actions.pending_invites.resend.notification'))
                ->success()
                ->send();
        });
    }
}
