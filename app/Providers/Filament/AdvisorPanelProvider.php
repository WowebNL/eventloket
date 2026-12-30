<?php

namespace App\Providers\Filament;

use App\AvatarProviders\LocalSvgAvatarProvider;
use App\Filament\Advisor\Pages\Dashboard;
use App\Filament\Advisor\Resources\Zaken\ZaakResource\Pages\ListAllZaken;
use App\Filament\Shared\Pages\EditProfile;
use App\Filament\Shared\Pages\Login;
use App\Filament\Shared\Pages\PasswordReset\RequestPasswordReset;
use App\Filament\Shared\Pages\PasswordReset\ResetPassword;
use App\Filament\Shared\Resources\Zaken\Pages\ListZaken;
use App\Http\Middleware\KeepIntendedUrlWithinPanel;
use App\Models\Advisory;
use App\Models\Zaak;
use App\Services\Zgw\StatusPhase;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

use function Filament\Support\original_request;

class AdvisorPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('advisor')
            ->path('advisor')
            ->colors([
                'primary' => Color::Blue,
            ])
            ->font('Satoshi', url: asset('css/fonts/satoshi.css'), provider: LocalFontProvider::class)
            ->favicon(asset('images/logos/favicon-v2.svg'))
            ->brandLogo(asset('images/logos/logo-dark-v2.svg'))
            ->darkModeBrandLogo(asset('images/logos/logo-light-v2.svg'))
            ->brandLogoHeight('2.5rem')
            ->viteTheme('resources/css/filament/advisor/theme.css')
            ->tenant(Advisory::class)
            ->discoverResources(in: app_path('Filament/Advisor/Resources'), for: 'App\\Filament\\Advisor\\Resources')
            ->discoverResources(in: app_path('Filament/Shared/Resources'), for: 'App\\Filament\\Shared\\Resources')
            ->discoverPages(in: app_path('Filament/Advisor/Pages'), for: 'App\\Filament\\Advisor\\Pages')
            ->discoverClusters(in: app_path('Filament/Advisor/Clusters'), for: 'App\\Filament\\Advisor\\Clusters')
            ->pages([
                Dashboard::class,
            ])
            ->globalSearch(false)
            ->defaultAvatarProvider(LocalSvgAvatarProvider::class)
            ->databaseNotifications()
            ->login(Login::class)
            ->passwordReset(requestAction: RequestPasswordReset::class, resetAction: ResetPassword::class)
            ->profile(EditProfile::class)
            ->multiFactorAuthentication([
                AppAuthentication::make()
                    ->recoverable(),
            ], isRequired: config('app.require_2fa'))
            ->discoverWidgets(in: app_path('Filament/Advisor/Widgets'), for: 'App\\Filament\\Advisor\\Widgets')
            ->discoverWidgets(in: app_path('Filament/Shared'), for: 'App\Filament\Shared')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->middleware([
                KeepIntendedUrlWithinPanel::class,
            ], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
            ])
            ->navigationItems([
                NavigationItem::make('newzaken')
                    ->label(__('resources/zaak.filters.workingstock.options.new'))
                    ->group(__('resources/zaak.navigation_groups.with_advice_thread'))
                    ->badge(function () {
                        /** @var Advisory $tenant */
                        $tenant = Filament::getTenant();

                        return Zaak::whereHas(
                            'adviceThreads',
                            fn (Builder $query) => $query->where('advisory_id', $tenant->id)
                                ->whereDoesntHave('assignedUsers')
                                ->active() // @phpstan-ignore-line
                        )->count();
                    })
                    ->icon(Heroicon::InboxArrowDown)
                    ->url(fn (): string => ListZaken::getUrl(['filters' => ['workingstock-advisor' => ['workingstock-adv' => 'new']]]))
                    ->isActiveWhen(fn (NavigationBuilder $builder): bool => original_request()->routeIs(ListZaken::getRouteName()) && original_request()->input('filters.workingstock-advisor.workingstock-adv') == 'new'),
                NavigationItem::make('workingstock')
                    ->label(__('resources/zaak.filters.workingstock.options.me'))
                    ->group(__('resources/zaak.plural_label'))
                    ->badge(function () {
                        $zakenAssignedToUser = Zaak::whereHas(
                            'adviceThreads',
                            fn (Builder $query) => $query->whereHas('assignedUsers', fn (Builder $query) => $query->where('user_id', auth()->id()))->active() // @phpstan-ignore-line
                        )->get();

                        return $zakenAssignedToUser->filter(fn ($zaak) => StatusPhase::isReceived($zaak->statustype) || StatusPhase::isInProgress($zaak->statustype))->count();
                    })
                    ->icon(Heroicon::Inbox)
                    ->url(fn (): string => ListZaken::getUrl(['filters' => ['workingstock-advisor' => ['workingstock-adv' => 'me']]]))
                    ->isActiveWhen(fn (NavigationBuilder $builder): bool => original_request()->routeIs(ListZaken::getRouteName()) && original_request()->input('filters.workingstock-advisor.workingstock-adv') == 'me'),
                NavigationItem::make('allzaken')
                    ->label(__('resources/zaak.filters.workingstock.options.all'))
                    ->group(__('resources/zaak.navigation_groups.with_advice_thread'))
                    ->icon(Heroicon::InboxStack)
                    ->url(fn (): string => ListZaken::getUrl(['filters' => ['workingstock-advisor' => ['workingstock-adv' => 'all']]]))
                    ->isActiveWhen(fn (NavigationBuilder $builder): bool => original_request()->routeIs(ListZaken::getRouteName()) && original_request()->input('filters.workingstock-advisor.workingstock-adv') == 'all'),
                NavigationItem::make('all')
                    ->visible(function (): bool {
                        /** @var Advisory $tenant */
                        $tenant = Filament::getTenant();

                        return $tenant->can_view_any_zaak;
                    })
                    ->label(__('resources/zaak.filters.workingstock.options.all_eventloket'))
                    ->group(__('resources/zaak.navigation_groups.all'))
                    ->icon(Heroicon::InboxStack)
                    ->url(fn (): string => ListAllZaken::getUrl())
                    ->isActiveWhen(fn (NavigationBuilder $builder): bool => original_request()->routeIs(ListAllZaken::getRouteName())),
            ]);
    }
}
