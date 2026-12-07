<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;
use App\Models\Users\AdminUser;
use App\Models\Users\ArchivistUser;

/**
 * User records are hydrated into the class of their role, so every role needs
 * its own policy: a check against a hydrated ArchivistUser does not
 * fall back to MunicipalityUserPolicy.
 */
class ArchivistUserPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin]);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, ArchivistUser $archivistUser): bool
    {
        return $user instanceof AdminUser;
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
    public function update(User $user, ArchivistUser $archivistUser): bool
    {
        return $this->managesMunicipalityOf($user, $archivistUser);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, ArchivistUser $archivistUser): bool
    {
        return $this->managesMunicipalityOf($user, $archivistUser);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, ArchivistUser $archivistUser): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, ArchivistUser $archivistUser): bool
    {
        return false;
    }

    /**
     * A municipality admin only manages archive users of their own
     * municipalities; an application admin manages all of them.
     */
    private function managesMunicipalityOf(User $user, ArchivistUser $archivistUser): bool
    {
        if ($user->role === Role::Admin) {
            return true;
        }

        if (! in_array($user->role, [Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin])) {
            return false;
        }

        return $archivistUser->municipalities()
            ->whereIn('municipalities.id', $user->municipalities()->pluck('municipalities.id'))
            ->exists();
    }
}
