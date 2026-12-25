<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Everything a sale PAID OUT, handed back when the sale is handed back.
 *
 * A refund used to mean different things depending on which button reached it: the admin
 * «♻️ بازپرداخت» reversed the reseller charge, the failed-fulfilment refund inside OrderService
 * reversed only the reseller charge, and none of them reversed cashback.
 *
 * The gap that costs money is the arithmetic one: a purchase pays a percentage back to the buyer, so
 * a refunded order that reverses nothing returns MORE than it took in.
 *
 * So the reversals travel together, in one call, and every refund path makes it. Each one is
 * individually idempotent — a boolean on the order, a unique row, a deleted row — which is what lets
 * this be called from a path that may already have reversed half of it.
 *
 * ── Never below zero ────────────────────────────────────────────────────────────────────────
 *
 * The money being clawed back may already be spent: a customer can have spent their cashback on
 * the next order. It is taken back only as far as the balance allows, and the shortfall is recorded rather than turned into a debt neither party agreed
 * to. A negative balance is a support ticket at best and an account nobody can use at worst; a
 * recorded shortfall is a number the shop can decide about.
 */
class SaleReversal
{
    public function __construct(
        private readonly PaymentCashbackService $cashback,
    ) {}

    /**
     * Undo the reseller charge and the cashback for one refunded order.
     *
     * Safe to call inside the caller's transaction (every step is a nested transaction on the same
     * connection) and safe to call twice. Refreshes `$order`, because reverseResellerCharge writes
     * its flag to a separately-loaded row and a caller that then merges into `$order->meta` would
     * write the stale copy back.
     *
     * `$share` is the fraction of the order being refunded, and only the cashback honours it: the
     * other two are all-or-nothing by construction, which is exactly why an order carrying either is
     * refused a partial refund in the first place (RefundService::partialBlocked).
     *
     * Returns how much cashback was actually taken from the wallet, so the message the customer
     * reads can name the number that landed rather than the number that was refunded.
     */
    public function reverse(Order $order, float $share = 1.0): int
    {
        app(OrderService::class)->reverseResellerCharge($order);
        $clawed = $this->cashback->reverse($order, $share);
        $this->reverseReferral($order, $share, 'recurring_referral');
        // The one-time reward too: buy, refund, and the referrer kept it — with a fresh account each time, for free.
        $this->reverseReferral($order, $share, 'first_referral');
        $this->releaseBuyerReferralBonus($order);
        if ($share >= 1.0 - 1e-9) {
            DiscountReservation::release($order);
        }

        $order->refresh();

        return $clawed;
    }

    private function reverseReferral(Order $order, float $share, string $key): void
    {
        DB::transaction(function () use ($order, $share, $key): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $reward = $locked->meta[$key] ?? null;
            if ($reward === null) {
                return;
            }
            $target = (int) round($reward['amount'] * $share);
            $delta = $target - (int) ($reward['reversed'] ?? 0);
            if ($delta <= 0) {
                return;
            }

            $referrer = BotUser::where('tenant_id', $locked->tenant_id)->find($reward['referrer']);
            $taken = $referrer
                ? app(WalletService::class)->clawback($referrer, $delta, 'commission', 'برگشت پاداش دعوت '.$locked->tracking_number, $locked)
                : 0;
            $reward['reversed'] = $target;
            $reward['reclaimed'] = (int) ($reward['reclaimed'] ?? 0) + $taken;
            $locked->stampMeta([$key => $reward]);

            // All of it came back, so nobody has been paid for this friend: their next real purchase may earn it again.
            if ($key === 'first_referral' && $reward['reclaimed'] >= (int) $reward['amount']) {
                $buyer = BotUser::whereKey($locked->bot_user_id)->lockForUpdate()->first();
                if ($buyer) {
                    $meta = $buyer->meta ?? [];
                    unset($meta['referral_rewarded']);
                    $buyer->forceFill(['meta' => $meta])->save();
                }
            }
        });
    }

    /**
     * The buyer's one-time extra days are claimed at pay-time so two first purchases cannot both
     * take them, and they are delivered by provision reading `bonus_days` off the order. A refund
     * of an order that never became a service therefore has to give the claim back: otherwise a
     * failed provision burns the flag, the refund returns the money, and the next real purchase
     * arrives with nothing.
     *
     * An order that DID produce an account already spent the days on that service; the flag stays.
     *
     * Given back ONCE per order, and stamped so. This is safe to call twice by contract, and by the
     * second call the customer may have claimed the welcome again on a later purchase — a claim this
     * order has no right to release.
     */
    private function releaseBuyerReferralBonus(Order $order): void
    {
        if (! self::carriedWelcomeDays($order) || ($order->meta['referral_bonus_released'] ?? false)) {
            return;
        }
        if (Account::where('order_id', $order->id)->exists()) {
            return;
        }

        $user = $order->botUser;
        if ($user && ($user->meta['referral_buyer_bonus'] ?? false)) {
            $meta = $user->meta ?? [];
            unset($meta['referral_buyer_bonus']);
            $user->forceFill(['meta' => $meta])->save();
        }

        $order->stampMeta(['referral_bonus_released' => true]);
    }

    /**
     * Did this order carry the referred buyer's welcome days — as opposed to `bonus_days` alone?
     *
     * `bonus_days` is shared with other day add-ons, so read as «the welcome gift», a failed or
     * refunded order carrying only an add-on released a welcome the customer had spent on an EARLIER
     * purchase, and their next one got it a second time. So OrderService stamps the welcome's share on its own key, and that key is the answer — only ever
     * on a `new` order, the one type it is stamped on (a renewal never has an account of its own,
     * so a refunded renewal with the add-on read as «welcome never delivered» as well).
     *
     * An order written before that key existed has `bonus_days` only. Without an add-on on it, all
     * of them were the welcome's. With a day add-on, the old stamp OVERWROTE the add-on's days with
     * the welcome's, so a figure other than the add-on's own can only be the welcome's; the one it
     * cannot tell apart — both the same size — is read as the add-on, the side that gives nothing
     * away.
     */
    private static function carriedWelcomeDays(Order $order): bool
    {
        $meta = $order->meta ?? [];
        if ($order->type !== 'new') {
            return false;
        }
        if (array_key_exists('referral_bonus_days', $meta)) {
            return (int) $meta['referral_bonus_days'] > 0;
        }

        $days = (int) ($meta['bonus_days'] ?? 0);
        $bump = is_array($meta['bump'] ?? null) ? $meta['bump'] : null;
        $bumpDays = $bump !== null && ($bump['kind'] ?? null) === 'days' ? (int) ($bump['amount'] ?? 0) : 0;

        return $days > 0 && $days !== $bumpDays;
    }
}
