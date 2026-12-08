<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\ShopSettings;
use App\Support\AdminAttention;
use Filament\Auth\Pages\Login;
use Filament\Enums\GlobalSearchPosition;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->brandName('جیرجیرک')
            ->brandLogo(fn () => view('filament.jj.brand', ['name' => 'جیرجیرک', 'sub' => 'پنل مدیریت']))
            ->brandLogoHeight('2.75rem')
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16rem')
            ->collapsedSidebarWidth('5.25rem')
            // The design's skeleton: the sidebar is a full-height card with the brand at its head, and
            // the header (search, bell, theme, profile) sits over the content column only — so
            // Filament's full-width topbar and its user menu give way to `filament.jj.topbar`.
            ->topbar(false)
            ->userMenu(false)
            ->globalSearch(position: GlobalSearchPosition::Topbar)
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->maxContentWidth(Width::Full)
            ->unsavedChangesAlerts()
            ->font('Vazirmatn', url: asset('css/fonts/vazirmatn.css'), provider: LocalFontProvider::class)
            ->viteTheme('resources/css/filament/admin/theme.css')
            // Jirjirak Fantasy Premium.
            ->colors([
                'primary' => Color::hex('#7060f7'),
                'info' => Color::hex('#38bdf8'),
                'success' => Color::hex('#22c55e'),
                'warning' => Color::hex('#f59e0b'),
                'danger' => Color::hex('#f43f5e'),
                'gray' => Color::Slate,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            // Ordered by how often an admin opens them: today's orders and payments first, then
            // who sells, what is sold, the money, and the system underneath. Short captions that
            // name a kind, not repeat their items; no section of one.
            ->navigationGroups([
                NavigationGroup::make('عملیات روزانه')->collapsible(false),
                NavigationGroup::make('شبکهٔ فروش')->collapsible(false),
                NavigationGroup::make('محصولات')->collapsible(false),
                NavigationGroup::make('مالی')->collapsible(false),
                NavigationGroup::make('زیرساخت و سامانه')->collapsible(false),
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.jj.chart-font'))
            ->renderHook(PanelsRenderHook::CONTENT_BEFORE, fn () => view('filament.jj.topbar', ['waiting' => AdminAttention::open(), 'role' => 'مدیر']))
            ->renderHook(PanelsRenderHook::SIDEBAR_FOOTER, fn () => view('filament.jj.sidebar-footer', [
                'title' => 'جیرجیرک',
                'lead' => 'سریع‌تر، هوشمندتر، حرفه‌ای‌تر',
                'ctaLabel' => 'تنظیمات فروشگاه',
                'ctaUrl' => ShopSettings::getUrl(),
                'ctaIcon' => 'heroicon-m-cog-6-tooth',
            ]))
            ->renderHook(PanelsRenderHook::SIDEBAR_LOGO_BEFORE, fn () => view('filament.jj.sidebar-mark'))
            // The picture crowns the sign-in card, above its brand and title — the login page only.
            ->renderHook(PanelsRenderHook::SIMPLE_PAGE_START, fn () => view('filament.jj.login-art'), scopes: Login::class)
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
