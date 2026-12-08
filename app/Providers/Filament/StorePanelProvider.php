<?php

namespace App\Providers\Filament;

use App\Filament\Store\Pages\Dashboard;
use App\Filament\Store\Pages\Login;
use App\Filament\Store\Widgets\ShopOverview;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Support\StoreAttention;
use Filament\Enums\GlobalSearchPosition;
use Filament\Facades\Filament;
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

/**
 * The shop owner's web panel (پنل وب فروشگاه) at /store — the third panel, and the missing one.
 *
 * `/admin` is the install owner's console and `/reseller` is a reseller's; the person who actually runs a
 * shop day to day (a hired admin, say) had neither. The bot has always offered them «🌐 نسخهٔ وب کامل» and sent them to `/admin`,
 * where every account is a full console admin, so the button was a dead end that could only be made
 * to work by handing a shop admin the keys to everything.
 *
 * A separate panel over the `store` guard rather than a role inside `/admin`, for the reason the two
 * existing panels are separate: the console resources are unscoped by design — the shop and its resellers' bots, all
 * payments — and retrofitting a tenant clause onto each of them makes every future query a place
 * where one shop can read another. Here the scoping is the base class's job (see
 * Store\Concerns\ScopedToShop) and a test asserts no resource can opt out of it.
 *
 * What it is FOR: the data entry that is miserable on a phone. A panel's base URL and token, a plan's
 * price list, a category — the things a seller currently types into a Telegram wizard one field at a
 * time. Customers, orders and payments are here to be read, not edited: those flows have money and
 * Telegram messages attached and their home is the bot.
 */
class StorePanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('store')
            ->path('store')
            ->authGuard('store')
            // Ours, because a shop admin logs in with a username: see Store\Pages\Login.
            ->login(Login::class)
            ->brandName('پنل وب فروشگاه')
            // The Super Admin's design system (shared/jirjirak.css) and frame, with the shop's own name
            // on the brand plate and its own waiting list in the bell.
            ->brandLogo(fn () => view('filament.jj.brand', ['name' => self::shopName(), 'sub' => 'پنل فروشگاه']))
            ->brandLogoHeight('2.75rem')
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16rem')
            ->collapsedSidebarWidth('5.25rem')
            ->topbar(false)
            ->userMenu(false)
            ->globalSearch(position: GlobalSearchPosition::Topbar)
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->maxContentWidth(Width::Full)
            ->unsavedChangesAlerts()
            ->font('Vazirmatn', url: asset('css/fonts/vazirmatn.css'), provider: LocalFontProvider::class)
            ->viteTheme('resources/css/filament/store/theme.css')
            ->colors([
                'primary' => Color::hex('#7060f7'),
                'info' => Color::hex('#38bdf8'),
                'success' => Color::hex('#22c55e'),
                'warning' => Color::hex('#f59e0b'),
                'danger' => Color::hex('#f43f5e'),
                'gray' => Color::Slate,
            ])
            // A seller's day: what sold and who paid first, then what is on sale and where it runs,
            // then the money.
            ->navigationGroups([
                NavigationGroup::make('فروش')->collapsible(false),
                NavigationGroup::make('محصولات و سرورها')->collapsible(false),
                NavigationGroup::make('مالی')->collapsible(false),
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.jj.chart-font'))
            ->renderHook(PanelsRenderHook::CONTENT_BEFORE, fn () => view('filament.jj.topbar', [
                'waiting' => StoreAttention::open(self::shop()),
                'role' => 'مدیر فروشگاه',
            ]))
            ->renderHook(PanelsRenderHook::SIDEBAR_FOOTER, fn () => view('filament.jj.sidebar-footer', self::footer()))
            ->renderHook(PanelsRenderHook::SIDEBAR_LOGO_BEFORE, fn () => view('filament.jj.sidebar-mark'))
            ->renderHook(PanelsRenderHook::SIMPLE_PAGE_START, fn () => view('filament.jj.login-art'), scopes: Login::class)
            ->discoverResources(in: app_path('Filament/Store/Resources'), for: 'App\Filament\Store\Resources')
            ->discoverPages(in: app_path('Filament/Store/Pages'), for: 'App\Filament\Store\Pages')
            ->pages([
                Dashboard::class,
            ])
            // Discovered so every statistics widget the dashboard lists is a registered component;
            // which ones show, and in what order, is Dashboard::getWidgets()'s decision.
            ->discoverWidgets(in: app_path('Filament/Store/Widgets'), for: 'App\Filament\Store\Widgets')
            ->widgets([
                ShopOverview::class,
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

    /** The signed-in shop, or null on the sign-in page. */
    private static function shop(): ?Tenant
    {
        $user = Filament::auth()->user();

        return $user instanceof TenantAdmin ? $user->tenant : null;
    }

    private static function shopName(): string
    {
        $name = trim((string) (self::shop()?->brandName() ?? ''));

        return $name !== '' ? $name : 'جیرجیرک';
    }

    /** The sidebar's foot: the shop's own bot, one tap away (when it has a username). */
    private static function footer(): array
    {
        $bot = self::shop()?->bot_username;

        return [
            'title' => 'ربات شما',
            'lead' => $bot ? '@'.$bot.' — شبانه‌روز در حال فروش' : 'شبانه‌روز در حال فروش',
            'ctaLabel' => 'باز کردن ربات',
            'ctaUrl' => $bot ? 'https://t.me/'.$bot : null,
            'ctaIcon' => 'heroicon-m-paper-airplane',
            'external' => true,
        ];
    }
}
