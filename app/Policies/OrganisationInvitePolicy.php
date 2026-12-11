<?php

namespace App\Policies;

use App\Enums\OrganisationRole;
use App\Models\OrganisationInvite;
use App\Models\User;
use App\Models\Users\AdminUser;
use App\Models\Users\OrganiserUser;

class OrganisationInvitePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return false;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, OrganisationInvite $organisationInvite): bool
    {
        return false;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, OrganisationInvite $organisationInvite): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, OrganisationInvite $organisationInvite): bool
    {
        if ($user instanceof AdminUser) {
            return true;
        }

        if ($user instanceof OrganiserUser) {
            return $user->canAccessOrganisation($organisationInvite->organisation_id, OrganisationRole::Admin);
        }

        return false;
    }

    /**
     * Determine whether the user can send the invite again: whoever may
     * withdraw it.
     */
    public function resend(User $user, OrganisationInvite $organisationInvite): bool
    {
        return $this->delete($user, $organisationInvite);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, OrganisationInvite $organisationInvite): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, OrganisationInvite $organisationInvite): bool
    {
        return false;
    }
}
