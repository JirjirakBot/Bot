<?php

namespace App\Support;

use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Tenant;

/**
 * Where a sale came from — one label per paid order, stamped when the money is taken.
 *
 * ── Why the shop needed this ────────────────────────────────────────────────────────────────
 *
 * The broadcast — the thing sellers actually use, several times a week — reported a recipient count
 * and then nothing at all, so the one question worth asking («کدام کارم فروش آورد؟») could not be
 * answered for the busiest channel.
 *
 * ── The precedence, and that it is a judgement ──────────────────────────────────────────────
 *
 * An order can honestly belong to several channels at once: a customer who was invited by a friend
 * in March, was broadcast to on Tuesday, and typed a code on Wednesday belongs to all three. Splitting the revenue between them is a modelling exercise no shop of this
 * size will read; picking one and saying which rule picked it is useful. The rule, strongest first:
 *
 *  1. The code ON THE ORDER. The customer typed something the shop minted, which is the least
 *     ambiguous signal there is.
 *  2. A broadcast inside BROADCAST_WINDOW_HOURS. Last touch: a message went out, and this person
 *     bought within three days of reading it.
 *  3. The referrer — acquisition.
 *  4. Otherwise the customer found the shop and came back by themselves.
 *
 * Rule 2 is the one that over-credits: somebody who was going to renew anyway gets counted to
 * whatever message happened to arrive first. That is inherent to last-touch attribution, the window
 * is deliberately short, and the report screen states the rule rather than presenting the number as
 * a measurement.
 */
final class SaleSource
{
    /** How long after a broadcast an order is still credited to it. */
    public const BROADCAST_WINDOW_HOURS = 72;

    /**
     * Stored in `orders.source`, so these keys are data — renaming one orphans its history.
     *
     * @var array<string,string>
     */
    public const LABELS = [
        'lottery' => '🎰 گردونه شانس',
        'code' => '🎟 کد تخفیف دستی',
        'broadcast' => '📢 پیام همگانی',
        'referral' => '🫂 دعوت دوستان',
        'organic' => '🚶 مستقیم',
    ];

    /**
     * Which code prefix belongs to which automated source — the wheel's prize codes.
     */
    private const CODE_PREFIXES = [
        'WIN-' => 'lottery',
    ];

    /** The label for a stored source, including the orders that predate the column. */
    public static function label(?string $source): string
    {
        return $source === null
            ? '❔ نامشخص (پیش از این نسخه)'
            : (self::LABELS[$source] ?? $source);
    }

    /**
     * Resolve the one channel this order belongs to.
     *
     * Reads the customer row, which is mutable — which is exactly why the answer is stamped on the
     * order at payment time and never recomputed afterwards.
     */
    public static function of(Order $order): string
    {
        if (($code = self::codeSource($order)) !== null) {
            return $code;
        }

        $user = $order->botUser;
        if (! $user) {
            return 'organic';
        }

        $placed = $order->created_at ?? now();
        if ($user->last_broadcast_at !== null
            && $user->last_broadcast_at->lte($placed)
            && $user->last_broadcast_at->gt($placed->copy()->subHours(self::BROADCAST_WINDOW_HOURS))) {
            return 'broadcast';
        }

        if ($user->referrer_id !== null) {
            return 'referral';
        }

        return 'organic';
    }

    /** The channel the order's own code names, or null when it carries none. */
    private static function codeSource(Order $order): ?string
    {
        $code = trim((string) $order->discount_code);
        if ($code === '') {
            return null;
        }

        // The code may belong to the parent seller: OfferCode mints on the source tenant, so a
        // reseller sub-tenant's order carries a code row that is not its own. Looking both up is
        // what keeps a reseller's report from reading every automated code as a manual one.
        $tenantIds = array_values(array_unique(array_filter([
            $order->tenant_id,
            $order->tenant?->parent_tenant_id,
        ])));

        // The row the order actually reserved, when it says which: an archived code's name can be taken
        // by a new code, and the name alone would then read the old sale as the new code's.
        $reservedId = (int) (($order->meta ?? [])['discount_id'] ?? 0);
        $row = $reservedId > 0 ? DiscountCode::whereIn('tenant_id', $tenantIds)->whereKey($reservedId)->first() : null;
        $row ??= DiscountCode::whereIn('tenant_id', $tenantIds)->where('code', $code)->liveFirst()->first();
        if (! $row) {
            return 'code';   // the seller deleted it since; it was still a code the customer typed
        }

        foreach (self::CODE_PREFIXES as $prefix => $source) {
            if (str_starts_with(strtoupper($code), $prefix)) {
                return $source;
            }
        }

        return 'code';
    }

    /**
     * Orders, revenue and average order value per channel over the window.
     *
     * One grouped aggregate, whatever the shop's volume — which is the whole reason the source is a
     * column rather than something reconstructed from four joined tables at read time.
     *
     * Deliberately does NOT report the margin given away. That needs `meta.base_amount`, which is
     * JSON and so cannot be summed in a portable aggregate.
     *
     * @return list<array{source:?string, label:string, orders:int, revenue:int, aov:int}>
     *                                                                                     strongest channel first by revenue
     */
    public static function report(Tenant $tenant, int $days = 30): array
    {
        // The query itself lives in ShopAnalytics, which the web dashboard's channel table reads
        // too — one definition of «revenue by channel» for both surfaces.
        return array_map(
            fn (array $row): array => array_diff_key($row, ['key' => true]),
            ShopAnalytics::forTenant($tenant)->salesBySource(now()->subDays(max(1, $days))),
        );
    }
}
