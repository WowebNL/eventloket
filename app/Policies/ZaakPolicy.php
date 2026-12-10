<?php

namespace App\Policies;

use App\Enums\AdviceStatus;
use App\Enums\Role;
use App\Enums\ZaakDocumentAccess;
use App\Models\User;
use App\Models\Users\AdvisorUser;
use App\Models\Users\MunicipalityUser;
use App\Models\Users\OrganiserUser;
use App\Models\Zaak;

class ZaakPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return match ($user->role) {
            Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin, Role::Coordinator, Role::Reviewer, Role::Organiser => true,
            Role::Advisor => true,
            Role::Admin => true,
            // Read-only access to its municipality's zaken (filtered in view()).
            Role::KoppelingBeheerder => true,
            Role::Archivist => true,
        };
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Zaak $zaak): bool
    {
        if ($user instanceof OrganiserUser) {
            return $user->canAccessOrganisation($zaak->organisation_id);
        }

        if ($user instanceof AdvisorUser) {
            if ($user->advisories->where('can_view_any_zaak', true)->isNotEmpty()) {
                return true;
            }

            $advisoryIds = $zaak->adviceThreads()
                ->where('advice_status', '!=', AdviceStatus::Concept)
                ->pluck('advisory_id');

            return $user->advisories->pluck('id')->intersect($advisoryIds)->isNotEmpty();
        }

        return match ($user->role) {
            /** @phpstan-ignore-next-line */
            Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin, Role::Coordinator, Role::Reviewer, Role::KoppelingBeheerder => $user->canAccessMunicipality($zaak->zaaktype->municipality_id),
            Role::Admin => true,
            Role::Archivist => $this->archivistWorksInMunicipalityOf($user, $zaak),
            default => false,
        };
    }

    public function viewActivity(User $user, Zaak $zaak)
    {
        return match ($user->role) {
            /** @phpstan-ignore-next-line */
            Role::Reviewer, Role::Coordinator, Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin => $user->canAccessMunicipality($zaak->zaaktype->municipality_id),
            Role::Archivist => $this->archivistWorksInMunicipalityOf($user, $zaak),
            Role::Admin => true,
            default => false,
        };
    }

    /**
     * An archivist works in a municipality through its archive right, see
     * MunicipalityUser::canWorkInMunicipality(). A zaak whose zaaktype has no
     * municipality belongs to none, so no archive right covers it.
     */
    private function archivistWorksInMunicipalityOf(User $user, Zaak $zaak): bool
    {
        $municipalityId = $zaak->zaaktype->municipality_id;

        return $municipalityId !== null
            && $user instanceof MunicipalityUser
            && $user->canWorkInMunicipality($municipalityId);
    }

    public function uploadDocument(User $user, Zaak $zaak)
    {
        // A closed zaak no longer takes new documents, for any role.
        if ($zaak->isClosed()) {
            return false;
        }

        if ($user instanceof AdvisorUser) {
            // Without the documents tab an advisor never adds documents through
            // it, also not with read-only access. Attachments to a message in an
            // advice question follow their own route and are not decided here.
            if ($zaak->documentAccessFor($user) !== ZaakDocumentAccess::Full) {
                return false;
            }

            $advisoryIds = $zaak->adviceThreads
                ->where('advice_status', '!=', AdviceStatus::Concept)
                ->pluck('advisory_id');
            $userAdvisoryIds = $user->advisories->pluck('id');

            return $advisoryIds->intersect($userAdvisoryIds)->isNotEmpty();
        }

        return match ($user->role) {
            /** @phpstan-ignore-next-line */
            Role::Reviewer, Role::Coordinator, Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin => $user->canAccessMunicipality($zaak->zaaktype->municipality_id),
            /** @phpstan-ignore-next-line */
            Role::Organiser => $user->canAccessOrganisation($zaak->organisation_id),
            Role::Admin => true,
            default => false,
        };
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
    public function update(User $user, Zaak $zaak): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Zaak $zaak): bool
    {
        return $user->role === Role::Admin;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Zaak $zaak): bool
    {
        return $user->role === Role::Admin;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Zaak $zaak): bool
    {
        return false;
    }
}
