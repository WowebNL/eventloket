<?php

namespace App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Widgets;

use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The archive invites of the current municipality that have not been
 * accepted yet. An invite can be linked to several municipalities, so
 * revoking it here only withdraws it for this municipality.
 */
class PendingArchiveUserInvitesWidget extends TableWidget
{
    public ?Municipality $record = null;

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Municipality) {
                    return MunicipalityInvite::query()->whereRaw('1 = 0');
                }

                return MunicipalityInvite::query()
                    ->whereNotNull('archive_role')
                    ->whereHas('municipalities', fn (Builder $query): Builder => $query->where('municipalities.id', $tenant->id));
            })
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
                Action::make('resend')
                    ->label(__('municipality/resources/archive_user.widgets.pending_invites.actions.resend.label'))
                    ->icon('heroicon-o-paper-airplane')
                    ->requiresConfirmation()
                    ->modalDescription(__('municipality/resources/archive_user.widgets.pending_invites.actions.resend.description'))
                    ->authorize('resend')
                    ->action(function (MunicipalityInvite $record): void {
                        $record->resend();

                        Notification::make()
                            ->title(__('municipality/resources/archive_user.widgets.pending_invites.actions.resend.notification'))
                            ->success()
                            ->send();
                    }),
                Action::make('revoke')
                    ->label(__('municipality/resources/archive_user.widgets.pending_invites.actions.revoke.label'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('municipality/resources/archive_user.widgets.pending_invites.actions.revoke.description'))
                    ->authorize('delete')
                    ->action(function (MunicipalityInvite $record): void {
                        $this->revoke(collect([$record]));
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('revoke')
                    ->label(__('municipality/resources/archive_user.widgets.pending_invites.actions.revoke.label'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('municipality/resources/archive_user.widgets.pending_invites.actions.revoke.description'))
                    ->authorizeIndividualRecords('delete')
                    ->action(function (Collection $records): void {
                        $this->revoke($records);
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /**
     * @param  Collection<int, MunicipalityInvite>  $invites
     */
    private function revoke(Collection $invites): void
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Municipality) {
            return;
        }

        foreach ($invites as $invite) {
            $invite->revokeFor($tenant->id);
        }

        Notification::make()
            ->title(__('municipality/resources/archive_user.widgets.pending_invites.actions.revoke.notification'))
            ->success()
            ->send();
    }
}
