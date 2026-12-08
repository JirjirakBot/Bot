<?php

namespace App\Providers\Filament;

use App\Filament\Reseller\Pages\Dashboard;
use App\Filament\Reseller\Widgets\ResellerOverview;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The reseller web panel (پنل نمایندگی) at /reseller. A separate Filament panel over the
 * `reseller` auth guard; each reseller sees only their own credit ledger, customers and token.
 */
class ResellerPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('reseller')
            ->path('reseller')
            ->authGuard('reseller')
            ->login()
            ->brandName('مرکز فروش نمایندگان')
            ->brandLogo(fn () => view('filament.components.brand-logo', ['panel' => 'reseller']))
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('17.5rem')
            ->maxContentWidth(Width::Full)
            ->unsavedChangesAlerts()
            ->font('Vazirmatn', url: asset('css/fonts/vazirmatn.css'), provider: LocalFontProvider::class)
            ->viteTheme('resources/css/filament/reseller/theme.css')
            ->colors([
                'primary' => Color::hex('#0ea5e9'),
                'gray' => Color::Slate,
            ])
            ->discoverResources(in: app_path('Filament/Reseller/Resources'), for: 'App\Filament\Reseller\Resources')
            ->discoverPages(in: app_path('Filament/Reseller/Pages'), for: 'App\Filament\Reseller\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                ResellerOverview::class,
            ])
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
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
