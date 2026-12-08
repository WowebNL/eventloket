<?php

namespace App\Livewire\AcceptInvites;

use App\Enums\Role;
use App\Exceptions\InviteNotFoundException;
use App\Models\AdminInvite;
use App\Models\AdvisoryInvite;
use App\Models\MunicipalityInvite;
use App\Models\OrganisationInvite;
use App\Models\User;
use App\Rules\UniqueUserEmail;
use Filament\Auth\Events\Registered;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;

abstract class AbstractAcceptInvite extends SimplePage implements HasSchemas
{
    use InteractsWithSchemas;

    public array $data = [];

    #[Locked]
    public AdminInvite|AdvisoryInvite|MunicipalityInvite|OrganisationInvite $invite;

    /**
     * The signed url this invite was opened on, to come back to after logging
     * out of another account.
     */
    #[Locked]
    public string $inviteUrl = '';

    abstract protected function getInviteModel(): AdminInvite|AdvisoryInvite|MunicipalityInvite|OrganisationInvite;

    abstract protected function getRole(): Role;

    abstract protected function getPanelName(): string;

    abstract protected function getTenantId(): mixed;

    abstract protected function attachTenantRelation(User $user): void;

    public function mount(string $token)
    {
        Filament::getPanel($this->getPanelName())->boot();

        if (! $invite = $this->getInviteModel()::where('token', $token)->first()) {
            throw new InviteNotFoundException;
        }

        if ($invite->created_at->addDays(config('invites.expiration_days'))->isPast()) {
            throw new InviteNotFoundException;
        }

        $this->invite = $invite;

        $this->inviteUrl = request()->fullUrl();

        // An invitee who already has an account logs in first and accepts
        // afterwards; the login page sends them back here.
        if (! auth()->check() && $this->inviteeHasAccount()) {
            session()->put('url.intended', $this->inviteUrl);
        }

        /** @phpstan-ignore-next-line */
        $this->form->fill([
            'name' => $this->invite->name,
            'email' => $this->invite->email,
        ]);

    }

    public function create(): void
    {
        /** @phpstan-ignore-next-line */
        $data = $this->form->getState();

        $nameParts = explode(' ', $data['name'], 2);

        $user = new User([
            'first_name' => $nameParts[0],
            'last_name' => $nameParts[1] ?? null,
            'name' => $data['name'],
            'email' => $this->invite->email,
            'email_verified_at' => now(),
            'phone' => $data['phone'],
            'password' => $data['password'],
        ]);

        $user->role = $this->getRole();

        $user->save();

        $this->attachTenantRelation($user);

        $this->invite->delete();

        event(new Registered($user));

        Filament::auth()->login($user);

        session()->regenerate();

        $routeParams = $this->getTenantId() ? ['tenant' => $this->getTenantId()] : [];
        $this->redirect(route('filament.'.$this->getPanelName().'.pages.dashboard', $routeParams));
    }

    public function acceptInvite(): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            abort(403);
        }

        if ($user->email != $this->invite->email) {
            abort(403);
        }

        if (! $this->canBeAcceptedBy($user)) {
            Notification::make()
                ->title(__('shared/pages/accept-invite.not_acceptable'))
                ->danger()
                ->send();

            return;
        }

        $this->attachTenantRelation($user);

        if ($this->getPanelName() == 'admin') {
            $user->role = $this->getRole();
            $user->save();
        }

        $this->invite->delete();

        $routeParams = $this->getTenantId() ? ['tenant' => $this->getTenantId()] : [];
        $this->redirect(route('filament.'.$this->getPanelName().'.pages.dashboard', $routeParams));
    }

    /**
     * Log out of an account that is not the invitee's, and come back to the
     * invite to accept it with the right account.
     */
    public function logout(): void
    {
        auth()->logout();

        session()->invalidate();
        session()->regenerateToken();

        $this->redirect($this->inviteUrl);
    }

    /**
     * Whether an account (also a deactivated one) already uses the invited
     * address. Such an invitee cannot register again and has to log in.
     */
    public function inviteeHasAccount(): bool
    {
        return User::withTrashed()->where('email', strtolower($this->invite->email))->exists();
    }

    /**
     * Whether someone is logged in with an account other than the invitee's.
     */
    public function isLoggedInAsSomeoneElse(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->email !== strtolower($this->invite->email);
    }

    /**
     * The subheading for the situation the invitee is in. The given text is
     * the one for a new account, which registers on this page.
     */
    protected function subheadingForSituation(string $newAccountSubheading): string
    {
        if ($this->isLoggedInAsSomeoneElse()) {
            return __('shared/pages/accept-invite.subheading_other_account');
        }

        if (! auth()->check() && $this->inviteeHasAccount()) {
            return __('shared/pages/accept-invite.subheading_existing_account');
        }

        return $newAccountSubheading;
    }

    public function getLoginUrl(): string
    {
        return Filament::getPanel($this->getPanelName())->getLoginUrl() ?? url('/');
    }

    /**
     * Whether this existing account can take on the invite. By default every
     * account can; a panel may limit it to the kind of user it serves.
     */
    protected function canBeAcceptedBy(User $user): bool
    {
        return true;
    }

    #[Layout('filament-panels::components.layout.simple')]
    public function render(): View
    {
        return view('livewire.accept-invite');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                TextInput::make('name')
                    ->label(__('filament-panels::auth/pages/register.form.name.label'))
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                TextInput::make('email')
                    ->label(__('filament-panels::auth/pages/register.form.email.label'))
                    ->disabled()
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->rule(UniqueUserEmail::forField()),
                TextInput::make('phone')
                    ->label(__('organiser/pages/auth/register.form.phone.label'))
                    ->required()
                    ->maxLength(20),
                TextInput::make('password')
                    ->label(__('filament-panels::auth/pages/register.form.password.label'))
                    ->password()
                    ->revealable(filament()->arePasswordsRevealable())
                    ->required()
                    ->rule(Password::default())
                    ->dehydrateStateUsing(fn ($state) => Hash::make($state))
                    ->same('passwordConfirmation')
                    ->validationAttribute(__('filament-panels::auth/pages/register.form.password.validation_attribute'))
                    ->helperText(app()->isProduction() ? __('organiser/pages/auth/register.form.password.helper_text') : null),
                TextInput::make('passwordConfirmation')
                    ->label(__('filament-panels::auth/pages/register.form.password_confirmation.label'))
                    ->password()
                    ->revealable(filament()->arePasswordsRevealable())
                    ->required()
                    ->dehydrated(false),
            ]);
    }
}
