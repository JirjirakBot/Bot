<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\Tenant;

/**
 * Whether discount codes work for a reseller — two separate switches, a programme default for each,
 * and a per-reseller override on top.
 *
 * ── Two cases, not one ──────────────────────────────────────────────────────────────────────
 *
 * «Codes for resellers» meant two different things that a seller wants to decide separately:
 *
 *  · OWN — the reseller buying for themselves in the parent shop's bot. They already pay the
 *    wholesale price (PricingService::forBuyer / planPrice), so a public 20٪ code on top of a 30٪
 *    reseller discount sold them the service at half price — a stack nobody priced.
 *  · SUB — codes typed by the customers of the reseller's own white-label bot. Those customers pay
 *    the reseller's retail price while the reseller is debited wholesale either way, so a code there
 *    comes out of the reseller's margin. The parent may still want to forbid it (to stop a reseller
 *    under-cutting the shop's own retail with the shop's campaign codes, for instance). With SUB
 *    off, NO code applies inside that bot — the parent's campaign codes and the reseller's own alike —
 *    and the «🎟 کد تخفیف» button is not drawn there.
 *
 * ── Where each layer lives ──────────────────────────────────────────────────────────────────
 *
 * The programme default sits in `branding['reseller_program']` (codes_own / codes_sub, both ON when
 * absent, which is how every shop behaved before this existed). The override sits in the reseller's
 * `limits` JSON next to `hidden_panels` — the existing home for per-reseller fences — as 'on', 'off',
 * or absent for «پیش‌فرض». No migration: both are keys in JSON columns that already exist.
 *
 * Unlike the other programme defaults (tier, discount, ceilings), which are STAMPED onto a reseller
 * at activation, this one is read live: a reseller on «پیش‌فرض» follows the programme switch the
 * moment it flips. That is the point of offering «پیش‌فرض» as a third state at all.
 *
 * ── Asked again at the charge ───────────────────────────────────────────────────────────────
 *
 * DiscountCode::closedFor() asks refusal() below, and scopeRefusal() asks closedFor(), so a code put
 * on an invoice before the switch went off is taken back off — reservation released — when the
 * invoice is paid (OrderPricing::dropOutOfScopeDiscount) or repriced. This is a fence about WHO may
 * use codes, like the customer-group scope, and is treated like one; it is not the «code expired
 * after you applied it» case, which is honoured as a promise.
 */
final class ResellerDiscountCodes
{
    public const OWN = 'own';

    public const SUB = 'sub';

    public const CASES = [self::OWN, self::SUB];

    /** How each case is named on the admin screens. */
    public const LABELS = [
        self::OWN => 'کد تخفیف در خرید خود نماینده',
        self::SUB => 'کد تخفیف در ربات نماینده',
    ];

    /** The programme default for one case — ON unless the seller switched it off. */
    public static function programDefault(Tenant $parent, string $case): bool
    {
        return (bool) (ResellerProgram::forTenant($parent)['codes_'.$case] ?? true);
    }

    /**
     * A stored switch read as on / off, or null when it says neither.
     *
     * Only this class writes these keys ('on' / 'off' in `limits`, a bool in the programme), but both
     * live in hand-editable JSON that an export/import or a support fix can rewrite. A plain `(bool)`
     * read «off», «false» and «0» as ON — a seller's «no codes for resellers» silently became «codes
     * for everybody» — and a strict match on 'on'/'off' read `false` as «پیش‌فرض». So every spelling
     * of yes and no is honoured, and anything else (null, '', «maybe», an array) is no opinion.
     */
    public static function flag(mixed $value): ?bool
    {
        if ($value === null || $value === '' || is_array($value) || is_object($value)) {
            return null;
        }

        return filter_var(is_string($value) ? trim($value) : $value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    /** This reseller's own setting for one case, or null when they follow the programme. */
    public static function override(Reseller $reseller, string $case): ?bool
    {
        $limits = is_array($reseller->limits) ? $reseller->limits : [];

        return self::flag($limits['codes_'.$case] ?? null);
    }

    /** What actually applies to this reseller for one case. */
    public static function allows(Reseller $reseller, string $case): bool
    {
        $override = self::override($reseller, $case);
        if ($override !== null) {
            return $override;
        }
        $parent = $reseller->parentTenant;

        return $parent ? self::programDefault($parent, $case) : true;
    }

    /** «پیش‌فرض» → «روشن» → «خاموش» → «پیش‌فرض». Returns the new override. */
    public static function cycle(Reseller $reseller, string $case): ?bool
    {
        $next = match (self::override($reseller, $case)) {
            null => 'on',
            true => 'off',
            false => null,
        };
        // A `limits` that is not an array (a hand-edited row) cannot be written into; start it afresh
        // rather than throw on the admin's tap.
        $limits = is_array($reseller->limits) ? $reseller->limits : [];
        if ($next === null) {
            unset($limits['codes_'.$case]);
        } else {
            $limits['codes_'.$case] = $next;
        }
        $reseller->update(['limits' => $limits]);

        return self::override($reseller, $case);
    }

    /** The label a button prints for one reseller's case: «پیش‌فرض (روشن)», «روشن», «خاموش». */
    public static function stateLabel(Reseller $reseller, string $case): string
    {
        $override = self::override($reseller, $case);
        if ($override === null) {
            return 'پیش‌فرض ('.(self::allows($reseller, $case) ? 'روشن' : 'خاموش').')';
        }

        return $override ? 'روشن' : 'خاموش';
    }

    /**
     * Why a discount code may not be used by this buyer in this bot, or null when it may.
     *
     * Two independent questions, both asked: is this bot a reseller's white-label bot whose codes are
     * off (SUB), and is the buyer a trading reseller whose own purchases may not carry a code (OWN).
     * A buyer in a sub-bot is a different BotUser row from the reseller's own, so the two never
     * confuse one person for the other.
     *
     * OWN is asked of the buyer as they are now AND of the invoice as it was priced: an order created
     * while they traded carries `reseller_id` and their wholesale price. Suspending them afterwards
     * does not re-price that invoice, so «a suspended reseller is an ordinary customer again» used to
     * let them type a public code onto the wholesale total — exactly the stack OWN exists to stop.
     */
    public static function refusal(?Tenant $tenant, ?BotUser $buyer, ?Order $order = null): ?string
    {
        if ($tenant && $tenant->type === 'reseller' && ! self::subBotAllows($tenant)) {
            return 'کد تخفیف در این ربات فعال نیست.';
        }
        $reseller = $buyer?->activeReseller() ?? self::pricedAsReseller($order, $buyer);
        if ($reseller && ! self::allows($reseller, self::OWN)) {
            return 'کد تخفیف برای خرید نماینده‌ها فعال نیست.';
        }

        return null;
    }

    /** The reseller this buyer's invoice was priced for, when it was priced at their wholesale rate. */
    private static function pricedAsReseller(?Order $order, ?BotUser $buyer): ?Reseller
    {
        if (! $order?->reseller_id || ! $buyer) {
            return null;
        }
        $reseller = Reseller::find($order->reseller_id);

        // Only the buyer's OWN reseller row: `reseller_id` on somebody else's order says nothing about
        // whether this buyer bought at wholesale.
        return $reseller && (int) $reseller->bot_user_id === (int) $buyer->id ? $reseller : null;
    }

    /** Do codes work inside this reseller bot? A bot with no reseller behind it is left as it was. */
    public static function subBotAllows(Tenant $tenant): bool
    {
        if ($tenant->type !== 'reseller') {
            return true;
        }
        $reseller = $tenant->owningReseller ?? Reseller::where('tenant_id', $tenant->id)->first();

        return $reseller ? self::allows($reseller, self::SUB) : true;
    }
}
