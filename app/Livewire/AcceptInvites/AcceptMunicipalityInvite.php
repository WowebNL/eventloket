<?php

namespace App\Livewire\AcceptInvites;

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use App\Models\User;
use App\Models\Users\MunicipalityUser;
use Illuminate\Contracts\Support\Htmlable;

class AcceptMunicipalityInvite extends AbstractAcceptInvite
{
    protected function getInviteModel(): MunicipalityInvite
    {
        return new MunicipalityInvite;
    }

    protected function getRole(): Role
    {
        /** @phpstan-ignore-next-line */
        return $this->invite->role;
    }

    protected function getPanelName(): string
    {
        return 'municipality';
    }

    protected function getTenantId(): ?int
    {
        /** @var Municipality|null $municipality */
        $municipality = $this->invite->municipalities->first();

        return $municipality?->id;
    }

    /**
     * Link the user to the invited municipalities. An existing account may
     * already belong to one of them, so the link is only added when missing.
     * An archive invite also grants the archive right in those
     * municipalities, next to the user's role, which stays as it is.
     */
    protected function attachTenantRelation(User $user): void
    {
        /** @var MunicipalityInvite $invite */
        $invite = $this->invite;

        /** @var ArchiveRole|null $archiveRole */
        $archiveRole = $invite->archive_role;

        $pivot = $archiveRole !== null ? ['archive_role' => $archiveRole->value] : [];

        $links = [];
        $previous = [];

        foreach ($invite->municipalities as $municipality) {
            $links[$municipality->getKey()] = $pivot;
            $previous[$municipality->getKey()] = $user->archiveRoleIn($municipality->getKey());
        }

        $user->municipalities()->syncWithoutDetaching($links);

        $user->unsetRelation('municipalities');

        // A role invite sets the role, also for an existing account. The
        // archive right on the pivot stays as it is. The user's own activity
        // logging records the change.
        /** @var Role $invitedRole */
        $invitedRole = $invite->role;

        if ($archiveRole === null && $user->role !== $invitedRole) {
            $user->role = $invitedRole;
            $user->save();
        }

        if ($archiveRole !== null) {
            foreach ($previous as $municipalityId => $previousRole) {
                // The invitee accepts, so they are the one who acts here.
                $user->recordArchiveRoleChange($municipalityId, $previousRole, $archiveRole, $user);
            }
        }
    }

    /**
     * A role invite changes the role of an existing account, which holds in
     * all its municipalities, so it is only accepted under the same rule the
     * invite form applies (see User::refusalForMunicipalityRoleInvite()).
     *
     * An archive right is held next to the role of a municipality account, so
     * only such an account can take on an archive invite, and only when the
     * link it brings does not carry its role into a municipality it was not
     * part of (see MunicipalityUser::canBeLinkedForArchiveRight()). Checked
     * again here because the account may have changed since the invite.
     */
    protected function canBeAcceptedBy(User $user): bool
    {
        /** @var MunicipalityInvite $invite */
        $invite = $this->invite;

        if ($invite->archive_role === null) {
            /** @var Role $role */
            $role = $invite->role;

            return $user->refusalForMunicipalityRoleInvite($role, $invite->municipalities->modelKeys()) === null;
        }

        if (! $user instanceof MunicipalityUser) {
            return false;
        }

        foreach ($invite->municipalities as $municipality) {
            if (! $user->canBeLinkedForArchiveRight($municipality->getKey())) {
                return false;
            }
        }

        return true;
    }

    public function getHeading(): string|Htmlable
    {
        /** @var MunicipalityInvite $invite */
        $invite = $this->invite;

        return __('municipality/pages/auth/accept-municipality-invite.heading', ['role' => strtolower($invite->getInvitedAsLabel())]);
    }

    public function getSubheading(): Htmlable|string|null
    {
        return $this->subheadingForSituation(__('municipality/pages/auth/accept-municipality-invite.subheading'));
    }
}
