<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Tenant;
use Illuminate\Support\Str;

/**
 * Issues single-customer discount codes for the bot's own offers (wheel and raffle prizes, referral gifts).
 *
 * "One code for one person" is a unique random code string + max_uses=1 + per_user_limit=1,
 * DM'd only to that customer. That caps how often a code is used, not who uses it: pass `$for`
 * and the code also names its customer (`owner_telegram_id`), so nobody else can spend it. Every
 * code the bot mints for one person passes it — prizes (wheel, raffle), since a
 * prize typed into another account's invoice is a prize farmed, and so are the DM'd offers (invitee
 * welcome, channel return, the owner's quick code): a forwarded «مخصوص شما» code no longer works for
 * the friend it was forwarded to. Codes are
 * created on the SOURCE tenant (the parent seller for a reseller sub-bot) because
 * BotHandlers::applyDiscount() resolves codes against source($tenant).
 */
final class OfferCode
{
    /**
     * The `auto_source` each prefix stamps on its code, so the seller's own list leaves them out and the
     * bot's section groups them (DiscountCode::AUTO_SOURCES). A prefix not here still marks the code as
     * the bot's: «auto».
     */
    public const SOURCES = [
        'WIN' => 'lottery', 'RAF' => 'raffle', 'REF' => 'referral', 'VIP' => 'quick', 'BACK' => 'channel',
    ];

    public static function sourceOf(string $prefix): string
    {
        return self::SOURCES[strtoupper($prefix)] ?? 'auto';
    }

    /** The tenant whose catalog/discounts apply — the parent seller for a reseller sub-bot. */
    public static function source(Tenant $tenant): Tenant
    {
        return ($tenant->type === 'reseller' && $tenant->parent) ? $tenant->parent : $tenant;
    }

    /** A per-tenant-unique upper-case code, e.g. WINBACK-7Q2K9F. */
    public static function unique(int $tenantId, string $prefix): string
    {
        do {
            $code = strtoupper($prefix.'-'.Str::random(6));
        } while (DiscountCode::where('tenant_id', $tenantId)->where('code', $code)->exists());

        return $code;
    }

    /**
     * Create a single-use, single-customer percentage code on the source tenant.
     *
     * `first_purchase_only` used to carry a warning here — that a free trial, being a type=new
     * status=paid order, would itself disqualify the customer. That stopped being true when the
     * check moved to `sales()`, which requires `amount > 0` and so counts a trial as no purchase. The invited-customer welcome code
     * (Support\ReferralGift) relies on the flag meaning what it says.
     *
     * @param  BotUser|null  $for  the only customer who may spend it; null leaves it to whoever holds it
     * @param  int|null  $minAmount  the smallest order (before the discount) it may go on
     */
    public static function issuePercent(Tenant $tenant, string $prefix, int $percent, int $ttlDays, bool $firstPurchaseOnly = false, ?BotUser $for = null, ?int $minAmount = null): DiscountCode
    {
        $source = self::source($tenant);
        $percent = max(1, min(100, $percent));
        $ttlDays = max(1, $ttlDays);

        return DiscountCode::create([
            'tenant_id' => $source->id,
            'code' => self::unique($source->id, $prefix),
            'type' => 'percent',
            'value' => $percent,
            'max_uses' => 1,
            'per_user_limit' => 1,
            'first_purchase_only' => $firstPurchaseOnly,
            'min_amount' => $minAmount !== null && $minAmount > 0 ? $minAmount : null,
            'owner_telegram_id' => $for?->telegram_id,
            'expires_at' => now()->addDays($ttlDays),
            'is_active' => true,
            'auto_source' => self::sourceOf($prefix),
        ]);
    }

    /**
     * The same, for a flat toman discount rather than a percentage.
     *
     * Two shapes rather than one because they answer different questions: a percentage is «10% off
     * whatever you buy», a fixed amount is «۲۰٬۰۰۰ تومان off», and a shop running a prize wheel wants
     * to be able to offer either. The guarantees are identical — one use, one customer, an expiry —
     * because a code that can be shared or that never expires is not a prize, it is a price cut.
     *
     * @param  BotUser|null  $for  the only customer who may spend it; null leaves it to whoever holds it
     * @param  int|null  $minAmount  the smallest order (before the discount) it may go on
     */
    public static function issueFixed(Tenant $tenant, string $prefix, int $amount, int $ttlDays, bool $firstPurchaseOnly = false, ?BotUser $for = null, ?int $minAmount = null): DiscountCode
    {
        $source = self::source($tenant);

        return DiscountCode::create([
            'tenant_id' => $source->id,
            'code' => self::unique($source->id, $prefix),
            'type' => 'fixed',
            'value' => max(1, $amount),
            'max_uses' => 1,
            'per_user_limit' => 1,
            'first_purchase_only' => $firstPurchaseOnly,
            'min_amount' => $minAmount !== null && $minAmount > 0 ? $minAmount : null,
            'owner_telegram_id' => $for?->telegram_id,
            'expires_at' => now()->addDays(max(1, $ttlDays)),
            'is_active' => true,
            'auto_source' => self::sourceOf($prefix),
        ]);
    }
}
