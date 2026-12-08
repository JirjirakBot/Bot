<?php

namespace App\Support;

use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Services\DiscountReservation;
use App\Services\PricingService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What an order costs once quantity and discounts are both in play.
 *
 * Two calculations that must agree and had drifted apart once already.
 *
 * ── `amount` is the wrong number to multiply ────────────────────────────────────────────────
 *
 * unitPrice() exists because `amount` on a discounted order is the DISCOUNTED total, so using it as
 * the per-config price compounds the discount into every extra config a family bundle adds. The
 * captured unit price is preferred, then the discount's own `base_amount`, and only then the amount —
 * in that order, because each is a better answer than the next about what one config was worth
 * before anybody took anything off it.
 *
 * Not in the bot layer because the mini-app checkout does the same arithmetic, and two copies of a
 * pricing rule is one copy of a pricing bug.
 */
final class OrderPricing
{
    /**
     * The pre-discount price of a pending order. `amount` alone is wrong once a discount has been
     * applied (it is the discounted total), so the discount's own `base_amount` takes precedence.
     *
     * @param  array<string,mixed>  $meta
     */
    public static function unitPrice(Order $order, array $meta): int
    {
        return (int) ($meta['base_amount'] ?? $order->amount);
    }

    /**
     * Re-total a pending order after its composition changed (extra users) and
     * re-stamp `base_amount` — the pre-discount price a coupon is computed off.
     *
     * Leaving a STALE base behind is a money bug: a buyer could pick 2 configs, apply a code
     * (base_amount = 2-config price), switch to 6 configs, then re-apply the same code — which
     * recomputes off the old, smaller base and charges the 2-config discounted price for 6.
     * A discount already reserved for this order is re-applied to the new base so changing the
     * quantity doesn't silently drop the coupon the buyer already holds.
     *
     * `$honoured`: the code is taking money off this invoice and the change is no re-total (a bump
     * taken back), so a code switched off or expired since keeps the promise the invoice made.
     *
     * @param  array<string,mixed>  $meta
     * @return array{0:int,1:array<string,mixed>} the new amount and the updated meta
     */
    public static function reprice(Order $order, int $base, array $meta, bool $honoured = false): array
    {
        $base = max(0, $base);
        $meta['base_amount'] = $base;

        $discount = ($order->discount_code && ($meta['discount_id'] ?? null))
            ? DiscountCode::find($meta['discount_id'])
            : null;
        if (! $discount) {
            return [$base, $meta];
        }

        // The code was checked against the base it was APPLIED to, and against a shop that was in a
        // particular state; this method hands it a different base, possibly minutes later. Three of
        // those rules can have stopped holding, and all three are re-asked rather than assumed:
        //
        //  · `min_amount` — the one that breaks when the base goes DOWN. Apply a «حداقل ۲۰۰٬۰۰۰»
        //    code to a five-config bundle, then set the quantity back to one, and the old code
        //    re-applied itself to a 50,000 order it was never valid for.
        //  · `is_active` — a seller who switches a leaked code off expects it to stop discounting.
        //    An invoice already holding it kept getting the money off on every quantity change.
        //  · the window — same for a code whose `expires_at` has since passed.
        //
        // In all three the code STAYS on the order: its slot is still reserved, `remove` is what
        // gives that back, and PriceBreakdown already knows how to render a code worth zero. It
        // simply takes nothing off a total it no longer covers. If it is still worth nothing when the
        // invoice is charged, dropOutOfScopeDiscount() hands the slot back rather than spend it.
        $expired = $discount->expires_at !== null && $discount->expires_at->isPast();
        $notStarted = $discount->starts_at !== null && $discount->starts_at->isFuture();

        if ((! $honoured && (! $discount->is_active || $expired || $notStarted))
            || ($discount->min_amount && $base < (int) $discount->min_amount)
            // …and its SCOPE, for the same reason: see DiscountCode::scopeRefusal().
            || $discount->scopeRefusal($order) !== null) {
            return [$base, $meta];
        }

        return [max(0, $base - self::discountOff($order, $discount, $base, $meta)), $meta];
    }

    /**
     * Order meta that means the total is NOT «today's plan quote + extra users», so a fresh
     * quote cannot rebuild it: a custom build, a ready product (supplier-quoted or not), a panel login, a trial, a wallet top-up, a renewal the shop drew itself (auto-renew, a
     * Stars subscription, an admin), an exempt sale, or one with a hybrid top-up already sized to it.
     */
    private const OFF_CATALOGUE = [
        'custom', 'manual', 'panel_seat', 'trial', 'wallet_topup',
        'auto', 'stars_subscription', 'hybrid_topup_order', 'exempt', 'admin_renew', 'reseller_buy',
    ];

    /** How long after opening a payment the customer counts as still paying it (followCatalogue). */
    private const PAYING_MINUTES = 30;

    /**
     * Bring a pending VPN-plan invoice up to today's price; true when its total moved.
     *
     * `amount` is frozen when the invoice is drawn. A seller who raised a plan's price watched
     * «✅ ادامه پرداخت» charge the OLD price days later, as did a rail tapped on the old invoice.
     * Re-quoted here with the same PricingService::quote() the invoice was drawn with (the buyer's
     * group, reseller rate and node surcharge included), and in both directions: a price cut reaches
     * the waiting buyer as well.
     *
     * The plan's part of the base is read the way ReceiptNotice::priceDrift() reads it: extra users
     * and an accepted bump sit on top of the plan's quote and are carried over unchanged. A reserved
     * code is re-applied to the new base and honoured as the invoice promised. Never while a receipt
     * is with a reviewer (that customer paid the old total), and never on an order whose total a
     * quote cannot rebuild (OFF_CATALOGUE, ready products).
     */
    public static function followCatalogue(Order $order): bool
    {
        // A plan sale or renewal only: a service add-on, a server move or a wallet top-up carries a
        // plan_id too, but its total is that add-on's or that move's, never the plan's quote.
        if ($order->status !== 'pending' || ! $order->plan_id || ! in_array($order->type, ['new', 'renew'], true)) {
            return false;
        }

        $moved = DB::transaction(function () use ($order): bool {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending' || self::underReview($locked)) {
                return false;
            }
            // Mid-payment: a gateway page opened minutes ago would be retired under the customer, and
            // the money they are about to pay would land in their wallet instead of buying the plan.
            if ($locked->payments()->where('status', 'pending')
                ->where('created_at', '>=', now()->subMinutes(self::PAYING_MINUTES))->exists()) {
                return false;
            }
            // A card or crypto invoice that told the customer an exact figure to send, at any age: the
            // transfer may already be made with the receipt still to come. Retired, that receipt would
            // be answered «منتظر رسید نیستیم» — the money stranded between the customer and the
            // shop. The figure they were given is honoured instead.
            if ($locked->payments()->where('status', 'pending')
                ->where(fn ($q) => $q->whereNotNull('expected_amount')->orWhereNotNull('foreign_amount'))->exists()) {
                return false;
            }
            $meta = $locked->meta ?? [];
            if (array_intersect_key($meta, array_flip(self::OFF_CATALOGUE)) !== []) {
                return false;
            }
            $plan = $locked->plan;
            if (! $plan || $plan->is_manual) {
                return false;
            }

            $extras = (int) ($meta['users_charge'] ?? 0)
                + (int) (is_array($meta['bump'] ?? null) ? ($meta['bump']['price'] ?? 0) : 0);
            $was = (int) ($meta['base_amount'] ?? $locked->amount) - $extras;

            try {
                $buyer = $locked->botUser;
                $location = ($meta['location_id'] ?? null) ? Location::find($meta['location_id']) : null;
                $quote = app(PricingService::class)->quote($plan, $location, $buyer?->activeReseller(), $buyer);
            } catch (Throwable $e) {
                report($e);

                return false;
            }
            $now = (int) $quote['amount'];
            if ($now <= 0 || $now === $was) {
                return false;
            }

            // The invoice's «قیمت پلن» line reads the quote; the extra users' list price rides on it
            // exactly as UserCountScreen added it.
            if ($quote['source']) {
                $quote['list'] = (int) $quote['list'] + (int) ($meta['users_list'] ?? 0);
                $meta['quote'] = $quote;
            } else {
                unset($meta['quote']);
            }

            $before = (int) $locked->amount;
            [$amount, $meta] = self::reprice($locked, $now + $extras, $meta, honoured: true);
            $locked->update(['amount' => $amount, 'meta' => $meta]);
            if ($amount !== $before) {
                self::retirePendingPayments($locked);
            }

            return $amount !== $before;
        });

        if ($moved) {
            $order->refresh();
        }

        return $moved;
    }

    /**
     * Take a code off a pending invoice it no longer covers, at the moment the invoice is charged.
     *
     * The product/server/type/group scope was asked once, when the code was typed. Between that and
     * the tap on «پرداخت» the seller can re-scope the code to another plan, delete the plan it was
     * for, or move the customer to another group — and the discount rode along to the charge anyway.
     * This is the re-ask, run by every bot payment entry (BuyScreen::pay / confirmWallet / hybrid).
     *
     * Only the SCOPE is re-asked. A code the seller switched off or that expired after it was applied
     * is deliberately honoured at the charge — that is a promise made on an invoice the customer is
     * looking at (only a re-total from a new quantity drops it to zero; see `reprice()`, whose
     * `$honoured` keeps it for taking a bump back). A code aimed at a different product was never a
     * promise about this one.
     *
     * The reservation is released (the slot goes back to the code's cap and the buyer's allowance)
     * and the total returns to `base_amount`, exactly as «❌ حذف تخفیف» does.
     *
     * @return bool true when a code was taken off
     */
    public static function dropOutOfScopeDiscount(Order $order): bool
    {
        // A receipt under review paid the total as it stands; dropping the code now would refuse it.
        if (! $order->discount_code || $order->status !== 'pending' || self::underReview($order)) {
            return false;
        }

        $meta = $order->meta ?? [];
        $discount = ($meta['discount_id'] ?? null) ? DiscountCode::find($meta['discount_id']) : null;

        if (! $discount && ! ($meta['discount_id'] ?? null)) {
            return false;   // a code set by an admin/legacy path without an id — not ours to judge
        }
        // Held by an id that no longer resolves (the code was deleted): nothing left to scope it,
        // and nothing to honour either — the same outcome as a code that no longer covers the order.
        if ($discount && $discount->scopeRefusal($order) === null) {
            // In scope, but worth nothing: reprice() leaves a code on the invoice at zero when its
            // minimum stopped being met (the bundle or user count went down), or it was switched off
            // or ran out before the last re-total. Paid like that, the reservation became a
            // redemption — a use off `max_uses`, the buyer's `per_user_limit` spent, a «conversion»
            // in the campaign stats — for a code that took nothing off. It comes off here, silently:
            // the total does not move, so there is nothing to redraw and the charge goes ahead.
            if ((int) $order->amount >= (int) ($meta['base_amount'] ?? $order->amount)) {
                DiscountReservation::release($order);
                unset($meta['discount_id']);
                $order->update(['discount_code' => null, 'meta' => $meta]);
            }

            return false;
        }

        DiscountReservation::release($order);

        $base = (int) ($meta['base_amount'] ?? $order->amount);
        unset($meta['discount_id']);
        $order->update(['amount' => max(0, $base), 'discount_code' => null, 'meta' => $meta]);
        self::retirePendingPayments($order);

        return true;
    }

    /**
     * The order's total just changed: every invoice raised for the OLD total is wrong, and retired.
     *
     * A gateway link (with its surcharge) or a card invoice (with its `expected_amount`) opened before
     * a code came off still asks for the discounted figure. Paid, it fulfilled the order at the price
     * of a code whose use had already been handed back — reusable on the next order, without limit.
     * Retired, the next tap draws a fresh invoice at the real total; PaymentCallbackController will
     * not mark an order paid on a retired payment's confirmation either. The same move hybridTopUp()
     * and ExemptCheckout make for the same reason.
     */
    public static function retirePendingPayments(Order $order): int
    {
        // Never one whose receipt (or TXID) is already with a reviewer: that customer has PAID the old
        // total, and failing it — `expected_amount` gone — left an approval that found nothing to
        // approve and the money stranded. The screens that move a total refuse while one exists
        // (underReview), so this is the backstop for any path that forgets to ask.
        return $order->payments()->where('status', 'pending')
            ->whereNull('receipt_path')->whereNull('txid')
            ->update([
                'status' => 'failed',
                'expected_amount' => null,
            ]);
    }

    /**
     * Is a receipt for this invoice with a reviewer right now? While it is, the total must not move.
     *
     * A code applied or removed, a family size or the gift switch or the user count changed: each
     * reprices the order, and the receipt under review is for the OLD figure. Changing it anyway
     * either strands that payment or approves it at a price the order no longer has.
     */
    public static function underReview(Order $order): bool
    {
        return $order->payments()->awaitingReview()->exists();
    }

    /** What the screens say when they refuse for that reason. */
    public const UNDER_REVIEW = 'رسید پرداخت شما برای این فاکتور در حال بررسی است؛ تا مشخص شدن نتیجه، فاکتور قابل تغییر نیست.';

    /**
     * What this code takes off this base — the one copy of that arithmetic.
     *
     * It lived twice: here, and again in DiscountEntryScreen where a customer first types the code.
     * Two copies of a pricing rule is one copy of a pricing bug, which is what the class docblock
     * above already says about `unitPrice`, and it is why the shop's discount ceiling could not have
     * been added in one place. Both callers now come through here, so the ceiling is enforced on the
     * screen that applies a code and again on every later reprice — a buyer cannot reach a cheaper
     * total by changing their bundle size after the fact.
     *
     * @param  array<string,mixed>  $meta  the order's meta, for the list price the ceiling reads
     */
    public static function discountOff(Order $order, DiscountCode $discount, int $base, array $meta): int
    {
        $running = $base;
        $off = $discount->type === 'percent' ? (int) round($running * $discount->value / 100) : (int) $discount->value;
        if ($discount->type === 'percent' && $discount->max_discount) {
            $off = min($off, (int) $discount->max_discount);
        }

        $tenant = $order->tenant;
        if (! $tenant) {
            return max(0, $off);   // no tenant to read a ceiling from; behave as before
        }

        return max(0, PriceFloor::clamp($tenant, PriceFloor::listPrice($base, $meta), $running, $off));
    }
}
