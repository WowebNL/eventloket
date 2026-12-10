<?php

namespace App\Policies;

use App\Enums\AdvisoryRole;
use App\Enums\Role;
use App\Models\AdvisoryInvite;
use App\Models\User;
use App\Models\Users\AdminUser;
use App\Models\Users\AdvisorUser;
use App\Models\Users\MunicipalityUser;

class AdvisoryInvitePolicy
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
    public function view(User $user, AdvisoryInvite $advisoryInvite): bool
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
    public function update(User $user, AdvisoryInvite $advisoryInvite): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, AdvisoryInvite $advisoryInvite): bool
    {
        if ($user instanceof AdminUser) {
            return true;
        }

        // An advisory admin invites colleagues, so they also manage the
        // pending invites of their own advisory.
        if ($user instanceof AdvisorUser) {
            return $user->canAccessAdvisory($advisoryInvite->advisory_id, AdvisoryRole::Admin);
        }

        if (in_array($user->role, [Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin])) {
            // Check if the user has access to one of the municipalities of the advisory
            /** @var MunicipalityUser $user */
            return $user->municipalities->pluck('id')
                ->intersect($advisoryInvite->advisory->municipalities->pluck('id'))
                ->isNotEmpty();
        }

        return false;
    }

    /**
     * Determine whether the user can send the invite again: whoever may
     * withdraw it.
     */
    public function resend(User $user, AdvisoryInvite $advisoryInvite): bool
    {
        return $this->delete($user, $advisoryInvite);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, AdvisoryInvite $advisoryInvite): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, AdvisoryInvite $advisoryInvite): bool
    {
        return false;
    }
}
