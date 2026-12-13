<?php

namespace App\Filament\Store\Concerns;

use App\Accounting\Period;
use App\Bot\Kernel\Guards;
use App\Filament\Store\Support\AnalyticsRange;
use App\Models\TenantAdmin;
use App\Support\AdminPanelScope;
use App\Support\Jalali;
use App\Support\ShopAnalytics;
use Closure;
use Filament\Facades\Filament;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/**
 * What every statistics widget on the store dashboard shares: whose numbers, which window, who may
 * look, and how a number is written.
 *
 * ── Whose numbers ───────────────────────────────────────────────────────────────────────────
 *
 * The shop is the signed-in admin's, read from the session on every render — never from the
 * request — and no admin means tenant 0, which matches nothing. The same rule ScopedToShop applies
 * to the resources, for the same reason: the failure mode of a mistake must be an empty widget,
 * not the install's totals.
 *
 * ── Who may look ────────────────────────────────────────────────────────────────────────────
 *
 * The `stats` scope, the one the bot's «📊 آمار و گزارش» asks for. A ticket-only admin who was given
 * web credentials sees the dashboard's ordinary summary and none of the shop's revenue. An admin the
 * owner limited to some panels (AdminPanelScope) sees none of it either: these figures are the
 * whole shop's, and the limit is there so they do not see them.
 */
trait ReadsShopAnalytics
{
    use InteractsWithPageFilters;

    public static function canView(): bool
    {
        $admin = self::analyticsAdmin();

        return $admin !== null
            && $admin->tenant !== null
            && app(Guards::class)->hasAnyScope($admin->tenant, (int) $admin->telegram_id, ['stats'])
            && ! AdminPanelScope::restricted($admin->tenant, (int) $admin->telegram_id);
    }

    /**
     * No polling. Filament's stats and chart widgets re-render every five seconds by default, which
     * on this dashboard is a dozen requests per open tab every five seconds for figures that are
     * cached for minutes anyway. Changing the filter re-renders them; that is the refresh.
     */
    protected function getPollingInterval(): ?string
    {
        return null;
    }

    /**
     * Drawn with the page, not one by one as each scrolls into view. Lazy loading made a dozen
     * empty cards that filled in a request at a time — on a single-worker server, the whole
     * dashboard stayed grey for seconds. The figures are cached (figure()), so drawing them up
     * front costs little and the seller sees their shop at once.
     */
    public static function isLazy(): bool
    {
        return false;
    }

    protected static function analyticsAdmin(): ?TenantAdmin
    {
        $user = Filament::auth()->user();

        return $user instanceof TenantAdmin ? $user : null;
    }

    protected function analytics(): ShopAnalytics
    {
        return ShopAnalytics::forTenant((int) (self::analyticsAdmin()?->tenant_id ?? 0));
    }

    protected function period(): Period
    {
        return AnalyticsRange::fromFilters($this->pageFilters);
    }

    /** One figure through the per-shop, per-window cache. */
    protected function figure(string $metric, ?Period $period, Closure $compute): mixed
    {
        return $this->analytics()->remember($metric, $period, $compute);
    }

    /** «۱۲٬۳۴۵» — Persian digits with thousands separators. */
    protected static function fa(int|float $value, int $decimals = 0): string
    {
        return Jalali::digits(number_format($value, $decimals));
    }

    protected static function toman(int $value): string
    {
        return self::fa($value).' تومان';
    }

    /** A share of a whole as «۴۲٫۵٪», or «—» when there is no whole to be a share of. */
    protected static function share(int|float $part, int|float $whole): string
    {
        return $whole > 0 ? Jalali::digits(number_format($part / $whole * 100, 1)).'٪' : '—';
    }
}
