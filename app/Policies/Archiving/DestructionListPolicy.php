<?php

namespace App\Policies\Archiving;

use App\Enums\ArchiveRole;
use App\Enums\DestructionListStatus;
use App\Models\Archiving\DestructionList;
use App\Models\Municipality;
use App\Models\User;
use App\Models\Users\MunicipalityUser;

class DestructionListPolicy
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
    public function view(User $user, DestructionList $destructionList): bool
    {
        return $this->holds($user, $destructionList);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->hasArchiveRoleInCurrentMunicipality(ArchiveRole::Coordinator);
    }

    /**
     * Determine whether the user can create a list for this municipality.
     *
     * A municipality whose zaaktypen all live on its own ZGW instance destroys
     * in that instance: it is the zorgdrager there, its selectielijst governs,
     * and the credentials it issues us are not authorised to delete. Such a
     * municipality keeps the archive cluster to read its destruction reports,
     * but cannot start a destruction from here.
     */
    public function createForMunicipality(User $user, Municipality $municipality): bool
    {
        return $user instanceof MunicipalityUser
            && $user->canAccessMunicipality($municipality->id)
            && $user->archiveRoleIn($municipality->id) === ArchiveRole::Coordinator
            && $municipality->archivesInEventloket();
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, DestructionList $destructionList): bool
    {
        return $this->holds($user, $destructionList, ArchiveRole::Coordinator)
            && $destructionList->status->isEditable();
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, DestructionList $destructionList): bool
    {
        return $this->holds($user, $destructionList, ArchiveRole::Coordinator)
            && $destructionList->status->isEditable();
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, DestructionList $destructionList): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, DestructionList $destructionList): bool
    {
        return false;
    }

    /**
     * Determine whether the user can submit the list for review.
     */
    public function submitForReview(User $user, DestructionList $destructionList): bool
    {
        return $this->holds($user, $destructionList, ArchiveRole::Coordinator)
            && $destructionList->canTransitionTo(DestructionListStatus::ReadyToReview);
    }

    /**
     * Determine whether the user can review (approve or request changes on) the list.
     *
     * The author of a list never reviews it, whatever right they hold now:
     * archive rights can be switched, and destruction rests on a second
     * person approving what the coordinator compiled.
     */
    public function review(User $user, DestructionList $destructionList): bool
    {
        return (int) $destructionList->created_by_user_id !== (int) $user->getKey()
            && $this->holds($user, $destructionList, ArchiveRole::Reviewer)
            && $destructionList->status === DestructionListStatus::ReadyToReview;
    }

    /**
     * Determine whether the user can confirm the actual destruction.
     */
    public function confirm(User $user, DestructionList $destructionList): bool
    {
        return $this->holds($user, $destructionList, ArchiveRole::Coordinator)
            && $destructionList->status === DestructionListStatus::Approved;
    }

    /**
     * Determine whether the user can retry a failed destruction.
     */
    public function retry(User $user, DestructionList $destructionList): bool
    {
        return $this->holds($user, $destructionList, ArchiveRole::Coordinator)
            && $destructionList->status === DestructionListStatus::Failed;
    }

    /**
     * Determine whether the user can regenerate the destruction report of a
     * destroyed list. The report itself stays immutable: this only rebuilds
     * a report or PDF that is missing.
     */
    public function regenerateReport(User $user, DestructionList $destructionList): bool
    {
        return $this->holds($user, $destructionList, ArchiveRole::Coordinator)
            && $destructionList->status === DestructionListStatus::Deleted;
    }

    /**
     * Whether the user holds the given archive right (or any, when none is
     * given) in the municipality the list belongs to.
     */
    private function holds(User $user, DestructionList $destructionList, ?ArchiveRole $archiveRole = null): bool
    {
        return $user instanceof MunicipalityUser
            && $user->canAccessMunicipality($destructionList->municipality_id)
            && $user->hasArchiveRole($archiveRole, $destructionList->municipality_id);
    }
}
