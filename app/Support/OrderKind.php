<?php

namespace App\Support;

use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Plan;

/**
 * Which side of the shop an order sells from — «🏪 بخش»: the VPN services or the digital store.
 *
 * One answer for every fence that asks it, such as a discount code (`discount_codes.product_kind`).
 * Two copies of «is this a VPN sale» would drift
 * the first time a new kind of order appeared.
 */
final class OrderKind
{
    /** The fences a seller can pick. Null — absent from this map — is «همه بخش‌ها». */
    public const LABELS = [
        'vpn' => 'فقط سرویس‌های VPN',
        'product' => 'فقط سرویس‌های آماده',
    ];

    /** The cycle a «🏪» button walks: همه → VPN → سرویس‌های آماده → همه. */
    public static function next(?string $kind): ?string
    {
        return ['' => 'vpn', 'vpn' => 'product', 'product' => null][(string) $kind] ?? null;
    }

    public static function label(?string $kind): string
    {
        return self::LABELS[(string) $kind] ?? 'همه بخش‌ها';
    }

    /**
     * `vpn`, `product` (the digital store), or null when the order is neither or cannot be told (a
     * panel login, a wallet charge, a service with no known plan).
     *
     * The plan decides when there is one — the order's own, or for a service add-on the plan the
     * service was sold on (DiscountCode::planIdOf). A custom-built service and an add-on or renewal of
     * a service with no traceable plan are still VPN: only a VPN service has an account to renew or
     * top up.
     */
    public static function of(Order $order): ?string
    {
        if (is_array($order->meta['panel_seat'] ?? null) || ($order->meta['wallet_topup'] ?? false)) {
            return null;
        }
        if ($order->meta['manual'] ?? false) {
            return 'product';
        }
        $planId = DiscountCode::planIdOf($order);
        $plan = $planId === null ? null
            : ((int) $order->plan_id === $planId ? $order->plan : Plan::find($planId));
        if ($plan) {
            return $plan->is_manual ? 'product' : 'vpn';
        }
        if (($order->meta['custom'] ?? false) || (int) ($order->meta['account_id'] ?? 0) > 0) {
            return 'vpn';
        }

        return null;
    }
}
