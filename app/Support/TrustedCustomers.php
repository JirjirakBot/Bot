<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Payment;
use App\Models\Tenant;

/**
 * «⭐ کاربر قابل اعتماد» — which customers a shop has vouched for, and which rails it keeps for them.
 *
 * Two rails can be kept for trusted customers only, each on its own switch, because they carry two
 * different risks: card-to-card puts the seller's personal card number in front of whoever opens the
 * invoice, and a personal («سفارشی») gateway is usually the seller's own merchant account, which a
 * chargeback or a fraud report can get frozen. A shop may well want the card shown to everybody and
 * its personal gateway to a few, or the other way round — so they are asked separately.
 *
 * A customer is trusted when an admin marked them (`bot_users.is_trusted`), or — if the shop set a
 * threshold — once they have that many confirmed payments, counted the same way `gateway_after_n`
 * counts them. The automatic half is never written to the row: lowering the threshold later must
 * take it back, and a flag nobody set is a flag nobody can explain.
 *
 * This is ADDED to the gates that already exist (the per-customer hide list, `gateway_after_n` /
 * `gateway_after_days` on the online rails), never a replacement for them — PaymentKeyboard asks all
 * of them, on the keyboard and again on the tap.
 */
final class TrustedCustomers
{
    /** The rails a shop can keep for trusted customers, with what the settings screen calls them. */
    public const RAILS = [
        'card' => '💳 کارت‌به‌کارت',
        'customgw' => '🏧 درگاه‌های سفارشی (شخصی)',
    ];

    /** Is this rail restricted to trusted customers in this shop? */
    public static function restricts(Tenant $tenant, string $rail): bool
    {
        if (! isset(self::RAILS[$rail])) {
            return false;
        }
        $only = $tenant->branding['trusted_only_rails'] ?? [];

        return is_array($only) && in_array($rail, $only, true);
    }

    /** Flip one rail between «همه» and «فقط کاربران قابل اعتماد». Returns the new state. */
    public static function toggle(Tenant $tenant, string $rail): bool
    {
        if (! isset(self::RAILS[$rail])) {
            return false;
        }
        $branding = $tenant->branding ?? [];
        $only = is_array($branding['trusted_only_rails'] ?? null) ? $branding['trusted_only_rails'] : [];
        $on = ! in_array($rail, $only, true);
        $only = $on
            ? array_values(array_unique([...$only, $rail]))
            : array_values(array_diff($only, [$rail]));
        $branding['trusted_only_rails'] = array_values(array_intersect($only, array_keys(self::RAILS)));
        $tenant->update(['branding' => $branding]);

        return $on;
    }

    /** Confirmed payments after which a customer counts as trusted without an admin (0 = never). */
    public static function autoAfter(Tenant $tenant): int
    {
        return max(0, (int) ($tenant->branding['trust_after_n'] ?? 0));
    }

    /** Did an admin mark this customer by hand? */
    public static function marked(?BotUser $user): bool
    {
        return (bool) ($user?->is_trusted ?? false);
    }

    /** Trusted by hand, or by the shop's automatic threshold. */
    public static function isTrusted(Tenant $tenant, ?BotUser $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (self::marked($user)) {
            return true;
        }
        $after = self::autoAfter($tenant);

        return $after > 0 && self::paidCount($user) >= $after;
    }

    /**
     * May this customer use this rail, as far as trust goes?
     *
     * A rail the shop did not restrict is open to everybody — the COUNT query only runs when the
     * answer can depend on it.
     */
    public static function allows(Tenant $tenant, ?BotUser $user, string $rail): bool
    {
        return ! self::restricts($tenant, $rail) || self::isTrusted($tenant, $user);
    }

    /**
     * Confirmed payments on this customer's orders — the same count `gateway_after_n` reads.
     *
     * Not on orders that were refunded, and none at all until the customer has once paid from OUTSIDE the shop: a few
     * cheap purchases from a gift or lottery balance used to unlock the owner's personal card.
     */
    public static function paidCount(?BotUser $user): int
    {
        if ($user === null) {
            return 0;
        }

        $paid = Payment::whereHas('order', fn ($q) => $q->where('bot_user_id', $user->id)->where('status', '!=', 'refunded'))
            ->where('status', 'confirmed');

        return (clone $paid)->whereNotIn('rail', ['wallet', 'rcredit', 'exempt', 'free'])->exists() ? $paid->count() : 0;
    }

    /** Mark or unmark by hand. Kept off mass assignment, like `is_banned`. */
    public static function mark(BotUser $user, bool $trusted): void
    {
        $user->forceFill(['is_trusted' => $trusted])->save();
    }
}
