<?php

namespace App\Filament\Shared\Resources\MunicipalityAdminUsers\Widgets;

use App\Enums\Role;
use App\Filament\Shared\Actions\ResendInviteAction;
use App\Filament\Shared\Actions\RevokeMunicipalityInviteAction;
use App\Filament\Shared\Actions\RevokeMunicipalityInvitesBulkAction;
use App\Filament\Shared\Widgets\Concerns\ListsMunicipalityInvites;
use App\Models\Municipality;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

class PendingMunicipalityAdminUserInvitesWidget extends TableWidget
{
    use ListsMunicipalityInvites;

    #[Locked]
    public ?Municipality $record = null;

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->municipalityInvitesQuery()
                ->whereIn('role', [Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin, Role::KoppelingBeheerder]))
            ->modelLabel(__('municipality/resources/municipality_admin.widgets.pending_invites.label'))
            ->pluralModelLabel(__('municipality/resources/municipality_admin.widgets.pending_invites.plural_label'))
            ->columns([
                TextColumn::make('email')
                    ->label(__('municipality/resources/municipality_admin.widgets.pending_invites.columns.email.label'))
                    ->searchable(),
                TextColumn::make('name')
                    ->label(__('municipality/resources/municipality_admin.widgets.pending_invites.columns.name.label'))
                    ->searchable(),
                TextColumn::make('role')
                    ->label(__('municipality/resources/municipality_admin.widgets.pending_invites.columns.role.label'))
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label(__('municipality/resources/municipality_admin.widgets.pending_invites.columns.created_at.label'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                //
            ])
            ->recordActions([
                ResendInviteAction::make(),
                RevokeMunicipalityInviteAction::make()
                    ->municipality(fn (): ?Municipality => $this->invitesMunicipality()),
            ])
            ->toolbarActions([
                RevokeMunicipalityInvitesBulkAction::make()
                    ->municipality(fn (): ?Municipality => $this->invitesMunicipality()),
            ]);
    }
}
