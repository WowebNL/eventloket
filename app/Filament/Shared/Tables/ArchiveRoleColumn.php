<?php

namespace App\Filament\Shared\Tables;

use App\Enums\ArchiveRole;
use App\Models\Municipality;
use App\Models\Users\MunicipalityUser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Contracts\HasTable;

/**
 * An inline select for the archive right a user holds in one municipality.
 *
 * The right lives on the municipality_user pivot, next to the user's role, so
 * changing it never touches users.role. The municipality is the panel's
 * tenant, or the owner record when the table is a relation manager of a
 * municipality.
 */
class ArchiveRoleColumn
{
    public static function make(bool $allowNone = true): SelectColumn
    {
        return SelectColumn::make('archive_role')
            ->label(__('municipality/resources/archive_user.columns.archive_role.label'))
            ->options(ArchiveRole::options())
            ->placeholder(__('municipality/resources/archive_user.columns.archive_role.none'))
            ->selectablePlaceholder($allowNone)
            ->getStateUsing(function (MunicipalityUser $record, HasTable $livewire): ?string {
                $municipality = self::municipality($livewire);

                return $municipality === null ? null : $record->archiveRoleIn($municipality->id)?->value;
            })
            ->updateStateUsing(function (MunicipalityUser $record, HasTable $livewire, mixed $state) use ($allowNone): ?string {
                $municipality = self::municipality($livewire);

                if ($municipality === null || ! $record->canAccessMunicipality($municipality->id)) {
                    return null;
                }

                $archiveRole = is_string($state) ? ArchiveRole::tryFrom($state) : null;

                // Hiding the empty option is only a UI hint, so an empty or
                // unknown value is refused here when the column may not
                // clear the right; revoking then goes through its own action.
                if ($archiveRole === null && ! $allowNone) {
                    return $record->archiveRoleIn($municipality->id)?->value;
                }

                $record->setArchiveRoleIn($municipality->id, $archiveRole);

                Notification::make()
                    ->title(__('municipality/resources/archive_user.columns.archive_role.notification'))
                    ->success()
                    ->send();

                return $archiveRole?->value;
            })
            // An inline editable column saves without consulting the model
            // policy, so the policy check is applied here.
            ->disabled(fn (MunicipalityUser $record): bool => ! auth()->user()->can('update', $record))
            ->hidden(fn (HasTable $livewire): bool => self::municipality($livewire) === null);
    }

    public static function municipality(HasTable $livewire): ?Municipality
    {
        if ($livewire instanceof RelationManager) {
            $owner = $livewire->getOwnerRecord();

            return $owner instanceof Municipality ? $owner : null;
        }

        $tenant = Filament::getTenant();

        return $tenant instanceof Municipality ? $tenant : null;
    }
}
