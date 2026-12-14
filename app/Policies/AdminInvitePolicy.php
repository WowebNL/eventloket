<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\AdminInvite;
use App\Models\User;

class AdminInvitePolicy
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
    public function view(User $user, AdminInvite $adminInvite): bool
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
    public function update(User $user, AdminInvite $adminInvite): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, AdminInvite $adminInvite): bool
    {
        return $user->role === Role::Admin;
    }

    /**
     * Determine whether the user can send the invite again: whoever may
     * withdraw it.
     */
    public function resend(User $user, AdminInvite $adminInvite): bool
    {
        return $this->delete($user, $adminInvite);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, AdminInvite $adminInvite): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, AdminInvite $adminInvite): bool
    {
        return false;
    }
}
