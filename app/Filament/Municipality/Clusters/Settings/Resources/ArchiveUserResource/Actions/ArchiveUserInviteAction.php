<?php

namespace App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Actions;

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Filament\Shared\Actions\InviteAction;
use App\Mail\MunicipalityInviteMail;
use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use App\Models\User;
use App\Models\Users\MunicipalityUser;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class ArchiveUserInviteAction
{
    public static function make(): Action
    {
        return InviteAction::make()
            ->modelLabel(__('municipality/resources/archive_user.label'))
            ->schema([
                TextInput::make('name')
                    ->label(__('municipality/resources/archive_user.actions.invite.form.name.label'))
                    ->maxLength(255),
                TextInput::make('email')
                    ->label(__('municipality/resources/archive_user.actions.invite.form.email.label'))
                    ->email()
                    ->required()
                    ->rules([
                        fn () => function (string $attribute, $value, Closure $fail) {
                            if (! is_string($value)) {
                                return;
                            }

                            if ($reason = self::refusalForOpenInvite($value)) {
                                $fail(__("municipality/resources/archive_user.actions.invite.form.email.validation.{$reason}"));

                                return;
                            }

                            if ($reason = self::refusalForExistingAccount($value)) {
                                $fail(__("municipality/resources/archive_user.actions.invite.form.email.validation.{$reason}"));
                            }
                        },
                    ])
                    ->maxLength(255),
                Select::make('role')
                    ->label(__('municipality/resources/archive_user.actions.invite.form.role.label'))
                    ->options(ArchiveRole::options())
                    ->required(),
            ])
            ->action(function ($data) {
                /** @var Municipality $tenant */
                $tenant = Filament::getTenant();

                $municipalityInvite = MunicipalityInvite::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    // A new account becomes an archivist; an existing account
                    // keeps its own role and only gains the archive right.
                    'role' => Role::Archivist,
                    'archive_role' => ArchiveRole::from($data['role']),
                    'token' => Str::uuid(),
                ]);

                $municipalityInvite->municipalities()->attach($tenant->id);

                Mail::to($municipalityInvite->email)
                    ->send(new MunicipalityInviteMail($municipalityInvite));

                Notification::make()
                    ->title(__('municipality/resources/archive_user.actions.invite.notification.title'))
                    ->success()
                    ->send();
            });
    }

    /**
     * An address has at most one open municipality invite, across all
     * municipalities and roles. When that invite is an archive invite of this
     * municipality, the admin can send it again or revoke it from the pending
     * invites; any other invite is out of their reach. Returns the reason to
     * refuse, or null when the address has no open invite.
     */
    private static function refusalForOpenInvite(string $email): ?string
    {
        $invites = MunicipalityInvite::where('email', strtolower($email));

        if (! $invites->exists()) {
            return null;
        }

        /** @var Municipality $tenant */
        $tenant = Filament::getTenant();

        $isPendingHere = (clone $invites)
            ->whereNotNull('archive_role')
            ->whereHas('municipalities', fn (Builder $query): Builder => $query->where('municipalities.id', $tenant->id))
            ->exists();

        return $isPendingHere ? 'already_invited' : 'already_invited_elsewhere';
    }

    /**
     * An invite may go to an address that already has an account: accepting it
     * then adds the archive right next to that account's role. That only works
     * for a municipality account that does not hold an archive right in this
     * municipality yet. An account from another municipality is only allowed
     * when it is an archivist: accepting links the account to this
     * municipality, and any other role would then apply here as well.
     * Returns the reason to refuse, or null to allow.
     */
    private static function refusalForExistingAccount(string $email): ?string
    {
        $user = User::withTrashed()->where('email', strtolower($email))->first();

        if ($user === null) {
            return null;
        }

        if ($user->trashed()) {
            return 'deleted_account';
        }

        if (! $user instanceof MunicipalityUser) {
            return 'not_a_municipality_account';
        }

        // A koppeling beheerder manages connections and has no user policy, so
        // nobody could change or revoke an archive right granted to them.
        if ($user->role === Role::KoppelingBeheerder) {
            return 'koppeling_beheerder';
        }

        /** @var Municipality $tenant */
        $tenant = Filament::getTenant();

        if ($user->archiveRoleIn($tenant->id) !== null) {
            return 'already_archive_user';
        }

        if (! $user->canBeLinkedForArchiveRight($tenant->id)) {
            return 'other_municipality';
        }

        return null;
    }
}
