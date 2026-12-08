<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Panel;
use Illuminate\Support\Collection;

/**
 * What a customer whose service ran out can actually do next — never a button the server refuses.
 *
 * The out-of-volume notice offered «➕ افزایش حجم» and «🔄 تمدید سرویس» to everybody, whatever the
 * server sold. A shop can close both on a server (Panel::sellsExtraGb(), Panel::allowsRenew() — an
 * upstream that locks its users), and its customers then tapped two buttons that each answered «not
 * available here» and were left with nowhere to go. On one shop's server hundreds of
 * customers sat out of volume with days still on the clock and no way to continue — while on the same
 * shop's server that does sell volume, over a thousand extra-volume orders went through in a month.
 *
 * So: the ways that really exist, and when none does, the one that always does — a new service.
 */
final class ServiceWayForward
{
    /** Fewer stuck customers than this on a server is not worth a line in the owner's report. */
    public const REPORT_MIN = 5;

    /**
     * The buttons for a service that ran out of volume (or reached its fair-use cap), label → callback.
     *
     * @return array<string,string>
     */
    public static function options(Account $account, bool $fairUse = false): array
    {
        $out = [];
        if (! $fairUse && self::sellsVolume($account)) {
            $out['➕ افزایش حجم'] = "svctraffic:{$account->id}";
        }
        if (self::renews($account)) {
            $out['🔄 تمدید سرویس'] = "svcrenew:{$account->id}";
        }

        if ($out !== []) {
            return $out;
        }

        // Selling switched off shop-wide: «buy a new one» would answer «فروش موقتاً غیرفعال است» —
        // a second dead end. Support is the honest way forward then.
        return self::buyable($account)
            ? ['🛒 خرید سرویس جدید' => 'menu:buy']
            : ['🆘 پشتیبانی' => 'menu:support'];
    }

    /** Neither more volume nor a renewal: the service cannot be continued, only replaced. */
    public static function stuck(Account $account, bool $fairUse = false): bool
    {
        return ($fairUse || ! self::sellsVolume($account)) && ! self::renews($account);
    }

    /** The out-of-volume sentence, saying only what is possible. */
    public static function exhaustedText(Account $account, bool $fairUse = false): string
    {
        $svc = $account->displayName();
        $opening = $fairUse
            ? "⛔️ به سقف مصرف منصفانهٔ سرویس «{$svc}» رسیده‌اید."
            : "⛔️ حجم سرویس «{$svc}» به پایان رسید.";

        if (self::stuck($account, $fairUse)) {
            return $opening.(self::buyable($account)
                ? ' روی این سرور تمدید یا افزایش حجم ارائه نمی‌شود؛ برای ادامه، یک سرویس جدید تهیه کنید.'
                : ' فعلاً تمدید یا افزایش حجم ممکن نیست؛ برای ادامه با پشتیبانی تماس بگیرید.');
        }

        return $opening.' برای ادامه، '.match (true) {
            ! $fairUse && self::sellsVolume($account) && self::renews($account) => 'سرویس را تمدید یا حجم آن را افزایش دهید.',
            self::renews($account) => 'سرویس را تمدید کنید.',
            default => 'حجم سرویس را افزایش دهید.',
        };
    }

    /**
     * The shop's servers where out-of-volume customers are stuck, most first: [panel, count].
     *
     * @return Collection<int, array{panel: Panel, count: int}>
     */
    public static function stuckByPanel(int $tenantId): Collection
    {
        // Servers that do not renew. Where they also sell no volume, every out-of-volume service is
        // stuck; where they do sell volume, only the fair-use ones are (volume is never sold to those).
        $panels = Panel::where('tenant_id', $tenantId)->where('status', 'active')->get()
            ->reject(fn (Panel $p) => $p->renewable());
        if ($panels->isEmpty()) {
            return collect();
        }

        // The shop's OWN customers: a reseller bot's customers on this panel buy through the
        // reseller's menu, and its report counts them.
        $base = fn () => Account::acrossTenants()
            ->where('tenant_id', $tenantId)
            ->where('status', 'limited')
            ->where('expires_at', '>', now());

        $closed = $panels->reject(fn (Panel $p) => $p->sellsExtraGb() && $p->acceptsWrites());
        $counts = $closed->isEmpty() ? collect() : $base()
            ->whereIn('panel_id', $closed->modelKeys())
            ->selectRaw('panel_id, COUNT(*) as c')
            ->groupBy('panel_id')
            ->pluck('c', 'panel_id');

        foreach ($panels->diff($closed) as $panel) {
            $fairUse = 0;
            $base()->where('panel_id', $panel->id)->with('order.plan')->lazyById(500)
                ->each(function (Account $a) use (&$fairUse) {
                    $fairUse += $a->isFairUse() ? 1 : 0;
                });
            $counts[$panel->id] = $fairUse;
        }

        return $panels
            ->map(fn (Panel $p) => ['panel' => $p, 'count' => (int) ($counts[$p->id] ?? 0), 'blocked' => ! $p->acceptsWrites()])
            ->filter(fn (array $row) => $row['count'] >= self::REPORT_MIN)
            ->sortByDesc('count')
            ->take(self::REPORT_MAX_PANELS)
            ->values();
    }

    /** The report names at most this many servers — a shop with many panels must not get a wall of rows. */
    public const REPORT_MAX_PANELS = 5;

    /** Can this customer's shop sell them a new service right now? */
    public static function buyable(Account $account): bool
    {
        return (bool) $account->tenant?->switch('sales', true);
    }

    private static function sellsVolume(Account $account): bool
    {
        $panel = $account->panel;

        return $panel !== null && $panel->sellsExtraGb() && $panel->acceptsWrites()
            && (float) ($account->data_limit_gb ?? 0) > 0 && ! $account->isFairUse();
    }

    /** Would «🔄 تمدید» on this service lead to a renewal? The card asks this too. */
    public static function renews(Account $account): bool
    {
        // The shop's own «تمدید» switch first — InvoiceScreen::renewable() refuses on it before
        // anything else, so offering the button with it off was the dead end this class removes.
        if (! $account->tenant?->switch('renew', true)) {
            return false;
        }

        // A service with no panel renews only through its supplier (Tunnelino and the like); a
        // pool-sold config is refused at the invoice (PanelBacked), so it is not offered one.
        return $account->panel !== null
            ? $account->panel->renewable()
            : false;
    }
}
