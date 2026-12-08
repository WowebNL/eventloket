<?php

namespace App\Policies\Archiving;

use App\Enums\ArchiveRole;
use App\Models\Archiving\DestructionListItem;
use App\Models\User;
use App\Models\Users\MunicipalityUser;

class DestructionListItemPolicy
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
    public function view(User $user, DestructionListItem $destructionListItem): bool
    {
        return $this->holds($user, $destructionListItem);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->hasArchiveRoleInCurrentMunicipality(ArchiveRole::Coordinator);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, DestructionListItem $destructionListItem): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, DestructionListItem $destructionListItem): bool
    {
        return $this->holds($user, $destructionListItem, ArchiveRole::Coordinator)
            && $destructionListItem->destructionList->status->isEditable();
    }

    /**
     * Whether the user holds the given archive right (or any, when none is
     * given) in the municipality the item's list belongs to.
     */
    private function holds(User $user, DestructionListItem $destructionListItem, ?ArchiveRole $archiveRole = null): bool
    {
        $municipalityId = $destructionListItem->destructionList->municipality_id;

        return $user instanceof MunicipalityUser
            && $user->canAccessMunicipality($municipalityId)
            && $user->hasArchiveRole($archiveRole, $municipalityId);
    }
}
