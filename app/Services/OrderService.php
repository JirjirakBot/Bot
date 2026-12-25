<?php

namespace App\Services;

use App\Accounting\RailSurcharge;
use App\Bot\BotFactory;
use App\Bot\Screens\InvoiceScreen;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Jobs\ProvisionAccountJob;
use App\Jobs\SendCustomerNoticeJob;
use App\Models\AbandonedCheckout;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentCashbackRedemption;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Payments\PaymentManager;
use App\Services\Provisioning\LocationSelector;
use App\Support\AdminNotifier;
use App\Support\CashbackNotice;
use App\Support\CopyButton;
use App\Support\FixedTerms;
use App\Support\Journey;
use App\Support\NoticeAction;
use App\Support\OfferCode;
use App\Support\OrderPricing;
use App\Support\ReferralGift;
use App\Support\ReferralRewards;
use App\Support\SaleSource;
use App\Support\ServiceTargets;
use App\Support\TelegramSender;
use App\Support\TopUpPrice;
use App\Support\Ui;
use App\Support\UserCount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

class OrderService
{
    /** Order types that are a real sale of a plan, and so draw down a reseller's prepaid credit. */
    public const BILLABLE_TYPES = ['new', 'renew'];

    public function __construct(private readonly PricingService $pricing) {}

    public function createNew(BotUser $user, Plan $plan, ?Location $location = null): Order
    {
        $reseller = $user->activeReseller();
        $quote = $this->pricing->quote($plan, $location, $reseller, $user);

        $order = Order::create([
            'tenant_id' => $user->tenant_id,
            'bot_user_id' => $user->id,
            'plan_id' => $plan->id,
            'reseller_id' => $reseller?->id,
            'type' => 'new',
            'status' => 'pending',
            'amount' => $quote['amount'],
            'currency' => $user->tenant->currency ?? 'IRT',
            // The quote travels WITH the order, so the invoice can say why the amount is what it is
            // without recomputing it against a catalogue the seller may have edited since.
            'meta' => ['location_id' => $location?->id] + ($quote['source'] ? ['quote' => $quote] : []),
        ]);

        Journey::event('order.created', [
            'tenant_id' => (int) $order->tenant_id, 'order_id' => (int) $order->id,
            'type' => 'new', 'amount' => (int) $order->amount,
        ]);

        return $order;
    }

    /** Called once payment is confirmed; queues provisioning. Idempotent. */
    public function markPaid(Order $order): void
    {
        if ($order->meta['wallet_topup'] ?? false) {
            $this->fulfillWalletTopup($order);

            return;
        }

        // Atomic pending -> paid: only ONE caller wins the transition. A replayed
        // webhook, an admin double-tap, or a gateway/webhook race therefore cannot
        // reward the referrer twice, double-count a discount, or double-provision.
        $affected = Order::whereKey($order->id)
            ->where('status', 'pending')
            ->update(['status' => 'paid']);

        if ($affected === 0) {
            // Already paid — but chargeResellerCredit is its own idempotent claim. A throw after
            // the CAS used to leave a reseller-tenant sale provisioned with no wholesale debit,
            // and RecoverStuckOrders only re-dispatches the job. Retrying the charge here is
            // free when the flag is already set, and recovers the miss when it is not.
            $this->chargeResellerCredit($order->fresh());

            return;
        }

        $order->refresh();

        Journey::event('order.paid', [
            'tenant_id' => (int) $order->tenant_id, 'order_id' => (int) $order->id,
            'type' => (string) $order->type, 'amount' => (int) $order->amount,
        ]);

        // Which channel earned this sale, written once, here, on the only path where money is
        // actually taken. After the CAS above, so a replayed webhook cannot re-stamp it against a
        // customer row that has moved on since — `bot_users.last_broadcast_at`
        // is mutable, and a source recomputed later is a report that
        // rewrites its own history. See Support\SaleSource.
        try {
            $order->forceFill(['source' => SaleSource::of($order)])->save();
        } catch (Throwable $e) {
            // Attribution is a report, not a fulfilment step. A shop must not lose a paid order
            // because the channel could not be named.
            report($e);
        }

        // The invoice was paid after all: the abandoned-checkout reminder stops chasing it.
        AbandonedCheckout::where('tenant_id', $order->tenant_id)
            ->where('order_id', $order->id)
            ->whereNull('recovered_at')
            ->update(['recovered_at' => now()]);

        $this->chargeResellerCredit($order);

        $this->fulfil($order);

        // Each on its own: they are separate promises to different people, and the order never comes back
        // through here, so one of them throwing used to cost everybody after it their share for good.
        foreach ([
            fn () => $this->rewardReferrer($order),
            fn () => $this->recordDiscount($order),
            fn () => $this->settleReferralOffer($order),
            fn () => $this->creditRuleCashback($order),
            fn () => $this->creditCashback($order),
        ] as $payout) {
            try {
                $payout();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * The fulfilment half of markPaid() and none of the money half — for an order settled by an
     * exemption («معافیت»), which the caller has already flipped to `paid` at amount 0 under its lock.
     *
     * The SAME delivery a paid order gets (the provisioning job), because an exempt purchase is a
     * purchase that simply cost nothing — the way a raffle's plan prize hands things
     * over. What it skips is everything that exists for money that arrived: the reseller's wholesale
     * charge, the referral reward and the buyer's referral bonus, the discount redemption and both
     * cashbacks.
     */
    public function fulfilWithoutPayment(Order $order): void
    {
        $order->refresh();
        if ($order->status !== 'paid') {
            return;
        }

        try {
            $order->forceFill(['source' => SaleSource::of($order)])->save();
        } catch (Throwable $e) {
            report($e);
        }

        AbandonedCheckout::where('tenant_id', $order->tenant_id)
            ->where('order_id', $order->id)
            ->whereNull('recovered_at')
            ->update(['recovered_at' => now()]);

        $this->fulfil($order, referralBonus: false);
    }

    /**
     * Hand over what a paid order bought: the buyer's referral bonus is read off the order meta by
     * the provisioner, so it is added BEFORE the job is dispatched.
     */
    private function fulfil(Order $order, bool $referralBonus = true): void
    {
        if ($referralBonus) {
            $this->maybeAddBuyerReferralBonus($order);
        }
        ProvisionAccountJob::dispatch($order->id);
    }

    /**
     * The rule-based cashback, on a PURCHASE.
     *
     * The engine behind «💰 کش‌بک» only ever paid on wallet top-ups, so a shop that wrote «۵٪ back on
     * card payments» watched it do nothing on the sales those cards actually paid for. The rule
     * decides whether it covers purchases (`applies_to`); this only finds the payment and asks.
     *
     * The payment that SETTLED the order — {@see Order::settlingPayment()}. This used to read
     * «the latest confirmed one», on the reasoning that a part-paid-then-retried order has several
     * and the reward belongs to the one that worked; a failed retry is `status='failed'` and was
     * never a candidate, while an imported order really does carry several confirmed payments and
     * the newest of those can be a year of renewals away from the sale being rewarded.
     *
     * Wallet and reseller-credit rails are excluded by PaymentCashbackService::RAILS rather than
     * here: paying wallet cashback on a wallet purchase is a discount wearing a loyalty badge, and
     * if a shop ever wants it, that is a decision for the rail list.
     */
    private function creditRuleCashback(Order $order): void
    {
        $payment = $order->settlingPayment();

        if (! $payment) {
            return;
        }

        try {
            $redemption = app(PaymentCashbackService::class)->reward($order->fresh(), $payment);
        } catch (Throwable $e) {
            // The customer has paid and the service is being built. A cashback that cannot be
            // credited is worth an alert, never worth failing the sale over.
            report($e);

            return;
        }

        if ($redemption === null) {
            return;
        }

        // Announced here rather than inside reward(), because reward() also runs nested inside the
        // wallet top-up's own transaction — and a Telegram round trip inside a transaction holds a
        // row lock open for the length of a network call. markPaid() is outside one.
        CashbackNotice::toCustomer($order, (int) $redemption->reward_amount, $redemption->rule);
        CashbackNotice::toAdmins($order, (int) $redemption->reward_amount, 'purchase', $redemption->rule);
    }

    /**
     * Re-run fulfilment for a paid order whose build failed (admin «🔄 تلاش مجدد»).
     *
     * @return 'done'|'started'|'busy'|false `busy` when a unique provision job is already in
     *                                       flight — dispatching another is a silent no-op, and
     *                                       telling the admin it «started» was a lie.
     */
    public function retryFulfilment(Order $order): string|false
    {
        if ($order->status !== 'paid') {
            return false;
        }
        try {
            if (Account::where('order_id', $order->id)->exists()) {
                return 'done';
            }
            if (ProvisionAccountJob::isInFlight($order->id)) {
                return 'busy';
            }
            ProvisionAccountJob::dispatch($order->id);

            return 'started';
        } catch (Throwable $e) {
            report($e);
            $this->alertFulfilmentFailure($order, 'پلن', $e);

            return false;
        }
    }

    /**
     * Refund a paid-but-unfulfilled order (admin «💸 عودت», or voiding an uncollected gift). Marks
     * the order refunded so it can't be double-refunded, and tells the buyer.
     *
     * Refunds to whatever actually PAID: a reseller-credit purchase restores the reseller's credit,
     * every other rail (wallet/gateway/card/crypto) becomes wallet store-credit. Handing an rcredit
     * buyer wallet cash instead — as this used to — moved their money into a balance their own
     * shop cannot spend, while their credit stayed down.
     */
    public function refundToWallet(Order $order): bool
    {
        // Guard, money and flag in ONE transaction, against a freshly LOCKED order.
        //
        // The unlocked read this replaced was a check-then-act race: two callers each holding the
        // order as they read it — an admin double-tapping «💸 عودت», or a retry racing a manual
        // refund — both saw "not refunded" and both paid the buyer. Under the lock the loser waits
        // for the winner to commit and then sees the flag.
        //
        // Doing it in one transaction rather than claiming first also means a refund that cannot be
        // paid leaves no trace: no half-claimed order that no later attempt will ever complete.
        $result = DB::transaction(function () use ($order): ?array {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            // Every flag any refund path writes, not just this one's. The three paths stamp
            // different keys — `refunded` here, `ff_refunded` there — and a guard that reads only
            // its own is a guard against itself, not against a second refund arriving by another
            // door.
            if (! $locked || $locked->status === 'refunded'
                || ($locked->meta['ff_refunded'] ?? false)
                || ($locked->meta['refunded'] ?? false)) {
                return null;
            }
            // A worker is building this order's service, or already built it: the refund that
            // switches a service off is RefundService's, and handing money back here would leave
            // the service running — or, mid-build, race the job to `active`.
            if ($locked->status === 'provisioning' || Account::where('order_id', $locked->id)->exists()) {
                return null;
            }

            // A balance top-up whose balance already landed (`active`, see fulfillWalletTopup) has
            // nothing unfulfilled to give back: «عودت» would credit the same money a second time.
            if ($locked->isBalanceTopUp() && $locked->status === 'active') {
                return null;
            }
            // Nor a renewal or add-on the panel already applied (RefundService::applied): money back
            // here would leave the days or gigabytes on the service. «♻️ بازپرداخت» is the refund
            // that settles those, and ProvisionAccountJob's refuses them for the same reason.
            if (in_array($locked->type, ['renew', 'topup'], true) && RefundService::applied($locked)) {
                return null;
            }

            $buyer = $locked->botUser;
            $amount = (int) $locked->amount;
            // Zero from the customer is not zero from everybody: a 100٪ code on a reseller sub-bot's
            // sale still billed the reseller wholesale (addOnSale), and returning null here kept that
            // charge for a service that was never built. Only the reversal runs for those.
            $wholesaleOnly = $amount <= 0
                && ($locked->meta['reseller_charged'] ?? false)
                && ! ($locked->meta['reseller_charge_reversed'] ?? false);
            if (! $buyer || ($amount <= 0 && ! $wholesaleOnly)) {
                return null;
            }

            $rail = $locked->settlingPayment(lock: true)?->rail;
            $reseller = $this->resellerForRefund($locked, $buyer);
            $toCredit = ($rail === 'rcredit' || ($locked->meta['reseller_buy'] ?? false)) && $reseller;

            // A wholesale-only refund has nothing of the customer's to return; SaleReversal below
            // hands the reseller theirs.
            if (! $wholesaleOnly && $toCredit) {
                $lockedReseller = Reseller::whereKey($reseller->id)->lockForUpdate()->first();
                if (! $lockedReseller) {
                    return null;
                }
                $lockedReseller->increment('credit', $amount);
                ResellerTransaction::log($lockedReseller, $amount, 'refund', 'عودت سفارش '.$locked->tracking_number, $locked);
            } elseif (! $wholesaleOnly) {
                // Written as an `adjustment` (the accounting layer reads it so).
                app(WalletService::class)->credit($buyer, $amount, 'adjustment', 'عودت سفارش '.$locked->tracking_number, $locked);
            }

            // Everything the sale paid out, handed back with the price: the reseller's wholesale
            // charge and the buyer's cashback. Run AFTER the money lands, so the
            // cashback is reclaimed out of the refund rather than out of a wallet the customer may
            // have already emptied — see SaleReversal and RefundService.
            $clawed = app(SaleReversal::class)->reverse($locked);

            // SaleReversal refreshed $locked, so this merge cannot clobber the flags it wrote.
            // `refunded_at` too: the reports date a refund by it (RefundService), and this path left
            // it null, so its refunds were dated by whatever touched the row last.
            $locked->update([
                'status' => 'refunded',
                'refunded_at' => $locked->refunded_at ?? now(),
                'meta' => array_merge($locked->meta ?? [], ['ff_refunded' => true], RefundService::unappliedStamp($locked)),
            ]);
            // A customer's request on this order is answered by this refund too — see closeRequests().
            app(RefundService::class)->closeRequests($locked, amount: $amount);

            return ['amount' => $amount, 'toCredit' => $toCredit, 'buyer' => $buyer, 'clawed' => $clawed];
        });

        if ($result === null) {
            return false;
        }
        $order->refresh();
        [$amount, $toCredit, $buyer, $clawed] = [$result['amount'], $result['toCredit'], $result['buyer'], $result['clawed']];

        // Outside the transaction: never hold row locks across a Telegram round-trip. Not for a
        // zero-priced order: the customer paid nothing, and «۰ تومان بازگردانده شد» is no message.
        if ($amount > 0 && $order->tenant?->bot_token && $buyer->telegram_id) {
            $dest = $toCredit ? 'اعتبار نمایندگی شما' : 'کیف پول شما';
            try {
                BotFactory::make($order->tenant->bot_token, $order->tenant)->sendMessage(
                    text: '💸 مبلغ '.number_format($amount)." تومان بابت سفارش ناموفق به {$dest} بازگردانده شد."
                        .RefundService::clawbackNote(['clawed' => $clawed])."\n"
                        .'👛 می‌توانید دوباره برای خرید اقدام کنید.',
                    chat_id: (int) $buyer->telegram_id,
                    reply_markup: new InlineKeyboardMarkup()->addRow(
                        NoticeAction::button('🛒 خرید دوباره', 'menu:buy'),
                        NoticeAction::button('🆘 پشتیبانی', 'menu:support'),
                    ),
                );
            } catch (Throwable $e) {
                report($e);
            }
        }

        return true;
    }

    /** Atomically credit the top-up principal and its payment-method cashback. */
    private function fulfillWalletTopup(Order $order): void
    {
        $result = DB::transaction(function () use ($order): ?array {
            $locked = Order::where('tenant_id', $order->tenant_id)->whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending') {
                return null;
            }

            $payment = $locked->settlingPayment(lock: true);
            if (! $payment) {
                throw new RuntimeException('Cannot fulfill a wallet top-up without a confirmed payment.');
            }

            $user = $locked->botUser()->lockForUpdate()->first();
            if (! $user) {
                throw new RuntimeException('Wallet top-up user was not found.');
            }

            // What the customer was ASKED to transfer, which on the card rail is the price plus the
            // small offset that identifies their invoice. Crediting `amount` handed back a round
            // 100,000 to someone who had been told to send 100,347 and had — so the shop kept the
            // 347 and the customer's own arithmetic disagreed with their balance. The offset exists
            // to fingerprint a deposit, not to be a fee.
            //
            // …and never the «کارمزد درگاه» a customer paid on top (RailSurcharge): that went to the
            // gateway, not into their balance. The base is what they loaded.
            $credit = max(RailSurcharge::baseOf($payment), (int) ($payment->expected_amount ?? 0));

            // «💳 شارژ اعتبار نمایندگی»: a reseller paying the shop to raise their credit line. The
            // same checkout as a wallet load — rails, receipt review, the exact-amount fingerprint,
            // this one locked claim — but the money lands on the credit line, not in a wallet.
            $creditFallback = null;
            if ($resellerId = (int) ($locked->meta['reseller_credit'] ?? 0)) {
                $reseller = Reseller::whereKey($resellerId)
                    ->where('parent_tenant_id', $locked->tenant_id)
                    ->where('bot_user_id', $user->id)
                    ->lockForUpdate()->first();
                if (! $reseller) {
                    // The credit line is gone (deleted, or never this payer's) but the payment is
                    // CONFIRMED and the money is the payer's. Throwing here stranded it on a pending
                    // order for ever; it goes to THEIR wallet instead — never to anybody's reseller
                    // credit — and the admins are told, below, once the transaction has committed.
                    $creditFallback = $resellerId;
                    $locked->update(['meta' => array_merge($locked->meta ?? [], ['reseller_credit_fallback' => 'wallet'])]);
                }
            }
            if ($resellerId && $creditFallback === null) {
                $locked->update(['status' => 'paid']);
                $reseller->increment('credit', $credit);
                ResellerTransaction::log($reseller->fresh(), $credit, 'topup', 'شارژ اعتبار · '.$locked->tracking_number, $payment);
                $locked->update(['status' => 'active']);

                return [
                    'order' => $locked->fresh(['tenant', 'botUser']),
                    'principal' => $credit,
                    'cashback' => 0,
                    'reseller' => $reseller->fresh(),
                ];
            }

            $locked->update(['status' => 'paid']);
            app(WalletService::class)->credit(
                $user,
                $credit,
                'topup',
                'شارژ کیف پول · '.$locked->tracking_number,
                $payment,
            );
            $cashback = app(PaymentCashbackService::class)->reward($locked->fresh(), $payment);
            $locked->update(['status' => 'active']);

            return [
                'order' => $locked->fresh(['tenant', 'botUser']),
                'principal' => $credit,
                'cashback' => (int) ($cashback?->reward_amount ?? 0),
                'credit_fallback' => $creditFallback,
            ];
        });

        if ($result && ($result['credit_fallback'] ?? null) !== null) {
            AdminNotifier::send($result['order']->tenant, '⚠️ شارژ اعتبار نمایندگی'."\n"
                .'خط اعتبار #'.$result['credit_fallback'].' پیدا نشد (حذف شده یا متعلق به این کاربر نیست).'."\n"
                .'💰 '.number_format($result['principal']).' تومان به کیف پول کاربر واریز شد.'."\n"
                .'🧾 سفارش: '.$result['order']->tracking_number, stream: 'resellers');
        }

        if ($result && isset($result['reseller'])) {
            $this->tellBuyer($result['order'], "✅ اعتبار نمایندگی شما شارژ شد.\n━━━━━━━━━━━━━━\n"
                .'💳 مبلغ: '.number_format($result['principal'])." تومان\n"
                .'💰 اعتبار فعلی: '.number_format((int) $result['reseller']->credit).' تومان');
            AdminNotifier::send($result['order']->tenant, '💳 شارژ اعتبار نمایندگی'."\n"
                .'🆔 نماینده: #'.$result['reseller']->id.' · '.number_format($result['principal']).' تومان'."\n"
                .'💰 اعتبار فعلی: '.number_format((int) $result['reseller']->credit).' تومان', stream: 'resellers');

            return;
        }

        if ($result) {
            $this->notifyWalletTopup($result['order'], $result['principal'], $result['cashback']);
            $this->notifyAdminsTopup($result['order'], $result['principal']);
            // The customer's half is inside that message — principal, cashback and new balance
            // together, which reads better than two notifications about one event.
            CashbackNotice::toAdmins($result['order'], (int) $result['cashback'], 'topup');

            // A hybrid checkout: this top-up existed only to cover one order's shortfall, and the
            // wallet now holds enough to pay it. Settling here rather than asking the customer to
            // come back and tap again is the entire point of the flow — see BuyScreen::hybrid.
            $this->settleHybrid($result['order']);
        }
    }

    /**
     * Pay the order a hybrid top-up was raised for, out of the wallet it has just credited.
     *
     * Wrapped so nothing here can undo the credit: the money is in the wallet either way, and a
     * customer whose settlement fails is a customer with a funded wallet and a pending order — one
     * tap from finishing, not out of pocket. Silence would be the bad outcome, so a failure tells
     * them what to do.
     */
    private function settleHybrid(Order $topup): void
    {
        $orderId = (int) ($topup->meta['then_pay_order'] ?? 0);
        if ($orderId <= 0) {
            return;
        }

        try {
            $order = Order::where('tenant_id', $topup->tenant_id)
                ->where('bot_user_id', $topup->bot_user_id)   // never settle somebody else's order
                ->whereKey($orderId)
                ->where('status', 'pending')
                ->first();

            if (! $order) {
                return; // cancelled, or already paid another way
            }

            // The same gate the buy screen applies before charging anything: in a reseller's bot a
            // sale the reseller cannot cover must not be provisioned, and this path charges without
            // going through that screen. The money stays in the wallet and the order stays pending.
            if ($order->tenant && $this->resellerSaleBlockForOrder($order->tenant, $order) !== null) {
                $this->notifyHybridShort($order->fresh(['tenant', 'botUser']));

                return;
            }

            // A renewal on a server the shop closed to renewals since the split began: refused at this
            // debit as it is at the invoice (BuyScreen::pay), and the money waits in the wallet.
            $renewed = $order->type === 'renew' ? Account::find((int) ($order->meta['account_id'] ?? 0)) : null;
            if ($renewed && ($closed = InvoiceScreen::panelRenewRefusal($renewed)) !== null) {
                $this->tellBuyer($order->fresh(['tenant', 'botUser']), "⚠️ مبلغ به کیف پول شما اضافه شد، اما تمدید انجام نشد.\n━━━━━━━━━━━━━━\n"
                    .$closed."\n\nپول شما در کیف پول محفوظ است.");

                return;
            }

            // The same for extra volume, days or users on a server switched off meanwhile.
            if (($closed = ServiceTopUpScreen::invoiceRefusal($order)) !== null) {
                $this->tellBuyer($order->fresh(['tenant', 'botUser']), "⚠️ مبلغ به کیف پول شما اضافه شد، اما خرید انجام نشد.\n━━━━━━━━━━━━━━\n"
                    .$closed."\n\nپول شما در کیف پول محفوظ است.");

                return;
            }

            // The discount's scope, re-asked as BuyScreen::pay asks it: this debit is the moment
            // money moves, and it happens here — hours after the hybrid tap, once a card transfer is
            // approved — not on the buy screen. A code the seller re-scoped (or whose plan was
            // deleted) in between comes off; the order then waits at its real price rather than being
            // charged it silently from a wallet the customer only topped up by the discounted gap.
            if (OrderPricing::dropOutOfScopeDiscount($order)) {
                $this->notifyHybridShort($order->fresh(['tenant', 'botUser']), discountDropped: true);

                return;
            }

            // Split so a THROW out of the debit is treated as «did not settle» rather than as
            // nothing at all. The old single try meant an exception here — a lock timeout on the
            // wallet row, a balance that moved under it — was reported and then silently swallowed:
            // the customer had paid, had a funded wallet and a pending order, and got no message of
            // any kind. That silence is exactly what the two notifications below exist to prevent.
            $settled = false;
            try {
                $settled = $this->settleFromWallet($order);
            } catch (Throwable $e) {
                report($e);
            }

            if ($settled) {
                // Past the debit, so a failure in the tail is no longer «not settled»: markPaid is
                // idempotent and the admins are alerted from inside it, and telling the customer
                // their combined payment completed is true either way.
                try {
                    $this->markPaid($order->fresh());
                } catch (Throwable $e) {
                    report($e);
                }
                $this->notifyHybridSettled($order->fresh(['tenant', 'botUser']));

                return;
            }

            // The wallet still does not cover it — the price moved between the two steps. The credit
            // stands; say so, and point at the invoice they can finish from.
            $this->notifyHybridShort($order->fresh(['tenant', 'botUser']));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Charge one pending order to its buyer's wallet, once.
     *
     * The same shape as the instant rail on the buy screen — a row lock, a refusal if the order
     * already carries a confirmed payment — because the hazard is the same: two callers (a tap and
     * this settlement, or two webhook deliveries) must not debit twice for one order.
     */
    public function settleFromWallet(Order $order): bool
    {
        $payment = DB::transaction(function () use ($order): ?Payment {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending'
                || $locked->payments()->where('status', 'confirmed')->exists()) {
                return null;
            }
            // A receipt or TXID for this same order is with a reviewer: debiting the wallet now would
            // pay the order twice and strand the transfer. Asked under the row lock so a receipt
            // filed between the caller's check and this debit cannot slip past.
            if ($locked->payments()->awaitingReview()->exists()) {
                return null;
            }

            $buyer = $locked->botUser()->lockForUpdate()->first();
            if (! $buyer || (int) $buyer->wallet_balance < (int) $locked->amount) {
                return null;
            }

            $payment = $locked->payments()->create([
                'tenant_id' => $locked->tenant_id,
                'rail' => 'wallet',
                'amount' => $locked->amount,
                'currency' => $locked->currency,
                'status' => 'pending',
            ]);
            // Debits the wallet and confirms the payment atomically.
            app(PaymentManager::class)->forRail('wallet')->createInvoice($payment);

            return $payment;
        });

        return $payment !== null && $payment->fresh()->status === 'confirmed';
    }

    /**
     * Claim a pending order that costs nothing, so the caller may deliver it with markPaid().
     *
     * The lock and the three refusals of BuyScreen::completeFree, moved here because the mini app's
     * checkout reaches the same zero (a code worth the whole invoice) and must settle it the same
     * way: no payment row — nothing was paid — open invoices retired so a card transfer matched later
     * cannot pay for it again, and a receipt already filed left to its review.
     *
     * @return bool|string true once claimed; false when it is not a free pending order (any more);
     *                     a sentence when a receipt for it is under review
     */
    public function claimFree(Order $order): bool|string
    {
        return DB::transaction(function () use ($order): bool|string {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending' || (int) $locked->amount > 0
                || $locked->payments()->where('status', 'confirmed')->exists()) {
                return false;
            }
            if ($locked->payments()->awaitingReview()->exists()) {
                return 'رسید پرداخت شما برای این سفارش در حال بررسی است؛ لطفاً منتظر نتیجهٔ بررسی بمانید.';
            }
            $locked->payments()->where('status', 'pending')->update(['status' => 'failed', 'expected_amount' => null]);

            return true;
        });
    }

    /** Both halves are in: tell the customer their service is on its way. */
    private function notifyHybridSettled(Order $order): void
    {
        $this->tellBuyer($order, "✅ پرداخت ترکیبی کامل شد.\n━━━━━━━━━━━━━━\n"
            .'🧾 مبلغ سفارش: '.number_format((int) $order->amount)." تومان\n"
            .'👛 موجودی کیف پول: '.number_format((int) ($order->botUser?->fresh()->wallet_balance ?? 0))." تومان\n\n"
            .'سرویس شما به‌زودی فعال و لینک اشتراک ارسال می‌شود.');
    }

    /** The credit landed but no longer covers the order — usually because the price changed. */
    private function notifyHybridShort(Order $order, bool $discountDropped = false): void
    {
        $this->tellBuyer($order, "⚠️ مبلغ به کیف پول شما اضافه شد، اما سفارش خودکار پرداخت نشد.\n━━━━━━━━━━━━━━\n"
            .($discountDropped ? "🎟 کد تخفیف این سفارش دیگر برای این محصول معتبر نیست و برداشته شد.\n" : '')
            .'🧾 مبلغ سفارش: '.number_format((int) $order->amount)." تومان\n"
            .'👛 موجودی کیف پول: '.number_format((int) ($order->botUser?->fresh()->wallet_balance ?? 0))." تومان\n\n"
            .'پول شما محفوظ است. از «📦 سرویس‌های من» سفارش را باز کنید و پرداخت را کامل کنید.');
    }

    /** One message to the buyer, on their shop's bot. Never allowed to break a settled payment. */
    private function tellBuyer(Order $order, string $text): void
    {
        $tenant = $order->tenant;
        $user = $order->botUser;
        if (! $tenant?->bot_token || ! $user?->telegram_id) {
            return;
        }

        try {
            BotFactory::make($tenant->bot_token, $tenant)->sendMessage(text: $text, chat_id: (int) $user->telegram_id);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Notification failure must never roll back or invalidate a financial transaction. */
    private function notifyWalletTopup(Order $order, int $principal, int $cashback): void
    {
        $tenant = $order->tenant;
        $user = $order->botUser;
        if (! $tenant?->bot_token || ! $user?->telegram_id) {
            return;
        }
        // A live bot only. «👛 اطلاع خودکار تغییرات کیف پول» is for movements the customer did not ask
        // about (Switches::NOTIFY_USER); this is the answer to a payment they made and are waiting on.
        // Silenced by that switch, a reviewed card top-up landed in the wallet with no word to the
        // customer, who kept asking whether it had gone through.
        if (! $tenant->switch('bot', true)) {
            return;
        }

        $text = "✅ کیف پول شما شارژ شد.\n━━━━━━━━━━━━━━\n"
            .'💳 مبلغ پرداختی: '.number_format($principal)." تومان\n";
        if ($cashback > 0) {
            $text .= '🎁 کش‌بک: +'.number_format($cashback)." تومان\n";
        }
        $text .= '👛 موجودی جدید: '.number_format((int) $user->fresh()->wallet_balance).' تومان';

        // Every rail through the shop's send budget, and queued when it cannot go now. The card and
        // gateway rails used to make one direct send, so a 429 during a burst of approvals or a reset
        // connection dropped the only confirmation the customer gets.
        try {
            if (TelegramSender::toTenantChat($tenant, (int) $user->telegram_id,
                fn ($bot) => $bot->sendMessage(text: $text, chat_id: (int) $user->telegram_id)) === 'failed') {
                SendCustomerNoticeJob::dispatch($user->id, $text);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * «👛 شارژ کیف پول» in the sales topic, like every sale. A top-up was the one payment that told
     * the shop nothing once approved — a reviewer approved one, watched «🛒 فروش‌ها» for the usual
     * message and thought the approval had gone nowhere. Gated by the same `notify_admin_sales`.
     */
    private function notifyAdminsTopup(Order $order, int $principal): void
    {
        $tenant = $order->tenant;
        if (! $tenant?->bot_token || ! $tenant->switch('notify_admin_sales', true)) {
            return;
        }
        // A hybrid checkout's top-up only covers an order's shortfall; that order's own sale message
        // follows at once, and two messages for one purchase read as two purchases.
        if ((int) ($order->meta['then_pay_order'] ?? 0) > 0) {
            return;
        }
        $u = $order->botUser;
        $who = trim(($u->first_name ?? '').' '.($u->last_name ?? '')) ?: 'کاربر';
        $payment = $order->settlingPayment();

        AdminNotifier::sendHtml($tenant, "👛 <b>شارژ کیف پول</b>\n━━━━━━━━━━━━━━\n"
            .'👤 '.e($who).($u?->username ? ' (@'.e($u->username).')' : '')."\n"
            .'💰 مبلغ: '.number_format($principal).' تومان · '.e(Payment::railLabel($payment?->rail))."\n"
            .'👛 موجودی جدید: '.number_format((int) ($u?->fresh()?->wallet_balance ?? 0))." تومان\n"
            .'🏷 کد پیگیری: <code>'.e((string) $order->tracking_number).'</code>',
            new InlineKeyboardMarkup()->addRow(NoticeAction::button('👤 مشتری', 'auser:'.(int) $order->bot_user_id)),
            'sales');
    }

    /** Credit a % of the purchase back to the buyer's wallet, if the tenant enables it. */
    private function creditCashback(Order $order): void
    {
        if (($order->meta['trial'] ?? false) || ($order->meta['cashback_credited'] ?? false)) {
            return;
        }

        // A rule already paid for this order, so the flat percentage must not pay again. The two are
        // separate systems — this one reads `branding['cashback_percent']`, which no screen has ever
        // written — and before rules covered purchases they could never both fire. Now they can.
        if (PaymentCashbackRedemption::where('order_id', $order->id)->exists()) {
            return;
        }

        $percent = (float) ($order->tenant?->branding['cashback_percent'] ?? 0);
        $amount = (int) round((int) $order->amount * $percent / 100);
        $user = $order->botUser;

        if ($percent <= 0 || $amount <= 0 || ! $user) {
            return;
        }

        // Credit and flag together, so a crash between them cannot pay the cashback twice. The
        // AMOUNT is stamped beside the flag, because reversing this on a refund needs the figure
        // that was actually paid — recomputing it from `cashback_percent` at refund time reads a
        // setting the seller may have changed since, and claws back the wrong number.
        DB::transaction(function () use ($user, $amount, $order) {
            app(WalletService::class)->credit($user, $amount, 'cashback', 'Cashback '.$order->tracking_number, $order);
            // Key-level, not `array_merge($order->meta, …)`: this is the last step of markPaid(),
            // and `$order` still holds the meta read before chargeResellerCredit() stamped
            // reseller_charged on its own locked copy. Writing the whole column back erased that
            // flag, so a refund skipped the reversal and the recovery sweep billed the reseller again.
            $order->stampMeta([
                'cashback_credited' => true,
                'cashback_amount' => $amount,
            ]);
        });

        // After the commit, and through the same pair as the rule engine: whichever system paid, the
        // customer and the shop hear the same thing.
        CashbackNotice::toCustomer($order, $amount);
        CashbackNotice::toAdmins($order, $amount, 'purchase');
    }

    /**
     * When a sale happens inside a reseller's white-label sub-bot, the reseller owes the
     * parent seller the reseller-cost of the plan — debit it from their prepaid credit
     * (idempotent). The reseller keeps the retail-minus-cost margin. Trials are free.
     * Credit may go negative; the parent is alerted so they can settle or suspend.
     *
     * Only a SALE bills the reseller. A `migrate` order carries the account's plan_id purely so
     * provisioning knows what to rebuild — charging it would bill a full plan again for a node
     * change that is normally free, and (since a free change skips the point-of-sale guard) could
     * push the reseller past their floor and auto-suspend their shop.
     *
     * A sale with no plan behind it bills too — a «سرویس دلخواه» build and extra volume / days /
     * users ({@see addOnSale()}). Those used to be exempt «by having no plan_id», which is how the
     * parent's panel handed out every gigabyte a sub-bot sold that way while the reseller kept the
     * whole retail price.
     */
    private function chargeResellerCredit(Order $order): void
    {
        $tenant = $order->tenant;

        if (! $tenant || $tenant->type !== 'reseller' || ($order->meta['trial'] ?? false)) {
            return;
        }
        // A gift code's hand-out is a free order, written `paid`
        // without ever passing through markPaid(). It still reaches here: the stuck-order sweep
        // calls markPaid() on a paid order that has no service yet, and its «already paid» branch
        // retries this charge — which billed the reseller wholesale for a code the parent handed out.
        if ((int) ($order->meta['gift_code_id'] ?? 0) > 0) {
            return;
        }
        $addOn = self::addOnSale($order);
        if ($addOn === null && ! in_array($order->type, self::BILLABLE_TYPES, true)) {
            return;
        }
        if ($order->meta['reseller_charged'] ?? false) {
            return;
        }
        // Settled by the reseller's own exemption (ExemptCheckout). Asked here and not only on the
        // exempt path, because markPaid() retries this charge on an already-paid order — the stuck-
        // order sweep does exactly that — and it would otherwise bill the wholesale cost anyway.
        if ($order->meta['exempt_free'] ?? false) {
            return;
        }

        $plan = $order->plan;
        $reseller = Reseller::owning($tenant);
        if ((! $plan && $addOn === null) || ! $reseller) {
            return;
        }

        if ($plan) {
            // Priced on the LOCATION the customer actually bought, not on the bare plan. A location
            // carries a `price_delta` — the surcharge that makes a scarce node dearer — and the retail
            // price the customer paid included it while the wholesale cost billed to the reseller did
            // not. Every sale on a dearer node therefore quietly cost the parent seller the difference,
            // and the more the seller charged for that node the more it cost them.
            $location = ($id = (int) ($order->meta['location_id'] ?? 0)) > 0 ? Location::find($id) : null;

            // Wholesale even if the shop is no longer trading. isTrading() is a GATE on new sales,
            // not a price formula: a card invoice opened while they were trading and approved after
            // a suspend used to re-price at retail and overcharge the reseller by (retail − wholesale).
            $cost = $this->resellerCost($order, $plan, $location, $reseller, requireTrading: false);
        } else {
            $cost = $this->addOnCost($order, $reseller, requireTrading: false);
        }
        if ($cost <= 0) {
            return;
        }

        $stamped = DB::transaction(function () use ($reseller, $cost, $order): ?array {
            // Same lock-then-recheck as reverseResellerCharge. RecoverStuckOrders now retries this
            // after the pending→paid CAS, so two overlapping recoveries (or a recover racing the
            // original markPaid) both used to see reseller_charged false and debit twice.
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $lockedOrder || ($lockedOrder->meta['reseller_charged'] ?? false)) {
                return null;
            }

            $locked = Reseller::whereKey($reseller->id)->lockForUpdate()->first();
            // Guarded like the two reversal paths below and in refundToWallet(). This runs INSIDE
            // markPaid, after the order has already been flipped to `paid`, so a throw here does not
            // just skip the charge — it aborts provisioning, the referral, the discount record and
            // the cashback, leaving a charged customer with nothing.
            if (! $locked) {
                return null;
            }
            $locked->decrement('credit', $cost);
            $lockedOrder->update([
                'meta' => array_merge($lockedOrder->meta ?? [], ['reseller_charged' => true, 'reseller_cost' => $cost]),
            ]);

            $locked->refresh();
            ResellerTransaction::log($locked, -$cost, 'purchase', 'فروش در ربات نمایندگی — سفارش '.$lockedOrder->tracking_number, $lockedOrder);
            // Past the allowed floor (0 for N, -ceiling for N2) → suspend and alert, so no
            // further sales run up unbounded debt if the point-of-sale guard was bypassed.
            if ((int) $locked->credit < $locked->creditFloor()) {
                $locked->update(['status' => 'suspended']);
                // Every bot they run, not just the primary one.
                $locked->syncBotStatuses();
                $locked->botUser?->forceFill(['role' => 'customer'])->save();
                $this->alertResellerNegativeCredit($locked);
                // The reseller's own shop just stopped selling. Telling only the parent leaves
                // them staring at a dead bot with no idea why — say it, and say how to fix it.
                $this->tellResellerSuspended($locked);
            } elseif ((int) $locked->credit < 0) {
                $this->alertResellerNegativeCredit($locked);
                $this->tellResellerNegativeCredit($locked);
            }

            return $lockedOrder->meta;
        });

        // The flag went onto a separately-locked row; the caller's copy is what markPaid()'s later
        // steps hold, so it has to carry the flag too.
        if ($stamped !== null) {
            $order->setAttribute('meta', $stamped);
            $order->syncOriginalAttribute('meta');
        }
    }

    /**
     * Who should receive a credit-line refund for this order.
     *
     * A stock buy (`reseller_buy`) is paid by the reseller's own sub-bot user, who has no
     * `resellers` row — that row lives on the parent-tenant person. Looking only at
     * `$buyer->reseller` therefore refunded the wallet, which their shop cannot spend against
     * the floor. Prefer the order's `reseller_id`, then the tenant's reseller.
     */
    public function resellerForRefund(Order $order, ?BotUser $buyer = null): ?Reseller
    {
        if ($order->reseller_id) {
            $found = Reseller::find($order->reseller_id);
            if ($found) {
                return $found;
            }
        }

        return ($buyer ?? $order->botUser)?->reseller
            ?? Reseller::owning($order->tenant_id);
    }

    /**
     * POINT-OF-SALE guard for a sale inside a reseller's white-label sub-bot: may this shop
     * actually make this sale? Returns a customer-facing reason to refuse, or null to allow.
     *
     * Lives here, beside chargeResellerCredit(), because the two must agree exactly on WHICH
     * orders draw down credit — a guard that blocked more than the charge takes would refuse a
     * free node change, and one that blocked less lets a shop sell past its floor. Every surface
     * that can complete a sale has to call it: the bot's payment screen and the mini-app's
     * one-tap buy/renew both do. (The mini-app did not, so a lapsed or exhausted reseller could
     * still sell through the web app; chargeResellerCredit's after-the-fact suspend was the only
     * thing catching it, once the debt had already been run up.)
     *
     * @param  string  $type  the order type being sold ('new', 'renew', 'migrate', 'topup', …)
     * @param  Location|null  $location  the node being sold, whose `price_delta` is part of the cost
     */
    public function resellerSaleBlock(Tenant $tenant, ?Plan $plan, string $type, bool $isTrial = false, ?Location $location = null, ?Order $order = null): ?string
    {
        if ($tenant->type !== 'reseller') {
            return null;
        }

        $reseller = Reseller::owning($tenant);
        if (! $reseller) {
            return null; // not a settled reseller bot — nothing to guard
        }
        if (! $reseller->isTrading()) {
            return 'فروشگاه موقتاً غیرفعال است. لطفاً بعداً تلاش کنید.';
        }

        if (! $plan) {
            // A custom build or an add-on is priced off the order itself (addOnSale/addOnCost);
            // any other plan-less order — a wallet top-up, a free hand-out — draws down nothing.
            if ($order === null || self::addOnSale($order) === null) {
                return null;
            }
            $cost = $this->addOnCost($order, $reseller);
        } else {
            // Only SALES of a plan draw down reseller credit. Trials are free, and a node change
            // carries its plan_id for provisioning only.
            if ($isTrial || ! in_array($type, self::BILLABLE_TYPES, true)) {
                return null;
            }

            // The same figure chargeResellerCredit() will take, location surcharge included — the two
            // have to agree or the guard is checking affordability of a different sale than the one
            // about to be billed. `$order` is present whenever the caller holds one, which is every
            // path that can actually complete a sale; the order-less callers are pre-flight estimates
            // made before anything has been quoted.
            $cost = $this->resellerCost($order, $plan, $location, $reseller);
        }
        if (((int) $reseller->credit - $cost) < $reseller->creditFloor()) {
            return 'ظرفیت فروش این فروشگاه موقتاً تکمیل است. لطفاً بعداً تلاش کنید.';
        }

        return null;
    }

    /** The same guard for a screen that already holds a pending order. */
    public function resellerSaleBlockForOrder(Tenant $tenant, Order $order): ?string
    {
        return $this->resellerSaleBlock(
            $tenant,
            $order->plan,
            (string) $order->type,
            (bool) ($order->meta['trial'] ?? false),
            ($id = (int) ($order->meta['location_id'] ?? 0)) > 0 ? Location::find($id) : null,
            $order,
        );
    }

    /**
     * What this sale costs the reseller wholesale.
     *
     * ── Why a plan price is not always the answer ───────────────────────────────────────────
     *
     * For a VPN plan it is: `price_reseller`, or retail less the reseller's percent, plus the node
     * surcharge. The customer's own discount code does not reduce what the reseller owes, which is
     * deliberate — a discount the reseller chose to give comes out of the reseller's margin.
     */
    private function resellerCost(?Order $order, Plan $plan, ?Location $location, Reseller $reseller, bool $requireTrading = true): int
    {
        return $this->pricing->planPrice($plan, $location, $reseller, requireTrading: $requireTrading)
            + $this->extraUsersCost($order, $reseller);
    }

    /**
     * The «👥 تعداد کاربر» chosen on the invoice (UserCount), at the reseller's rate.
     *
     * Those users are part of THIS sale — the order is a `new` plan purchase and the parent's panel
     * builds the service with them — yet the cost above is the bare plan's, so a sub-bot customer's
     * extra users were money the reseller collected for capacity the parent gave away. Their list
     * price (`users_list`, at the owner's `price_per_user`) is discounted by the reseller's percent,
     * the same rate an un-priced plan is wholesaled at; a renewal carries no users_list and adds
     * nothing, exactly as it charges the customer nothing for them.
     */
    private function extraUsersCost(?Order $order, Reseller $reseller): int
    {
        $list = (int) ($order?->meta['users_list'] ?? 0);

        return $list > 0 ? $this->pricing->resellerRate($list, $reseller) : 0;
    }

    /**
     * A sale with no plan behind it that still hands out the parent's capacity — and which kind:
     * a «سرویس دلخواه» build (`custom`, CustomServiceScreen) or extra `gb` / `days` / `users` on a
     * service the customer already has (ServiceTopUpScreen). Null for every other plan-less order:
     * a wallet top-up, or a `new`/`renew` whose plan has since been deleted.
     *
     * Null too for the free hand-outs written in the same shapes — a trial extension, a referral's
     * volume or days, a bulk gift. They are created `paid` at 0, and the
     * stuck-order sweep's markPaid() reaches them all the same. What tells a sale apart is that the
     * invoice put a price on it: `base_amount` (the price before a discount code) or the amount.
     * A code that takes it to zero is still a sale — the reseller pays for it, as on a plan.
     */
    private static function addOnSale(Order $order): ?string
    {
        $meta = $order->meta ?? [];
        if ($order->plan_id !== null || ($meta['wallet_topup'] ?? false)
            || (int) ($meta['base_amount'] ?? $order->amount) <= 0) {
            return null;
        }

        return match (true) {
            $order->type === 'new' && (bool) ($meta['custom'] ?? false) => 'custom',
            $order->type !== 'topup' => null,
            (float) ($meta['add_gb'] ?? 0) > 0 => 'gb',
            (int) ($meta['add_days'] ?? 0) > 0 => 'days',
            (int) ($meta['add_users'] ?? 0) > 0 => 'users',
            default => null,
        };
    }

    /**
     * What an {@see addOnSale()} costs the reseller wholesale, on the PARENT's price list — the one
     * the sub-bot's customer was quoted (TopUpPrice, the custom build and UserCount all read
     * OfferCode::source).
     *
     * Volume follows the reseller's «💲 سطح قیمت» when they are on one: a level is a price per
     * gigabyte, however the gigabyte is sold. Everything else — days, users, and the volume of a
     * reseller with no level — is the retail price less their percent, the rate a plan without a
     * typed price is wholesaled at. Recomputed from the order the way resellerCost() reprices a plan,
     * and like it, never off `amount`: the customer's discount code is the reseller's own margin.
     */
    private function addOnCost(Order $order, Reseller $reseller, bool $requireTrading = true): int
    {
        $tenant = $order->tenant;
        $meta = $order->meta ?? [];
        $kind = self::addOnSale($order);

        if ($kind === 'custom') {
            $gb = round((float) ($meta['custom_gb'] ?? 0), 3);
            $days = (int) ($meta['custom_days'] ?? 0);
            $panel = (($id = (int) ($meta['location_id'] ?? 0)) > 0 ? Location::find($id) : null)?->panel;
            $source = OfferCode::source($tenant);
            $users = (int) ($meta['users_extra'] ?? 0) * UserCount::perUser($tenant);

            $build = $this->pricing->customWholesale($source, $reseller, $gb, $days, $users, $panel, $requireTrading);

            return $build;
        }

        // The service's own server prices its add-ons (TopUpPrice), as it did on the invoice.
        $account = ($id = (int) ($meta['account_id'] ?? 0)) > 0
            ? Account::acrossTenants()->where('tenant_id', $order->tenant_id)->find($id)
            : null;
        // A level's price for the volume, never above what the customer was quoted for it.
        $gbList = $kind === 'gb' ? TopUpPrice::gbTotal($tenant, (float) $meta['add_gb'], $account) : 0;

        return match ($kind) {
            'gb' => $this->pricing->levelGbPrice($reseller, (float) $meta['add_gb'], $gbList, $requireTrading)
                ?? $this->pricing->resellerRate($gbList, $reseller),
            'days' => $this->pricing->resellerRate(TopUpPrice::daysTotal($tenant, (int) $meta['add_days'], $account), $reseller),
            'users' => $this->pricing->resellerRate((int) $meta['add_users'] * (int) (OfferCode::source($tenant)->branding['price_per_user'] ?? 0), $reseller),
            default => 0,
        };
    }

    /**
     * Give back the reseller-credit a sub-tenant sale charged, when that sale is undone
     * (provisioning failed permanently, or an admin refunded it). Idempotent — the reversal is
     * stamped on the order — and a no-op for an order that was never charged to a reseller.
     */
    public function reverseResellerCharge(Order $order): void
    {
        $reseller = Reseller::owning($order->tenant);
        if (! $reseller) {
            return;
        }

        // Guard, credit and flag all inside one transaction, against a freshly LOCKED order.
        //
        // Testing the flag on the passed-in model first was a check-then-act race: two callers
        // holding the order as they each read it — a double-tapped refund button, or a retried job
        // racing an admin — both saw "not yet reversed" and both handed the cost back. Re-reading
        // under the lock means the loser waits for the winner to commit and then sees the flag.
        //
        // Writing the flag in the same transaction as the credit closes the other half: written
        // afterwards, a crash in between returned the money while still looking un-reversed.
        DB::transaction(function () use ($reseller, $order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked
                || ($locked->meta['reseller_charge_reversed'] ?? false)
                || ! ($locked->meta['reseller_charged'] ?? false)) {
                return;
            }

            $cost = (int) ($locked->meta['reseller_cost'] ?? 0);
            if ($cost <= 0) {
                return;
            }

            $lockedReseller = Reseller::whereKey($reseller->id)->lockForUpdate()->first();
            if (! $lockedReseller) {
                return;
            }

            $lockedReseller->increment('credit', $cost);
            ResellerTransaction::log($lockedReseller, $cost, 'refund', 'عودت هزینه سفارش '.$locked->tracking_number, $locked);
            $locked->update(['meta' => array_merge($locked->meta ?? [], ['reseller_charge_reversed' => true])]);
        });

        // Re-sync the caller's instance. The flag was written to a separately-loaded row, so the
        // model the caller is holding still has the old meta — and callers merge new keys into
        // `$order->meta` to write their own flags, which would overwrite this whole JSON column
        // with the stale copy and silently un-reverse the charge.
        $order->refresh();
    }

    /**
     * Tell the reseller their store was suspended for running past the allowed credit floor.
     * Sent through the PARENT bot: their own sub-bot has just been suspended, so a message from
     * it would be blocked by the master-switch gate.
     */
    private function tellResellerSuspended(Reseller $reseller): void
    {
        $this->dmReseller($reseller, "⛔️ فروشگاه شما موقتاً تعلیق شد\n━━━━━━━━━━━━━━\n"
            .'💳 اعتبار فعلی: '.number_format((int) $reseller->credit)." تومان\n"
            ."اعتبار شما از سقف مجاز عبور کرده، بنابراین ربات نمایندگی‌تان تا تسویه غیرفعال شده است.\n\n"
            .'برای شارژ اعتبار و فعال‌سازی مجدد، با فروشنده اصلی هماهنگ کنید.');
    }

    /** Heads-up to the reseller that their credit is now negative (still selling, but on debt). */
    private function tellResellerNegativeCredit(Reseller $reseller): void
    {
        $this->dmReseller($reseller, "⚠️ اعتبار نمایندگی شما منفی شد\n━━━━━━━━━━━━━━\n"
            .'💳 اعتبار فعلی: '.number_format((int) $reseller->credit)." تومان\n"
            .'برای جلوگیری از تعلیق فروشگاه، لطفاً اعتبار خود را شارژ کنید.');
    }

    /** DM a reseller from their parent seller's bot (best-effort). */
    private function dmReseller(Reseller $reseller, string $text): void
    {
        $parent = Tenant::find($reseller->parent_tenant_id);
        $chatId = $reseller->botUser?->telegram_id;
        if (! $parent?->bot_token || ! $chatId) {
            return;
        }

        try {
            BotFactory::make($parent->bot_token, $parent)->sendMessage(text: $text, chat_id: (int) $chatId);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Warn the parent-seller admins that a reseller's credit has gone negative. */
    private function alertResellerNegativeCredit(Reseller $reseller): void
    {
        $parent = Tenant::find($reseller->parent_tenant_id);
        if (! $parent?->bot_token) {
            return;
        }

        $text = "⚠️ اعتبار نماینده منفی شد\n━━━━━━━━━━━━━━\n"
            ."🆔 شناسهٔ نماینده: #{$reseller->id}\n"
            .'💳 اعتبار فعلی: '.number_format((int) $reseller->credit)." تومان\n\n"
            .'لطفاً وضعیت تسویه یا تعلیق نماینده را بررسی کنید.';

        // «بررسی کنید» — on the reseller's own page, where the credit, the settlement and the
        // suspend button all are. The alert named an id and stopped there.
        AdminNotifier::send($parent, $text, new InlineKeyboardMarkup()->addRow(
            NoticeAction::button('🤝 پروندهٔ نماینده', "adminres:{$reseller->id}"),
        ), 'resellers');
    }

    /** Count a discount use once, on payment (not when the code was merely applied). */
    private function recordDiscount(Order $order): void
    {
        if (! $order->discount_code) {
            return;
        }

        // Prefer the exact code id resolved & reserved at apply-time (applyDiscount stores it
        // in meta). This also disambiguates the case where a parent seller and a reseller
        // sub-tenant both define the same code string. Fall back to code lookup for orders
        // whose discount was set directly (e.g. admin/legacy paths) without a reservation.
        // Only a RESELLER sub-bot sells under its parent's codes.
        $sourceTenantId = $order->tenant?->type === 'reseller'
            ? ($order->tenant->parent_tenant_id ?? $order->tenant_id)
            : $order->tenant_id;
        $discount = ($order->meta['discount_id'] ?? null)
            ? DiscountCode::find($order->meta['discount_id'])
            : DiscountCode::whereIn('tenant_id', array_unique([$order->tenant_id, $sourceTenantId]))
                ->where('code', $order->discount_code)->liveFirst()->first();
        if (! $discount) {
            return;
        }

        $exists = DB::table('discount_code_redemptions')
            ->where('discount_code_id', $discount->id)->where('order_id', $order->id)->exists();
        if ($exists) {
            return;
        }

        try {
            DB::table('discount_code_redemptions')->insert([
                'discount_code_id' => $discount->id,
                'bot_user_id' => $order->bot_user_id,
                'order_id' => $order->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return; // another concurrent confirmation already recorded this redemption
        }

        $discount->increment('used_count');
    }

    /**
     * The welcome code has done its job — take it out of the customer's pocket.
     *
     * Only tidying: `max_uses = 1` means the code could not be used again in any case, and the
     * redemption row reserved when it landed on this invoice is now the redemption. What this
     * prevents is a pocket that never empties, which BuyScreen would go on trying to spend onto
     * every invoice the customer ever opens.
     *
     * Safe to run twice — markPaid()'s pending→paid CAS already means it runs once per order, and
     * emptying an empty pocket is a no-op.
     */
    private function settleReferralOffer(Order $order): void
    {
        $user = $order->botUser;
        $code = trim((string) $order->discount_code);

        if ($user && $code !== '' && ReferralGift::pocket($user) === $code) {
            ReferralGift::emptyPocket($user);
        }
    }

    /** Credit the referrer for an eligible paid purchase. */
    private function rewardReferrer(Order $order): void
    {
        $user = $order->botUser;
        $branding = $order->tenant?->branding ?? [];
        $recurring = ReferralRewards::paysRecurringPercent($branding);

        // A zero-Toman order (a 100% code) is not a purchase: throwaway accounts on a reusable code
        // would each pay the referrer.
        $eligibleType = $order->type === 'new' || ($recurring && $order->type === 'renew');
        if (! $eligibleType || ($order->meta['trial'] ?? false) || ! $user?->referrer_id || (int) $order->amount <= 0) {
            return;
        }

        // What the friend actually paid, not the list price: a 99% code paid the referrer the full-price
        // percentage for 1% of it, the same farm a 100% code was.
        $base = min((int) ($order->meta['base_amount'] ?? $order->amount), (int) $order->amount);

        // Minimum-purchase gate: a first purchase below the threshold earns no commission
        // (stops a referrer farming rewards off tiny/cheap orders).
        $minPurchase = (int) ($branding['referral_min_purchase'] ?? 0);
        if ($minPurchase > 0 && $base < $minPurchase) {
            return;
        }

        $pct = (int) ($branding['referral_percent'] ?? 0);
        $reward = $pct > 0
            ? (int) round($base * $pct / 100)
            : (int) ($branding['referral_reward'] ?? 20000);
        $referrer = BotUser::where('tenant_id', $order->tenant_id)->whereKeyNot($user->id)->find($user->referrer_id);
        $mode = (string) ($branding['referral_reward_mode'] ?? 'wallet');

        // The cash figure is the FALLBACK under the three delivered modes, not a gate on them.
        //
        // It used to be checked here, ahead of everything: a shop paying in free services — which
        // has no reason to keep a Toman figure, and zeroes it — had its whole referral programme
        // silently switched off by that zero. The mode it had actually configured was never
        // reached, and nothing said so on any screen.
        if (! $referrer || ($mode === 'wallet' && $reward <= 0)) {
            return;
        }

        if ($recurring) {
            $this->creditRecurringReferral($order, $user, $referrer, $reward);

            return;
        }

        // Pay the referrer exactly ONCE per referred user, ever. A one-time flag on the referred
        // user, claimed atomically under a row lock, means a refund-then-rebuy — or a concurrent
        // double markPaid — cannot farm the commission again. (The old check only looked at
        // paid/active orders, so refunding the first order re-opened the reward.)
        $claimed = DB::transaction(function () use ($user) {
            $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
            if (! $locked || ($locked->meta['referral_rewarded'] ?? false)) {
                return false;
            }
            $locked->forceFill(['meta' => array_merge($locked->meta ?? [], ['referral_rewarded' => true])])->save();
            // The caller's copy is `$order->botUser`, which later steps of markPaid() still hold.
            $user->forceFill(['meta' => $locked->meta])->syncOriginalAttribute('meta');

            return true;
        });

        if ($claimed) {
            // Four ways a shop can pay a referral: wallet cash, free days, extra volume, or a whole
            // free service. Everything but cash needs something to exist first — a live account to
            // extend, a plan to hand out — so each returns false when it cannot be delivered and the
            // cash payment below is the floor. A reward the shop promised must never be silently
            // dropped because the referrer happened to have no active service that day.
            $paid = match ($mode) {
                'days' => $this->grantFreeDays($referrer, (int) ($branding['referral_reward_days'] ?? 0), $order),
                'volume' => $this->grantFreeVolume($referrer, (int) ($branding['referral_reward_gb'] ?? 0), $order),
                'config' => $this->grantFreeService($referrer, (int) ($branding['referral_reward_plan_id'] ?? 0), $order),
                default => false,
            };

            if ($paid) {
                return;
            }

            if ($reward > 0) {
                DB::transaction(function () use ($referrer, $reward, $order): void {
                    app(WalletService::class)->credit($referrer, $reward, 'commission', 'Referral '.$order->tracking_number, $order);
                    // So a refund of this very purchase can take it back (SaleReversal).
                    $order->stampMeta(['first_referral' => ['referrer' => $referrer->id, 'amount' => $reward]]);
                });

                return;
            }

            // Nothing was delivered and there is no cash floor to fall back on — the shop's reward
            // is misconfigured (a gift plan that has gone, a referrer with no live service to
            // extend, and a zeroed Toman figure behind both).
            //
            // The claim is handed back, because the flag exists to stop a referrer being paid
            // TWICE and nobody has been paid once. Leaving it burnt is the one outcome that cannot
            // be recovered from afterwards: the seller fixes their settings and the reward they
            // owed is still gone. And the shop is told, because a referral programme that quietly
            // pays nothing looks identical to one nobody is using.
            $this->releaseReferralClaim($user);
            $this->alertUnpaidReferral($order, $referrer, $mode);
        }
    }

    private function creditRecurringReferral(Order $order, BotUser $user, BotUser $referrer, int $reward): void
    {
        DB::transaction(function () use ($order, $user, $referrer, $reward): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($locked->status, Order::PAID_STATES, true) || isset($locked->meta['recurring_referral'])) {
                return;
            }

            $buyer = BotUser::where('tenant_id', $order->tenant_id)->lockForUpdate()->findOrFail($user->id);
            app(WalletService::class)->credit($referrer, $reward, 'commission', 'Referral '.$order->tracking_number, $locked);
            $locked->stampMeta(['recurring_referral' => ['referrer' => $referrer->id, 'amount' => $reward]]);

            // Switching back to first-purchase rewards must not treat an already rewarded buyer as new.
            $buyer->forceFill(['meta' => array_merge($buyer->meta ?? [], ['referral_rewarded' => true])])->save();
            $user->forceFill(['meta' => $buyer->meta])->syncOriginalAttribute('meta');
        }, attempts: 3);
    }

    /** Hand the one-time claim back, so a reward nobody could be paid is not lost for good. */
    private function releaseReferralClaim(BotUser $user): void
    {
        try {
            DB::transaction(function () use ($user) {
                $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
                if (! $locked) {
                    return;
                }
                $meta = $locked->meta ?? [];
                unset($meta['referral_rewarded']);
                $locked->forceFill(['meta' => $meta])->save();
                $user->forceFill(['meta' => $locked->meta])->syncOriginalAttribute('meta');
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** «پاداش معرفی پرداخت نشد» — with the reason, because the fix is a setting only the seller can change. */
    private function alertUnpaidReferral(Order $order, BotUser $referrer, string $mode): void
    {
        try {
            $tenant = $order->tenant;
            if (! $tenant) {
                return;
            }

            $why = match ($mode) {
                'config' => 'پلن هدیهٔ تعیین‌شده قابل تحویل نیست (حذف شده، غیرفعال است، یا هیچ سروری برای ساختش نمانده).',
                'days' => 'این معرف هیچ سرویس فعالی ندارد که روزِ هدیه روی آن اضافه شود.',
                'volume' => 'این معرف هیچ سرویس فعالی ندارد که حجمِ هدیه روی آن اضافه شود.',
                default => 'حالت پاداش معرفی معتبر نیست.',
            };

            AdminNotifier::send($tenant, Ui::screen(
                '⚠️ پاداش معرفی پرداخت نشد',
                Ui::field('👤', 'معرف', (string) ($referrer->first_name ?? $referrer->telegram_id)),
                Ui::field('🧾', 'سفارش', (string) ($order->tracking_number ?? $order->id)),
                '',
                $why,
                'مبلغ نقدی جایگزین هم صفر است، پس چیزی پرداخت نشد. تا اصلاح تنظیمات، این اتفاق برای هر معرفی تکرار می‌شود.',
            ), new InlineKeyboardMarkup()->addRow(
                NoticeAction::button('🎁 پاداش معرف', 'admin:refreward'),
            ), stream: 'ops');
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Reward a referrer with extra traffic on their live service (`referral_reward_mode=volume`).
     *
     * The same shape as free days, and the same fallback: no live account, no volume to add. An
     * UNLIMITED account is deliberately not treated as a failure — ProvisioningService::addTraffic
     * leaves an unlimited cap alone, so the order is a no-op there, and paying cash instead would
     * hand a different reward to whoever happens to be on an unlimited plan.
     */
    private function grantFreeVolume(BotUser $referrer, int $gb, Order $order): bool
    {
        if ($gb <= 0 || ! ($account = $this->liveAccountOf($referrer))) {
            return false;
        }

        // Zero-cost, already-paid add-volume order — ProvisionAccountJob routes on meta.add_gb.
        $reward = Order::create([
            'tenant_id' => $referrer->tenant_id,
            'bot_user_id' => $referrer->id,
            'plan_id' => null,
            'type' => 'topup',
            'status' => 'paid',
            'amount' => 0,
            'currency' => $order->tenant?->currency ?? 'IRT',
            'meta' => ['account_id' => $account->id, 'add_gb' => $gb, 'referral_volume' => true],
        ]);
        ProvisionAccountJob::dispatch($reward->id);

        return true;
    }

    /**
     * Reward a referrer with a whole free service (`referral_reward_mode=config`).
     *
     * The plan is the seller's choice and has to still be sellable: a reward pointing at a deleted or
     * switched-off plan would fail in the provisioning job, AFTER the one-time claim flag was set —
     * so the referrer would have been paid nothing and could never be paid again. Checking here is
     * what makes the cash fallback reachable.
     *
     * No location is chosen: `LocationSelector` picks one the same way it does for a purchase, which
     * is also the only way this keeps working when the seller's panels change.
     */
    private function grantFreeService(BotUser $referrer, int $planId, Order $order): bool
    {
        if ($planId <= 0) {
            return false;
        }

        $plan = Plan::where('tenant_id', $referrer->tenant_id)
            ->where('is_active', true)
            ->whereKey($planId)
            ->first();

        if (! $plan) {
            return false;
        }

        // …and «sellable» has to mean deliverable TO THIS PERSON, not merely switched on.
        //
        // A reward plan whose only server is reseller-only, or is kept out of the shop on purpose,
        // passes every check above and then dies in the job with «no location to provision on» —
        // after the one-time claim flag is spent. The referrer is paid nothing and can never be
        // paid again, which is the exact failure the paragraph above exists to prevent; it just
        // asked a narrower question than the provisioner does.
        //
        // The question asked here is the GIVEAWAY one. This is the shop handing out its own stock,
        // so «نمایش در فروشگاه» does not apply — a seller may keep a panel out of the catalogue and
        // still give services away on it, and reported doing exactly that. Audience, capacity, a
        // dead panel and a reseller's hidden list all still refuse.
        $node = app(LocationSelector::class)
            ->candidates($plan, null, $referrer->tenant, $referrer, ServiceTargets::CHOSEN)
            ->first();

        if (! $node) {
            return false;
        }

        $reward = Order::create([
            'tenant_id' => $referrer->tenant_id,
            'bot_user_id' => $referrer->id,
            'plan_id' => $plan->id,
            'type' => 'new',
            'status' => 'paid',
            'amount' => 0,
            'currency' => $order->tenant?->currency ?? 'IRT',
            // NOT flagged as a trial: a trial is deleted by the burnt-trial cleanup cron, and this is
            // a service the referrer earned.
            //
            // The node is NAMED, and that is load-bearing rather than tidy: ProvisioningService
            // relaxes «نمایش در فروشگاه» only for the node an order already carries. Leaving it out
            // sent the reward back through the strict sale gate and failed every giveaway on a
            // panel the shop had taken out of its catalogue.
            'meta' => ['referral_config' => true, 'location_id' => $node->id],
        ]);
        ProvisionAccountJob::dispatch($reward->id);

        return true;
    }

    /** The referrer's longest-lived active service, or null — shared by the days and volume modes. */
    private function liveAccountOf(BotUser $referrer): ?Account
    {
        return Account::where('tenant_id', $referrer->tenant_id)
            ->where('bot_user_id', $referrer->id)
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('expires_at')
            ->first();
    }

    /**
     * Reward a referrer with free days on their current live service (referral_reward_mode=days).
     * Returns false when they have no live account to extend, so the caller can fall back to cash.
     */
    private function grantFreeDays(BotUser $referrer, int $days, Order $order): bool
    {
        if ($days <= 0 || ! ($account = $this->liveAccountOf($referrer))) {
            return false;
        }

        // Zero-cost, already-paid add-time order — ProvisionAccountJob routes on meta.add_days.
        $reward = Order::create([
            'tenant_id' => $referrer->tenant_id,
            'bot_user_id' => $referrer->id,
            'plan_id' => null,
            'type' => 'topup',
            'status' => 'paid',
            'amount' => 0,
            'currency' => $order->tenant?->currency ?? 'IRT',
            'meta' => ['account_id' => $account->id, 'add_days' => $days, 'referral_days' => true],
        ]);
        ProvisionAccountJob::dispatch($reward->id);

        return true;
    }

    /**
     * When the reward mode is free-days, the referred buyer also gets bonus days on their first
     * real purchase — the acquisition half of the incentive. Sets order meta so provision() extends
     * the new account by the bonus; flagged once per buyer so a refund-rebuy can't farm it.
     */
    private function maybeAddBuyerReferralBonus(Order $order): void
    {
        $user = $order->botUser;

        if ($order->type !== 'new' || ($order->meta['trial'] ?? false) || ! $user?->referrer_id) {
            return;
        }
        $branding = $order->tenant?->branding ?? [];
        if (($branding['referral_reward_mode'] ?? 'wallet') !== 'days') {
            return;
        }
        // Not on a service whose length is the panel's plan — and the once-only welcome stays unspent for the next one.
        if (FixedTerms::bonusDaysBlocked($order)) {
            return;
        }

        $days = (int) ($branding['referral_reward_days'] ?? 0);
        if ($days <= 0) {
            return;
        }

        // Claimed on a freshly locked row, like referral_rewarded: the cached relation is a copy
        // read before this sale began, and writing its whole meta back erased whatever was stamped
        // since. Same reason the order side is a key-level stamp — `$order->meta` predates the
        // reseller_charged flag chargeResellerCredit() just wrote on its own locked copy.
        $claimed = DB::transaction(function () use ($user): ?array {
            $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
            if (! $locked || ($locked->meta['referral_buyer_bonus'] ?? false)) {
                return null;
            }
            $locked->forceFill(['meta' => array_merge($locked->meta ?? [], ['referral_buyer_bonus' => true])])->save();

            return $locked->meta;
        });
        if ($claimed === null) {
            return;
        }

        $user->forceFill(['meta' => $claimed])->syncOriginalAttribute('meta');

        // ADDED to what the invoice already carries, never written over it: any day add-on rides
        // `bonus_days` too, and stamping the welcome days on their own replaced the days the customer
        // had just paid for. Read off the ROW, for the same
        // reason the stamp is key-level — `$order->meta` is the copy loaded before this sale began.
        // The welcome's share is also kept on its own key, so a refund can tell the gift it has to
        // hand back from an add-on it must not (SaleReversal::releaseBuyerReferralBonus).
        $carried = (int) ((Order::whereKey($order->id)->first()?->meta ?? $order->meta ?? [])['bonus_days'] ?? 0);
        $order->stampMeta(['bonus_days' => $carried + $days, 'referral_bonus_days' => $days]);
    }

    /**
     * An order was paid but its fulfilment threw. The customer has
     * already been charged, so tell them support will follow up and alert admins with the order id
     * for a manual re-issue or refund — never leave a paid order silently unfulfilled.
     */
    private function alertFulfilmentFailure(Order $order, string $kind, ?Throwable $error = null): void
    {
        $tenant = $order->tenant;
        if (! $tenant?->bot_token) {
            return;
        }
        try {
            $bot = BotFactory::make($tenant->bot_token, $tenant);
            if ($order->botUser?->telegram_id) {
                $bot->sendMessage(
                    text: "⚠️ پرداخت شما دریافت شد، اما در تکمیل سفارش مشکلی پیش آمد.\n"
                        .'پشتیبانی به‌زودی پیگیری می‌کند و سرویس/هدیه شما را فعال یا مبلغ را عودت می‌دهد.',
                    chat_id: (int) $order->botUser->telegram_id,
                    // «پشتیبانی پیگیری می‌کند» is a promise the customer cannot check on, and this
                    // is the message they will re-read at midnight. The door to support belongs on
                    // it — a person whose money is gone should not have to go looking for the menu.
                    reply_markup: new InlineKeyboardMarkup()->addRow(
                        NoticeAction::button('🆘 پشتیبانی', 'menu:support'),
                        NoticeAction::button('🧾 سفارش‌های من', 'menu:orders'),
                    ),
                );
            }
            $alert = "⚠️ خطا در تکمیل سفارش ({$kind})\n━━━━━━━━━━━━━━\n"
                ."کاربر پرداخت کرده اما سرویس ساخته نشد — نیاز به بررسی/عودت.\n"
                ."🏷 کد پیگیری: {$order->tracking_number}\n"
                .'🆔 کاربر: '.($order->botUser?->telegram_id ?? '—')."\n"
                .'💰 مبلغ: '.number_format((int) $order->amount).' تومان';
            if ($error) {
                // Exact cause, so the admin (and dev) don't have to guess — e.g. a missing migration.
                $alert .= "\n🐞 خطا: ".mb_substr($error->getMessage(), 0, 300);
            }
            // Let the admin act straight from the alert: refund to wallet, or retry after fixing the cause.
            $kb = new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('💸 عودت به کیف پول', callback_data: "ffrefund:{$order->id}"),
                new InlineKeyboardButton('🔄 تلاش مجدد', callback_data: "ffretry:{$order->id}"),
            );
            // The tracking number is what they will paste into a search or a support reply.
            CopyButton::addTo($kb, CopyButton::for('📋 کپی کد پیگیری', $order->tracking_number));
            AdminNotifier::send($tenant, $alert, $kb, 'ops');
        } catch (Throwable $e) {
            report($e);
        }
    }
}
