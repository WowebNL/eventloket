<div>
    <x-filament-panels::page.simple>
        @if($this->isLoggedInAsSomeoneElse())
            <p class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('shared/pages/accept-invite.other_account', ['email' => auth()->user()->email]) }}
            </p>

            <x-filament::button wire:click="logout" color="gray" style="width: 100%;">
                {{ __('shared/pages/accept-invite.logout') }}
            </x-filament::button>
        @elseif(auth()->check())
            <x-filament::button wire:click="acceptInvite">
                {{ __('advisor/pages/auth/accept-advisory-invite.button') }}
            </x-filament::button>
        @elseif($this->inviteeHasAccount())
            <p class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('shared/pages/accept-invite.existing_account') }}
            </p>

            <x-filament::button tag="a" :href="$this->getLoginUrl()" style="width: 100%;">
                {{ __('shared/pages/accept-invite.login') }}
            </x-filament::button>
        @else
            <form wire:submit="create">
                {{ $this->form }}

            <div class="mt-6">
                <x-filament::button type="submit" style="width: 100%;">
                    {{ __('advisor/pages/auth/accept-advisory-invite.button') }}
                </x-filament::button>
            </div>
            </form>
        @endif
    </x-filament-panels::page.simple>
</div>
