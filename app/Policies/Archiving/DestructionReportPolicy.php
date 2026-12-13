<?php

namespace App\Policies\Archiving;

use App\Enums\ArchiveRole;
use App\Models\Archiving\DestructionReport;
use App\Models\User;
use App\Models\Users\MunicipalityUser;

/**
 * Destruction reports are immutable legal records: read only, no create,
 * update or delete through any interactive path.
 */
class DestructionReportPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasArchiveRoleInCurrentMunicipality();
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, DestructionReport $destructionReport): bool
    {
        return $user instanceof MunicipalityUser
            && $user->canAccessMunicipality($destructionReport->municipality_id)
            && $user->hasArchiveRole(null, $destructionReport->municipality_id);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Determine whether the user can re-render the PDF of this report.
     *
     * Not an exception to the immutability above: the stored row is the record
     * and is never touched, this only renders it to a file again when that file
     * is missing. The coordinator keeps the archive, so it is theirs to repair.
     */
    public function regenerate(User $user, DestructionReport $destructionReport): bool
    {
        return $user instanceof MunicipalityUser
            && $user->canAccessMunicipality($destructionReport->municipality_id)
            && $user->archiveRoleIn($destructionReport->municipality_id) === ArchiveRole::Coordinator;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, DestructionReport $destructionReport): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, DestructionReport $destructionReport): bool
    {
        return false;
    }
}
