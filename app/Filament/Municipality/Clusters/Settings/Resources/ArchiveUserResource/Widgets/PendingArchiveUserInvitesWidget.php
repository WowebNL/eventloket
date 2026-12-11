<?php

namespace App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Widgets;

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

/**
 * The archive invites of the current municipality that have not been
 * accepted yet. An invite can be linked to several municipalities, so
 * revoking it here only withdraws it for this municipality.
 */
class PendingArchiveUserInvitesWidget extends TableWidget
{
    use ListsMunicipalityInvites;

    #[Locked]
    public ?Municipality $record = null;

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->municipalityInvitesQuery()->whereNotNull('archive_role'))
            ->modelLabel(__('municipality/resources/archive_user.widgets.pending_invites.label'))
            ->pluralModelLabel(__('municipality/resources/archive_user.widgets.pending_invites.plural_label'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label(__('municipality/resources/archive_user.widgets.pending_invites.columns.name.label'))
                    ->searchable(),
                TextColumn::make('email')
                    ->label(__('municipality/resources/archive_user.widgets.pending_invites.columns.email.label'))
                    ->searchable(),
                TextColumn::make('archive_role')
                    ->label(__('municipality/resources/archive_user.widgets.pending_invites.columns.archive_role.label')),
                TextColumn::make('created_at')
                    ->label(__('municipality/resources/archive_user.widgets.pending_invites.columns.created_at.label'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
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
