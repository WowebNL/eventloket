<?php

namespace App\Models\Users;

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Models\Municipality;
use App\Models\User;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

class MunicipalityUser extends User implements FilamentUser, HasTenants
{
    public function municipalities(): BelongsToMany
    {
        return $this->belongsToMany(Municipality::class, 'municipality_user')
            ->withPivot('archive_role');
    }

    /**
     * Grant or revoke (null) the archive right of this user in a municipality
     * they belong to. Only the pivot changes: the user's role stays as it is.
     */
    public function setArchiveRoleIn(int $municipalityId, ?ArchiveRole $archiveRole): void
    {
        $previous = $this->archiveRoleIn($municipalityId);

        $this->municipalities()->updateExistingPivot($municipalityId, [
            'archive_role' => $archiveRole?->value,
        ]);

        $this->unsetRelation('municipalities');

        $this->recordArchiveRoleChange($municipalityId, $previous, $archiveRole);
    }

    /**
     * Whether an archive right in the given municipality can be granted to
     * this account without handing it more. A member of the municipality
     * already holds its role there; an archivist's role grants nothing beyond
     * what the right needs. Any other account would bring its own role into
     * the municipality along with the right.
     */
    public function canBeLinkedForArchiveRight(int $municipalityId): bool
    {
        return $this->role === Role::Archivist || $this->canAccessMunicipality($municipalityId);
    }

    public function canAccessMunicipality(int $municipalityId): bool
    {
        return $this->municipalities->contains($municipalityId);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'municipality';
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->municipalities;
    }

    /**
     * @phpstan-param Municipality $tenant
     */
    public function canAccessTenant(Model $tenant): bool
    {
        return $this->canAccessMunicipality($tenant->id);
    }

    #[Scope]
    protected function reviewers(Builder $query): void
    {
        $query->whereIn('role', Role::reviewerRoles());
    }

    #[Scope]
    protected function admins(Builder $query): void
    {
        $query->whereIn('role', [Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin]);
    }

    /**
     * Users holding an archive right in the given municipality, whatever their
     * role.
     */
    #[Scope]
    protected function archivists(Builder $query, int $municipalityId): void
    {
        $query->whereHas('municipalities', function (Builder $query) use ($municipalityId): void {
            $query->where('municipalities.id', $municipalityId)
                ->whereNotNull('municipality_user.archive_role');
        });
    }

    /**
     * The archive team of the given municipality: users holding an archive
     * right there, plus archivists linked to it without one. An archivist
     * has no other function, so without a right they would otherwise be in
     * no user list at all and could not be given a right or role again.
     */
    #[Scope]
    protected function archiveTeam(Builder $query, int $municipalityId): void
    {
        $query->where(function (Builder $query) use ($municipalityId): void {
            $query->whereHas('municipalities', function (Builder $query) use ($municipalityId): void {
                $query->where('municipalities.id', $municipalityId)
                    ->whereNotNull('municipality_user.archive_role');
            })->orWhere(function (Builder $query) use ($municipalityId): void {
                $query->where('role', Role::Archivist)
                    ->whereHas('municipalities', function (Builder $query) use ($municipalityId): void {
                        $query->where('municipalities.id', $municipalityId);
                    });
            });
        });
    }

    /**
     * Record in the activity log that this account was removed from a
     * municipality. The link lives on the municipality_user pivot, which the
     * model's own activity logging does not see, and it carries read access
     * to the municipality's zaken, so every removal is recorded, also when
     * no archive right was held. The causer is the logged in user.
     */
    public function recordMunicipalityRemoval(int $municipalityId, ?ArchiveRole $previousArchiveRole): void
    {
        activity()
            ->performedOn($this)
            ->causedBy(auth()->user())
            ->event('municipality_membership_removed')
            ->withProperties([
                'municipality_id' => $municipalityId,
                'archive_role' => $previousArchiveRole?->value,
            ])
            ->log('Removed from municipality.');
    }

    /**
     * Whether this account belongs to no municipality other than the given
     * one. A role holds in every municipality of the account, so only then
     * can an admin of that municipality change it without changing what the
     * account may do elsewhere.
     */
    public function belongsOnlyToMunicipality(int $municipalityId): bool
    {
        return $this->municipalities()
            ->where('municipalities.id', '!=', $municipalityId)
            ->doesntExist();
    }

    #[Scope]
    protected function coordinators(Builder $query): void
    {
        $query->where('role', Role::Coordinator);
    }
}
