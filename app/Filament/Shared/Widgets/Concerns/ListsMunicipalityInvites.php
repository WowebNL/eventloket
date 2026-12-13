<?php

namespace App\Filament\Shared\Widgets\Concerns;

use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;

/**
 * For a pending invites widget that belongs to one municipality. The using
 * widget declares the municipality it was opened for as a locked public
 * $record, so it cannot be swapped from the browser.
 */
trait ListsMunicipalityInvites
{
    /**
     * The municipality the list belongs to: the current tenant in the
     * municipality panel, the municipality the list was opened for in the
     * admin panel.
     */
    protected function invitesMunicipality(): ?Municipality
    {
        $tenant = Filament::getTenant();

        if ($tenant instanceof Municipality) {
            return $tenant;
        }

        return $this->record;
    }

    /**
     * The invites linked to that municipality, or none without one.
     *
     * @return Builder<MunicipalityInvite>
     */
    protected function municipalityInvitesQuery(): Builder
    {
        $municipality = $this->invitesMunicipality();

        if (! $municipality) {
            return MunicipalityInvite::query()->whereRaw('1 = 0');
        }

        return MunicipalityInvite::query()
            ->whereHas('municipalities', fn (Builder $query): Builder => $query->where('municipalities.id', $municipality->id));
    }
}
