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
use Filament\Actions\ActionGroup;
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
                ArchiveRoleColumn::make(allowNone: false)
                    // Without a right the select has to show that, instead of
                    // the first right as if it were held; picking "none" there
                    // changes nothing, picking a right grants it.
                    ->selectablePlaceholder(fn (MunicipalityUser $record): bool => self::isArchivistWithoutRight($record)),
                TextColumn::make('role')
                    ->label(__('municipality/resources/archive_user.columns.role.label'))
                    ->description(fn (MunicipalityUser $record): ?string => self::isArchivistWithoutRight($record)
                        ? __('municipality/resources/archive_user.columns.role.without_right')
                        : null),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
                ActionGroup::make([
                    self::grantArchiveRoleAction(),
                    self::changeRoleAction(),
                    self::revokeArchiveRoleAction(),
                ])->tooltip(__('municipality/resources/archive_user.actions.group.tooltip')),
            ])
            ->toolbarActions([
                //
            ]);
    }

    /**
     * Give an archivist who is linked to this municipality without a right a
     * right again. Only the pivot changes; the role stays archivist.
     */
    public static function grantArchiveRoleAction(): Action
    {
        return Action::make('grantArchiveRole')
            ->label(__('municipality/resources/archive_user.actions.grant.label'))
            ->icon('heroicon-o-key')
            ->modalSubmitActionLabel(__('municipality/resources/archive_user.actions.grant.submit'))
            ->schema([
                Select::make('archive_role')
                    ->label(__('municipality/resources/archive_user.columns.archive_role.label'))
                    ->options(ArchiveRole::options())
                    ->required(),
            ])
            ->visible(fn (MunicipalityUser $record): bool => self::isArchivistWithoutRight($record))
            ->authorize(fn (MunicipalityUser $record): bool => auth()->user()->can('update', $record))
            ->action(function (MunicipalityUser $record, array $data): void {
                $tenant = Filament::getTenant();
                $archiveRole = ArchiveRole::tryFrom((string) ($data['archive_role'] ?? ''));

                // Checked again here: visibility is a hint, the record and the
                // submitted value are not.
                if (! $tenant instanceof Municipality
                    || $archiveRole === null
                    || ! self::isArchivistWithoutRight($record)) {
                    return;
                }

                $record->setArchiveRoleIn($tenant->id, $archiveRole);

                Notification::make()
                    ->title(__('municipality/resources/archive_user.actions.grant.notification'))
                    ->success()
                    ->send();
            });
    }

    /**
     * Give an archivist one of the roles the reviewer screens hand out, for
     * someone who should work in this municipality in another function. Any
     * archive right they hold stays, next to the new role. A role holds in
     * every municipality of the account, so this is only possible for an
     * account that belongs to this municipality alone.
     */
    public static function changeRoleAction(): Action
    {
        return Action::make('changeRole')
            ->label(__('municipality/resources/archive_user.actions.change_role.label'))
            ->icon('heroicon-o-arrows-right-left')
            ->modalDescription(__('municipality/resources/archive_user.actions.change_role.description'))
            ->modalSubmitActionLabel(__('municipality/resources/archive_user.actions.change_role.submit'))
            ->schema([
                Select::make('role')
                    ->label(__('municipality/resources/archive_user.columns.role.label'))
                    ->options(self::roleOptions())
                    ->required(),
            ])
            ->visible(fn (MunicipalityUser $record): bool => $record->role === Role::Archivist)
            ->disabled(fn (MunicipalityUser $record): bool => ! self::belongsOnlyToTenant($record))
            ->tooltip(fn (MunicipalityUser $record): ?string => self::belongsOnlyToTenant($record)
                ? null
                : __('municipality/resources/archive_user.actions.change_role.other_municipality'))
            ->authorize(fn (MunicipalityUser $record): bool => auth()->user()->can('update', $record))
            ->action(function (MunicipalityUser $record, array $data): void {
                $role = Role::tryFrom((string) ($data['role'] ?? ''));

                if ($role === null
                    || ! array_key_exists($role->value, self::roleOptions())
                    || $record->role !== Role::Archivist
                    || ! self::belongsOnlyToTenant($record)) {
                    return;
                }

                $record->role = $role;
                $record->save();

                Notification::make()
                    ->title(__('municipality/resources/archive_user.actions.change_role.notification'))
                    ->success()
                    ->send();
            });
    }

    /**
     * Take the archive right in this municipality away. The account itself
     * stays: a user with another role keeps that role and their membership of
     * the municipality. An archivist has no other function here, so they are
     * also detached from the municipality. For an archivist without a right
     * the same action only removes them from the municipality.
     */
    public static function revokeArchiveRoleAction(): Action
    {
        return Action::make('revokeArchiveRole')
            ->label(fn (MunicipalityUser $record): string => self::isArchivistWithoutRight($record)
                ? __('municipality/resources/archive_user.actions.revoke.label_without_right')
                : __('municipality/resources/archive_user.actions.revoke.label'))
            ->icon('heroicon-o-user-minus')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (MunicipalityUser $record): string => self::isArchivistWithoutRight($record)
                ? __('municipality/resources/archive_user.actions.revoke.label_without_right')
                : __('municipality/resources/archive_user.actions.revoke.label'))
            ->modalDescription(fn (MunicipalityUser $record): string => $record->role === Role::Archivist
                ? __('municipality/resources/archive_user.actions.revoke.description_archivist')
                : __('municipality/resources/archive_user.actions.revoke.description'))
            ->authorize(fn (MunicipalityUser $record): bool => auth()->user()->can('update', $record))
            ->action(function (MunicipalityUser $record): void {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Municipality) {
                    return;
                }

                $withoutRight = self::isArchivistWithoutRight($record);

                if ($record->role === Role::Archivist) {
                    $previous = $record->archiveRoleIn($tenant->id);

                    $record->municipalities()->detach($tenant->id);

                    $record->recordArchiveRoleChange($tenant->id, $previous, null);
                    $record->recordMunicipalityRemoval($tenant->id, $previous);
                } else {
                    $record->setArchiveRoleIn($tenant->id, null);
                }

                Notification::make()
                    ->title($withoutRight
                        ? __('municipality/resources/archive_user.actions.revoke.notification_without_right')
                        : __('municipality/resources/archive_user.actions.revoke.notification'))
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
        return parent::getEloquentQuery()->archiveTeam($tenant->id);
    }

    /**
     * An archivist linked to the current municipality without an archive
     * right there: listed so a right or another role can be given again.
     */
    public static function isArchivistWithoutRight(MunicipalityUser $record): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Municipality
            && $record->role === Role::Archivist
            && $record->canAccessMunicipality($tenant->id)
            && $record->archiveRoleIn($tenant->id) === null;
    }

    private static function belongsOnlyToTenant(MunicipalityUser $record): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Municipality
            && $record->canAccessMunicipality($tenant->id)
            && $record->belongsOnlyToMunicipality($tenant->id);
    }

    /**
     * The roles the reviewer form hands out (see ReviewerUserForm).
     *
     * @return array<string, string>
     */
    private static function roleOptions(): array
    {
        $options = [];

        foreach ([Role::Reviewer, Role::Coordinator, Role::MunicipalityAdmin, Role::ReviewerMunicipalityAdmin] as $role) {
            $options[$role->value] = $role->getLabel();
        }

        return $options;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListArchiveUsers::route('/'),
            'edit' => EditArchiveUser::route('/{record}/edit'),
        ];
    }
}
