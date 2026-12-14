<?php

namespace App\Filament\Shared\Actions\Concerns;

use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use Closure;
use Filament\Notifications\Notification;

/**
 * A municipality invite can be linked to several municipalities. Revoking
 * it from a list only withdraws it for the municipality that list belongs
 * to; the invite itself is deleted once no municipality is left.
 */
trait RevokesMunicipalityInvites
{
    protected Closure|Municipality|null $municipality = null;

    /**
     * The municipality the invites are withdrawn for.
     */
    public function municipality(Closure|Municipality|null $municipality): static
    {
        $this->municipality = $municipality;

        return $this;
    }

    public function getMunicipality(): ?Municipality
    {
        $municipality = $this->evaluate($this->municipality);

        return $municipality instanceof Municipality ? $municipality : null;
    }

    protected function setUpRevoke(): void
    {
        $this->label(__('shared/actions.pending_invites.revoke.label'));

        $this->icon('heroicon-o-x-mark');

        $this->color('danger');

        $this->requiresConfirmation();

        $this->modalDescription(__('shared/actions.pending_invites.revoke.description'));
    }

    /**
     * @param  iterable<MunicipalityInvite>  $invites
     */
    protected function revokeInvites(iterable $invites): void
    {
        $municipality = $this->getMunicipality();

        // Without a municipality there is nothing to withdraw the invites
        // for; deleting them would withdraw them everywhere.
        if (! $municipality) {
            return;
        }

        foreach ($invites as $invite) {
            $invite->revokeFor($municipality->id);
        }

        Notification::make()
            ->title(__('shared/actions.pending_invites.revoke.notification'))
            ->success()
            ->send();
    }
}
