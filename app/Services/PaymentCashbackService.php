<?php

namespace App\Services;

use App\Accounting\RailSurcharge;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentCashbackRedemption;
use App\Models\PaymentCashbackRule;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PaymentCashbackService
{
    public const RAILS = ['all', 'card', 'gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto'];

    /**
     * What a rule may pay on. `both` is the default for a new rule, because a shop steering
     * customers onto a cheaper rail wants that on everything it sells, not only on top-ups.
     */
    public const SCOPES = [
        'both' => 'شارژ کیف پول و خرید',
        'topup' => 'فقط شارژ کیف پول',
        'purchase' => 'فقط خرید سرویس',
    ];

    /** A wallet top-up. */
    public const TOPUP = 'topup';

    /** Anything the shop sold — a new service, a renewal, extra volume or days. */
    public const PURCHASE = 'purchase';

    /**
     * What a payment is FOR, as a cashback rule reads it. A top-up that pays the shortfall of a purchase
     * («پرداخت ترکیبی»: `then_pay_order`) is a purchase in everything but its plumbing — the money goes into
     * the wallet only to come straight out for the service. Read as a top-up, a «فقط شارژ کیف پول» rule
     * paid on service purchases paid by card , and a «فقط خرید» rule skipped them.
     */
    public static function scopeOf(Order $order): string
    {
        $meta = $order->meta ?? [];

        return ($meta['wallet_topup'] ?? false) && (int) ($meta['then_pay_order'] ?? 0) <= 0 ? self::TOPUP : self::PURCHASE;
    }

    /**
     * @param  string  $scope  self::TOPUP or self::PURCHASE — what this payment is FOR
     * @return array{rule: PaymentCashbackRule, amount: int}|null
     */
    public function preview(Tenant $tenant, string $rail, int $amount, string $scope = self::TOPUP, ?Carbon $at = null): ?array
    {
        if (! in_array($rail, array_diff(self::RAILS, ['all']), true) || $amount <= 0) {
            return null;
        }
        if (! in_array($scope, [self::TOPUP, self::PURCHASE], true)) {
            return null;
        }

        $at ??= now();
        $rule = PaymentCashbackRule::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->whereIn('rail', [$rail, 'all'])
            ->whereIn('applies_to', [$scope, 'both'])
            ->where('min_amount', '<=', $amount)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $at))
            ->orderByDesc('min_amount')
            ->orderByRaw('CASE WHEN rail = ? THEN 0 ELSE 1 END', [$rail])
            ->orderByDesc('id')
            ->first();

        if (! $rule || ($reward = $this->calculate($rule, $amount)) <= 0) {
            return null;
        }

        return ['rule' => $rule, 'amount' => $reward];
    }

    public function calculate(PaymentCashbackRule $rule, int $amount): int
    {
        $reward = $rule->reward_type === 'percent'
            ? (int) round($amount * (float) $rule->reward_value / 100)
            : (int) round((float) $rule->reward_value);

        if ($rule->max_reward !== null && (int) $rule->max_reward > 0) {
            $reward = min($reward, (int) $rule->max_reward);
        }

        // Never more than the payment itself: «۵۰٬۰۰۰ تومان ثابت» on a 10,000 top-up paid people to top up.
        return max(0, min($reward, $amount));
    }

    /**
     * What an ORDER would earn on this rail — the figure an invoice may promise.
     *
     * The invoice and the credit ask the same questions here, so a 🎁 is never shown and then withheld: a reseller's
     * credit top-up earns nothing (OrderService credits the line and returns).
     *
     * @return array{rule: PaymentCashbackRule, amount: int}|null
     */
    public function previewFor(Order $order, string $rail, int $amount): ?array
    {
        $meta = $order->meta ?? [];
        if (($meta['trial'] ?? false) || (int) ($meta['reseller_credit'] ?? 0) > 0) {
            return null;
        }

        return $this->preview($order->tenant, $rail, $amount, self::scopeOf($order));
    }

    /**
     * Credit one confirmed payment exactly once — a top-up or a purchase.
     *
     * Which of the two it is comes from the ORDER, not from the caller, so the two paths into this
     * (fulfillWalletTopup and markPaid) cannot disagree about what they are rewarding. May be called
     * inside the order transaction; Laravel safely nests it on the same connection.
     *
     * Idempotency is the unique `payment_id` on the redemption, which is the right key: a replayed
     * callback, an admin re-approving a receipt and the recovery sweep all converge on one payment.
     */
    public function reward(Order $order, Payment $payment): ?PaymentCashbackRedemption
    {
        if ($order->tenant_id !== $payment->tenant_id
            || $payment->order_id !== $order->id
            || $payment->status !== 'confirmed') {
            return null;
        }

        // A free delivery is not a payment. Trials, gift claims and family children are minted as
        // zero-amount paid orders, and paying cashback on one would be paying for nothing sold —
        // `$amount <= 0` in preview() catches the zero case, and this catches a trial priced above it.
        if ($order->meta['trial'] ?? false) {
            return null;
        }

        $scope = self::scopeOf($order);

        return DB::transaction(function () use ($order, $payment, $scope) {
            if (PaymentCashbackRedemption::where('payment_id', $payment->id)->exists()) {
                return null;
            }

            // Priced on what the customer BOUGHT or loaded, not on the gateway fee they paid on top.
            $preview = $this->previewFor($order, $payment->rail, RailSurcharge::baseOf($payment));
            if (! $preview) {
                return null;
            }

            $redemption = PaymentCashbackRedemption::create([
                'tenant_id' => $order->tenant_id,
                'rule_id' => $preview['rule']->id,
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'bot_user_id' => $order->bot_user_id,
                'reward_amount' => $preview['amount'],
            ]);

            app(WalletService::class)->credit(
                $order->botUser,
                $preview['amount'],
                'cashback',
                ($scope === self::TOPUP ? 'کش‌بک شارژ · ' : 'کش‌بک خرید · ').$preview['rule']->name,
                $payment,
            );

            return $redemption;
        });
    }

    /**
     * Take the cashback back when its order is refunded.
     *
     * Both engines pay into the same wallet and both have to be undone here: the rule-based
     * redemptions (a row per payment) and the flat `branding['cashback_percent']` credit (a boolean
     * on the order). Neither was ever reversed, so a refunded order returned the price AND left the
     * percentage behind — a purchase that pays the buyer to make it, repeatable as often as they
     * like.
     *
     * Clawed back only as far as the balance stretches, like any reversal: the
     * money may be spent, and a negative wallet is not a debt the customer agreed to. The redemption
     * row is deleted so a re-paid order can legitimately earn again, and the shortfall goes to the
     * audit log — which is where «why is this figure not round?» is answered.
     *
     * `$share` is the FRACTION of the order being handed back. A partial refund — the unused half of
     * a half-consumed service — must reclaim a matching share of the reward and no more: taking all
     * of it back for half the price would make a partial refund cost the customer money on a service
     * they really used. The reseller charge cannot be split this way,
     * which is why an order carrying it is offered the full refund only (RefundService::
     * partialBlocked); the cashback is a single wallet figure and divides cleanly.
     */
    public function reverse(Order $order, float $share = 1.0): int
    {
        $share = max(0.0, min(1.0, $share));

        $user = $order->botUser;
        $wallet = app(WalletService::class);
        $taken = 0;
        $owed = 0;

        // …and the reward of the top-up that paid the rest of this order («پرداخت ترکیبی»): it was earned on the
        // purchase and is recorded against the top-up, so a refund returned the price and left it behind.
        $paidBy = Order::where('tenant_id', $order->tenant_id)->where('bot_user_id', $order->bot_user_id)
            ->where('meta->then_pay_order', $order->id)->pluck('id')->push($order->id);

        foreach (PaymentCashbackRedemption::whereIn('order_id', $paidBy)->get() as $redemption) {
            $amount = (int) round((int) $redemption->reward_amount * $share);
            $owed += $amount;

            DB::transaction(function () use ($redemption, $user, $amount, $order, $wallet, &$taken): void {
                if ($user && $amount > 0) {
                    $taken += $wallet->clawback($user, $amount, 'cashback', 'عودت کش‌بک · '.$order->tracking_number, $order);
                }
                $redemption->delete();
            });
        }

        // The flat per-shop percentage. Its amount is stamped on the order at credit time; orders
        // credited before that stamp existed are recomputed from the shop's percentage, which is the
        // only figure available and is right unless the seller has since changed it.
        if (($order->meta['cashback_credited'] ?? false) && ! ($order->meta['cashback_reversed'] ?? false)) {
            $flat = (int) ($order->meta['cashback_amount'] ?? 0);
            if ($flat <= 0) {
                $percent = (float) ($order->tenant?->branding['cashback_percent'] ?? 0);
                $flat = (int) round((int) $order->amount * $percent / 100);
            }
            $flat = (int) round($flat * $share);
            $owed += $flat;

            DB::transaction(function () use ($order, $user, $flat, $wallet, &$taken): void {
                if ($user && $flat > 0) {
                    $taken += $wallet->clawback($user, $flat, 'cashback', 'عودت کش‌بک · '.$order->tracking_number, $order);
                }
                $locked = Order::whereKey($order->id)->lockForUpdate()->first();
                $locked?->update(['meta' => array_merge($locked->meta ?? [], ['cashback_reversed' => true])]);
            });

            $order->refresh();
        }

        if ($owed > 0) {
            AuditLog::record($order->tenant_id, 'order.cashback_reversed', null, $order, [
                'owed' => $owed,
                'taken' => $taken,
                'short' => max(0, $owed - $taken),
            ]);
        }

        return $taken;
    }
}
