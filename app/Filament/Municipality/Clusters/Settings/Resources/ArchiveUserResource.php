<?php

namespace App\Filament\Municipality\Clusters\Settings\Resources;

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Filament\Municipality\Clusters\Settings;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\EditArchiveUser;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\ListArchiveUsers;
use App\Filament\Shared\Pages\EditProfile;
use App\Filament\Shared\Tables\ArchiveRoleColumn;
use App\Models\Municipality;
use App\Models\User;
use App\Models\Users\MunicipalityUser;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ArchiveUserResource extends Resource
{
    protected static ?string $model = MunicipalityUser::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    protected static ?int $navigationSort = 1;

    protected static ?string $cluster = Settings::class;

    protected static ?string $tenantOwnershipRelationshipName = 'municipalities';

    public static function getModelLabel(): string
    {
        return __('municipality/resources/archive_user.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('municipality/resources/archive_user.plural_label');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                EditProfile::getFirstNameFormComponent(),
                EditProfile::getLastNameFormComponent(),
                // The archive right in this municipality, stored on the
                // municipality_user pivot by EditArchiveUser. The user's role
                // is managed on the user screens and is left alone here.
                Select::make('archive_role')
                    ->label(__('municipality/resources/archive_user.columns.archive_role.label'))
                    ->options(ArchiveRole::options())
                    ->selectablePlaceholder(false)
                    ->required(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('municipality/resources/archive_user.columns.name.label'))
                    ->description(fn (User $record): string => $record->email)
                    ->searchable(),
                ArchiveRoleColumn::make(allowNone: false),
                TextColumn::make('role')
                    ->label(__('municipality/resources/archive_user.columns.role.label')),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
                self::revokeArchiveRoleAction(),
            ])
            ->toolbarActions([
                //
            ]);
    }

    /**
     * Take the archive right in this municipality away. The account itself
     * stays: a user with another role keeps that role and their membership of
     * the municipality. An archivist has no other function here, so they are
     * also detached from the municipality.
     */
    public static function revokeArchiveRoleAction(): Action
    {
        return Action::make('revokeArchiveRole')
            ->label(__('municipality/resources/archive_user.actions.revoke.label'))
            ->icon('heroicon-o-user-minus')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('municipality/resources/archive_user.actions.revoke.description'))
            ->authorize(fn (MunicipalityUser $record): bool => auth()->user()->can('update', $record))
            ->action(function (MunicipalityUser $record): void {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Municipality) {
                    return;
                }

                if ($record->role === Role::Archivist) {
                    $previous = $record->archiveRoleIn($tenant->id);

                    $record->municipalities()->detach($tenant->id);

                    $record->recordArchiveRoleChange($tenant->id, $previous, null);
                } else {
                    $record->setArchiveRoleIn($tenant->id, null);
                }

                Notification::make()
                    ->title(__('municipality/resources/archive_user.actions.revoke.notification'))
                    ->success()
                    ->send();
            });
    }

    public static function getEloquentQuery(): Builder
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Municipality) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        /** @phpstan-ignore-next-line */
        return parent::getEloquentQuery()->archivists($tenant->id);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListArchiveUsers::route('/'),
            'edit' => EditArchiveUser::route('/{record}/edit'),
        ];
    }
}
