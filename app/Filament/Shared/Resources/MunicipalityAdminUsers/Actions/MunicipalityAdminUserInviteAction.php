<?php

namespace App\Filament\Shared\Resources\MunicipalityAdminUsers\Actions;

use App\Enums\Role;
use App\Filament\Shared\Actions\InviteAction;
use App\Mail\MunicipalityInviteMail;
use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use App\Models\Users\AdminUser;
use App\Models\Users\MunicipalityAdminUser;
use App\Models\Users\ReviewerMunicipalityAdminUser;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class MunicipalityAdminUserInviteAction
{
    public static function make(): Action
    {
        return InviteAction::make()
            ->modelLabel(__('resources/municipality_admin_user.label'))
            ->schema([
                TextInput::make('name')
                    ->label(__('municipality/resources/municipality_admin.actions.invite.form.name.label'))
                    ->maxLength(255),
                TextInput::make('email')
                    ->label(__('municipality/resources/municipality_admin.actions.invite.form.email.label'))
                    ->email()
                    ->required()
                    ->rules([
                        fn (Get $get) => function (string $attribute, $value, Closure $fail) use ($get) {
                            if (MunicipalityInvite::whereEmail($value)->exists()) {
                                $fail(__('municipality/resources/municipality_admin.actions.invite.form.email.validation.already_invited'));

                                return;
                            }

                            $role = Role::tryFrom((string) $get('role')) ?? Role::MunicipalityAdmin;
                            $municipalityIds = array_map('intval', (array) $get('municipalities'));

                            if ($reason = MunicipalityInvite::refusalForExistingAccount($value, $role, $municipalityIds)) {
                                $fail(__("shared/municipality-invite.existing_account.$reason"));
                            }
                        },
                    ])
                    ->maxLength(255),
                Select::make('municipalities')
                    ->multiple()
                    ->options(function () {
                        /** @var AdminUser|MunicipalityAdminUser|ReviewerMunicipalityAdminUser $user */
                        $user = auth()->user();

                        if ($user instanceof AdminUser) {
                            return Municipality::pluck('name', 'id');
                        }

                        return $user->municipalities->pluck('name', 'id');
                    })
                    ->label(__('municipality/resources/municipality_admin.actions.invite.form.municipalities.label'))
                    ->preload()
                    ->required(),
                Select::make('role')
                    ->label(__('municipality/resources/municipality_admin.actions.invite.form.role.label'))
                    ->options([
                        Role::MunicipalityAdmin->value => Role::MunicipalityAdmin->getLabel(),
                        Role::ReviewerMunicipalityAdmin->value => Role::ReviewerMunicipalityAdmin->getLabel(),
                        Role::KoppelingBeheerder->value => Role::KoppelingBeheerder->getLabel(),
                    ])
                    ->default(Role::MunicipalityAdmin->value)
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function ($data) {

                $municipalityInvite = MunicipalityInvite::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'role' => Role::from($data['role']),
                    'token' => Str::uuid(),
                ]);

                if (isset($data['municipalities']) && $data['municipalities']) {
                    $municipalityInvite->municipalities()->attach($data['municipalities']);
                }

                Mail::to($municipalityInvite->email)
                    ->send(new MunicipalityInviteMail($municipalityInvite));

                Notification::make()
                    ->title(__('municipality/resources/municipality_admin.actions.invite.notification.title'))
                    ->success()
                    ->send();
            });
    }
}
