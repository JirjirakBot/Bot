<?php

namespace App\Services;

use App\Accounting\RailSurcharge;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentCashbackRedemption;
use App\Payments\Data\PaymentResult;
use App\Support\AdminNotifier;
use App\Support\CardInvoiceMessage;
use App\Support\ChannelModeration;
use App\Support\NoticeAction;
use App\Support\OfflineCrypto;
use App\Support\OrderPromise;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class PaymentReviewService
{
    /** Payload key: provider payment id → Toman of an underpaid crypto payment already credited to the wallet. */
    public const UNDERPAID_CREDITS = 'underpaid_to_wallet';

    /**
     * Preset reasons keep moderation fast and ensure the customer always receives a useful,
     * consistent explanation. `fraud` marks reasons that should offer one-tap blocking.
     *
     * @var array<string, array{admin: string, customer: string, fraud: bool}>
     */
    public const REASONS = [
        'fake' => [
            'admin' => 'رسید جعلی یا دستکاری‌شده',
            'customer' => 'رسید ارسال‌شده معتبر تشخیص داده نشد یا نشانه‌های ویرایش و دستکاری دارد.',
            'fraud' => true,
        ],
        'duplicate' => [
            'admin' => 'رسید تکراری یا قبلاً استفاده‌شده',
            'customer' => 'این رسید قبلاً برای پرداخت دیگری ثبت یا استفاده شده است.',
            'fraud' => true,
        ],
        'not_found' => [
            'admin' => 'تراکنش در حساب مقصد یافت نشد',
            'customer' => 'واریزی متناظر با این رسید در حساب مقصد پیدا نشد.',
            'fraud' => false,
        ],
        'amount' => [
            'admin' => 'مبلغ واریزی اشتباه یا ناقص است',
            'customer' => 'مبلغ درج‌شده در رسید با مبلغ سفارش مطابقت ندارد یا کمتر از مبلغ سفارش است.',
            'fraud' => false,
        ],
        'destination' => [
            'admin' => 'واریز به کارت یا حساب دیگری انجام شده',
            'customer' => 'واریز به کارت یا حساب اعلام‌شده برای این سفارش انجام نشده است.',
            'fraud' => false,
        ],
        'unreadable' => [
            'admin' => 'تصویر رسید ناخوانا یا ناقص است',
            'customer' => 'تصویر رسید واضح نیست یا اطلاعات ضروری مانند مبلغ، تاریخ و شماره پیگیری دیده نمی‌شود.',
            'fraud' => false,
        ],
        'failed' => [
            'admin' => 'تراکنش ناموفق یا برگشت‌خورده است',
            'customer' => 'تراکنش بانکی ناموفق، لغوشده یا برگشت‌خورده ثبت شده است.',
            'fraud' => false,
        ],
        'mismatch' => [
            'admin' => 'اطلاعات رسید با سفارش مطابقت ندارد',
            'customer' => 'تاریخ، مبلغ، مقصد یا شماره پیگیری رسید با اطلاعات این سفارش مطابقت ندارد.',
            'fraud' => false,
        ],
        'old' => [
            'admin' => 'رسید قدیمی یا مربوط به سفارش دیگری است',
            'customer' => 'رسید مربوط به زمان یا سفارش دیگری است و برای این سفارش قابل قبول نیست.',
            'fraud' => false,
        ],
    ];

    /** @return array{admin: string, customer: string, fraud: bool} */
    public static function reason(string $code): array
    {
        return self::REASONS[$code] ?? throw new InvalidArgumentException('Unknown payment rejection reason.');
    }

    /**
     * Atomically confirm one pending payment and fulfil its order.
     *
     * Lifted out of BotHandlers::decide(), which owned this logic inline alongside the Telegram
     * chrome. Two reasons it has to live here: automatic approval needs exactly the same steps in
     * exactly the same order (claim → audit → fulfil), and the MANUAL path had no way to be tested
     * without driving a fake bot through a callback.
     *
     * `$source` records what decided — an admin tap or the payment rail whose
     * provider verified the money server-to-server (`gateway`, `customgw`, `crypto`, `nowpay`) —
     * because "who approved this?" is the first question asked about any payment that turns out to
     * be wrong. Online rails route through here for exactly that reason: they used to flip the
     * status inside their own verify() and call markPaid() straight from the callback controller,
     * which meant a gateway sale left no audit entry and told the buyer nothing, while the
     * identical card sale left both.
     *
     * The pending-state claim is what makes it idempotent: a double-tapped button, a re-delivered
     * callback and a matcher racing an admin all converge on one confirmation.
     *
     * @param  'manual'|'auto'|string  $source  'manual', 'auto', or the rail that verified it
     * @param  array<string, mixed>  $extraPayload  provider detail (reference id, raw response) to
     *                                              record with the confirmation, inside its claim
     * @param  \Closure|null  $unless  asked with the LOCKED payment; true = do not confirm (answer `guarded`)
     * @return array{processed: bool, payment: Payment, order: Order|null, topup: bool, cashback: int|null, order_settled?: bool, stale?: bool}
     */
    public function approve(Payment $payment, ?int $actorTelegramId, string $source = 'manual', array $extraPayload = [], ?\Closure $unless = null): array
    {
        $result = DB::transaction(function () use ($payment, $actorTelegramId, $source, $extraPayload, $unless): array {
            // The ORDER is locked too, and first — the order every wallet/hybrid path takes its locks
            // in. Locking only the payment let a card approval and a wallet/gateway payment on the
            // same order both confirm at the same instant.
            $order = $payment->order_id ? Order::whereKey($payment->order_id)->lockForUpdate()->first() : null;
            $locked = Payment::where('tenant_id', $payment->tenant_id)
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'pending') {
                return ['processed' => false, 'payment' => $locked, 'order' => $order, 'topup' => false, 'cashback' => null];
            }

            // The caller's last word, asked on the row it now holds locked: a decision that depends on what the payment
            // looks like at this very moment (the delayed auto-approver) must not act on a copy read a second ago.
            if ($unless !== null && $unless($locked->setRelation('order', $order))) {
                return ['processed' => false, 'payment' => $locked, 'order' => $order, 'topup' => false, 'cashback' => null, 'guarded' => true];
            }

            // Refused for good once: its money already went to the wallet, or another renewal took
            // its place. A sweep or a re-opened tab asking again must not build it on top.
            // A crypto payment that arrived short went to the wallet the same way, and stays there.
            if (($locked->payload['renewal_superseded'] ?? false) || ($locked->payload['paid_on_settled_order'] ?? false)
                || ! empty($locked->payload[self::UNDERPAID_CREDITS] ?? null)) {
                return ['processed' => false, 'payment' => $locked, 'order' => $order, 'topup' => false, 'cashback' => null, 'order_settled' => true];
            }

            // A late callback after cancel/refund used to confirm the payment anyway — money at
            // the gateway, order dead, no fulfilment and no auto-refund. Another payment already
            // confirmed on it is the same fact, even while its markPaid() has not run yet.
            $superseded = $order?->status === 'pending' && self::anotherRenewalPending($order);
            if ($order && ($order->status !== 'pending'
                || $order->payments()->where('status', 'confirmed')->whereKeyNot($locked->id)->exists()
                || $superseded)) {
                // Clears once the first renewal lands, so it is stamped: the caller credits this money now.
                if ($superseded) {
                    $locked->update(['payload' => array_merge($locked->payload ?? [], ['renewal_superseded' => now()->toIso8601String()])]);
                }

                // `order_settled` tells the caller WHY: this payment is still open and the order it was
                // raised for is not — money arriving for an order that no longer needs it, which is a
                // different fact from «somebody else already confirmed this payment».
                return ['processed' => false, 'payment' => $locked, 'order' => $order, 'topup' => false, 'cashback' => null, 'order_settled' => true];
            }

            // Opened for less than the order costs now (its total went up after the invoice was
            // drawn): confirming it would sell at the stale figure, so it is retired — unless a
            // reviewer holds its receipt or TXID — and the shop is told, below, outside the lock.
            if ($order && self::belowOrder($locked, $order)) {
                if (! $locked->receipt_path && ! $locked->txid) {
                    $locked->update(['status' => 'failed', 'expected_amount' => null]);
                }

                return ['processed' => false, 'payment' => $locked, 'order' => $order, 'topup' => false, 'cashback' => null, 'stale' => true];
            }

            $payload = array_merge($locked->payload ?? [], $extraPayload, [
                'approved_by' => $actorTelegramId,
                'approved_at' => now()->toIso8601String(),
                'approved_via' => $source,
            ]);

            $locked->update([
                'status' => 'confirmed',
                'confirmed_at' => now(),
                'payload' => $payload,
            ]);

            return [
                'processed' => true,
                'payment' => $locked->fresh(),
                'order' => $order,
                'topup' => (bool) ($order?->meta['wallet_topup'] ?? false),
                'cashback' => null,
            ];
        });

        if (! $result['processed']) {
            // An online rail's money is already captured and no reviewer will ever see it: it goes to
            // the wallet, as on a settled order. A receipt keeps its reviewer and gets the alert.
            if (($result['stale'] ?? false) && in_array($payment->rail, Payment::OPEN_INVOICE_RAILS, true)) {
                $this->paidOnSettledOrder($result['payment'], $result['order'], $payment->rail, stale: true);
            } elseif ($result['stale'] ?? false) {
                $this->paidAfterRetired($result['payment'], $result['order'], $source);
            }

            return $result;
        }

        AuditLog::record($payment->tenant_id, 'payment.approved', $actorTelegramId, $result['payment'], [
            'amount' => (int) $payment->amount,
            'rail' => $payment->rail,
            'via' => $source,
        ]);

        // Fulfilment runs AFTER the confirming transaction commits: markPaid dispatches provisioning
        // and moves wallet balances, and neither belongs inside the lock that claims the payment.
        if ($result['order']) {
            app(OrderService::class)->markPaid($result['order']);

            $result['cashback'] = PaymentCashbackRedemption::where('tenant_id', $payment->tenant_id)
                ->where('payment_id', $payment->id)
                ->value('reward_amount');
        }

        // TELLING THE CUSTOMER LIVES HERE, not in the admin handler that used to own it.
        //
        // It was in the handler, which meant only a human tap produced it: an automatically approved
        // buyer received their config out of nowhere, with nothing anywhere saying their payment had
        // been accepted. Config arriving unannounced reads as a glitch, and the customer has no way to
        // tell whether their money was seen.
        //
        // The handler's own comment claimed there was "no second implementation of confirm this payment
        // to drift out of step" — and this was the piece that had drifted. Approval and the message
        // announcing it are one action, so they belong in one place.
        $this->tellCustomer($result['payment'], $result['order'], $result['topup'], $result['cashback']);

        // The invoice still on their screen says «واریز کنید و سپس رسید را بفرستید»; redrawn as paid.
        if (in_array($payment->rail, ['card', OfflineCrypto::RAIL], true)) {
            CardInvoiceMessage::markPaid($result['payment'], $result['order']);
        }

        return $result;
    }

    /**
     * Act on what a provider answered about a payment: confirm it, or put the money where it belongs.
     *
     * The callback and the sweep for lost callbacks both come through here. They used to carry their own copies, and
     * the sweep's knew neither a short payment nor an excess one — money it found was left at the provider.
     *
     * Never throws: by now the money is real, and a failure in fulfilment must not answer a gateway with an error page.
     *
     * @return bool false when money arrived and could NOT be recorded — a webhook asks to be sent again then
     */
    public function settleVerdict(Payment $payment, PaymentResult $result, string $rail, array $extra = []): bool
    {
        if (! $result->isConfirmed() && ! $result->isUnderpaid()) {
            return true;
        }

        try {
            if ($result->isUnderpaid()) {
                // Sent LESS than the invoice: the money arrived, so it goes to the wallet and the order stays unpaid.
                $this->creditUnderpayment($payment, $rail, (string) $result->externalRef, (int) $result->paidAmount);
            } else {
                $decision = $this->approve($payment, null, $rail, $extra + array_filter([
                    'reference_id' => $result->externalRef,
                    'verified_amount' => $result->paidAmount,
                ], fn ($v) => $v !== null));

                // Not processed means someone already claimed it — normally a replayed callback, whose order is long
                // since paid. But it is also what a payment confirmed by an earlier attempt whose fulfilment never ran
                // looks like, so finish that here: markPaid() is idempotent. The order is read fresh — the relation
                // may have been cached by verify() before any of this ran.
                if (! $decision['processed']) {
                    $order = $payment->order()->first();
                    $fresh = $payment->fresh();
                    $claimed = $fresh?->status === 'confirmed';
                    if (! $claimed && ! empty($fresh?->payload[self::UNDERPAID_CREDITS] ?? null)) {
                        // Part of this invoice already went to the wallet as an underpayment. The rest follows it
                        // there, and only the difference is credited.
                        $this->creditUnderpayment($payment, $rail, (string) $result->externalRef, RailSurcharge::baseOf($payment) + (int) ($result->excess ?? 0));
                    } elseif ($order && $order->status === 'pending' && $claimed) {
                        app(OrderService::class)->markPaid($order);
                    } elseif ($order && ! $claimed) {
                        // The order was settled some other way (the wallet, a second tab, a card receipt) or refunded
                        // before this money arrived, or the invoice was RETIRED and paid anyway. The provider has the
                        // money and nothing will ever confirm this payment, so it goes to the customer's wallet.
                        $stale = ! ($decision['order_settled'] ?? false) && $order->status === 'pending';
                        $this->paidOnSettledOrder($payment, $order, $rail, $stale);
                    }
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $fresh = $payment->fresh();
        $recorded = ! $fresh || $fresh->status === 'confirmed'
            || ($fresh->payload['paid_on_settled_order'] ?? false)
            || ! empty($fresh->payload[self::UNDERPAID_CREDITS] ?? null);

        // Sent MORE than the invoice: the extra is the customer's, whether the invoice itself fulfilled the order or
        // went to the wallet above. Apart from the block above, so a failure in fulfilment does not cost them the extra.
        if ($fresh && $result->isConfirmed() && $result->excess
            && ($fresh->status === 'confirmed' || ($fresh->payload['paid_on_settled_order'] ?? false))) {
            try {
                $this->creditOverpayment($fresh, $rail, $result->excess);
            } catch (\Throwable $e) {
                report($e);
                $recorded = false;
            }
        }

        return $recorded;
    }

    /**
     * Was this payment opened for less than the order now costs? Compared in the order's own Toman:
     * the payment's base without the «کارمزد درگاه» (`amount` stays Toman on every rail; crypto and
     * Stars carry their unit in `foreign_amount`). A top-up is exempt — it credits what was paid.
     */
    public static function belowOrder(Payment $payment, Order $order): bool
    {
        return ! ($order->meta['wallet_topup'] ?? false) && RailSurcharge::baseOf($payment) < (int) $order->amount;
    }

    /**
     * A renewal whose service already has another one paid and not yet applied. The renew buttons
     * refuse a second one, but an invoice opened before the first was paid can still be paid: built,
     * it charged twice for a period a reset-mode renewal then started from the same «now».
     */
    public static function anotherRenewalPending(Order $order): bool
    {
        $accountId = (int) ($order->meta['account_id'] ?? 0);
        // A Stars-subscription charge is exempt: Telegram already took the stars, and the
        // subscription is that service's one renewal path (it switches wallet auto-renew off).
        if ($order->type !== 'renew' || $accountId === 0 || ($order->meta['stars_subscription'] ?? false)) {
            return false;
        }
        $pending = Account::acrossTenants()->where('tenant_id', $order->tenant_id)->find($accountId)?->pendingRenewal();

        return $pending !== null && $pending->id !== $order->id;
    }

    /**
     * The provider took money for an order that was already settled — it becomes wallet credit.
     *
     * The money is real (verify() captured it at the provider) and no order needs it, so the one
     * place it can honestly go is the customer's own wallet: they paid twice, and the second payment
     * is now theirs to spend. This used to stop at a notice to the shop saying the amount «روی هیچ
     * سفارشی اعمال نشد», which made every such payment a manual refund somebody had to remember.
     * `$stale`: the same money on an invoice the order outgrew (its total went up after it was drawn).
     *
     * The stamp and the credit are written in ONE locked transaction, so a replayed callback — and
     * gateways replay — finds the stamp and credits nothing. Always the buyer's wallet, never a
     * reseller's credit line: an rcredit buyer who paid a gateway paid with their own money, and
     * OrderService's top-up fallback makes the same choice for the same reason.
     */
    public function paidOnSettledOrder(Payment $payment, Order $order, string $rail, bool $stale = false): void
    {
        $credited = DB::transaction(function () use ($payment, $order, $stale): ?array {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || ($locked->payload['paid_on_settled_order'] ?? false)) {
                return null;   // a replayed callback: already handled
            }

            $buyer = $order->botUser()->lockForUpdate()->first();
            // What reached the SHOP: the «کارمزد درگاه» a customer paid on top went to the gateway,
            // not into anybody's balance — the same base fulfillWalletTopup credits a top-up with.
            $amount = RailSurcharge::baseOf($locked);
            $toWallet = $buyer && $amount > 0;

            $locked->update(['payload' => array_merge($locked->payload ?? [], array_filter([
                'paid_on_settled_order' => now()->toIso8601String(),
                'late_payment_credited' => $toWallet ? $amount : null,
            ], fn ($v) => $v !== null))]);

            $txn = $toWallet
                ? app(WalletService::class)->credit($buyer, $amount, 'late_payment', ($stale ? 'پرداخت روی فاکتور کنارگذاشته · ' : 'پرداخت روی سفارش تسویه‌شده · ').$order->tracking_number, $locked)
                : null;

            return ['payment' => $locked, 'buyer' => $buyer, 'amount' => $amount, 'balance' => $txn ? (int) $txn->balance_after : null];
        });

        if ($credited === null) {
            return;
        }

        ['payment' => $locked, 'buyer' => $buyer, 'amount' => $amount, 'balance' => $balance] = $credited;
        $toWallet = $balance !== null;

        AuditLog::record((int) $locked->tenant_id, 'payment.paid_on_settled_order', null, $locked, [
            'rail' => $rail, 'paid' => $amount, 'order_status' => (string) $order->status,
            'credited_to_wallet' => $toWallet, 'stale' => $stale,
        ]);

        $tenant = $locked->tenant;
        if (! $tenant) {
            return;
        }

        // A renewal refused because another of the same service is still queued: the order is not
        // settled, and «قبلاً تسویه شده بود» told the customer something untrue.
        $superseded = ! $stale && (bool) (Payment::find($payment->id)?->payload['renewal_superseded'] ?? false);

        // Outside the transaction: never a Telegram round-trip while holding the buyer's row.
        if ($toWallet && $buyer->telegram_id) {
            TelegramSender::toTenantChat($tenant, (int) $buyer->telegram_id, fn ($bot) => $bot->sendMessage(
                text: match (true) {
                    $stale => "💳 پرداخت شما دریافت شد، ولی مبلغ این فاکتور با مبلغ فعلی سفارش یکی نبود\n",
                    $superseded => "💳 پرداخت شما دریافت شد، ولی تمدید قبلی همین سرویس هنوز در حال انجام بود\n",
                    default => "💳 پرداخت شما دریافت شد، ولی این سفارش قبلاً تسویه شده بود\n",
                }
                ."━━━━━━━━━━━━━━\n"
                .'🏷 سفارش: '.($order->tracking_number ?: '#'.$order->id)."\n"
                .'💰 مبلغ: '.number_format($amount)." تومان\n\n"
                ."این مبلغ به کیف پول شما اضافه شد و می‌توانید با آن خرید یا تمدید کنید.\n"
                .'👛 موجودی جدید: '.number_format($balance).' تومان',
                chat_id: (int) $buyer->telegram_id,
                reply_markup: new InlineKeyboardMarkup()->addRow(
                    NoticeAction::button('👛 کیف پول', 'menu:wallet'),
                    NoticeAction::button('🛒 خرید', 'menu:buy'),
                ),
            ));
        }

        $why = match (true) {
            $stale => 'مشتری فاکتوری را پرداخت کرد که پس از تغییر مبلغ سفارش (مثلاً حذف کد تخفیف) باطل شده بود',
            $superseded => 'مشتری تمدیدی را پرداخت کرد در حالی که تمدید قبلیِ همین سرویس هنوز اعمال نشده بود',
            default => 'مشتری برای سفارشی پرداخت کرد که پیش‌تر از راه دیگری پرداخت (یا بازپرداخت) شده بود',
        };
        AdminNotifier::send($tenant, Ui::screen($stale ? '⚠️ پرداخت روی فاکتور کنارگذاشته' : '⚠️ پرداخت روی سفارشِ تسویه‌شده', ...array_values(array_filter([
            $toWallet
                ? $why.'؛ مبلغ به کیف پول مشتری واریز شد و به او اطلاع داده شد.'
                : $why.'؛ چون کاربر سفارش پیدا نشد، این مبلغ روی هیچ کیف پولی ننشست.',
            '',
            Ui::field('🧾', 'سفارش', '#'.$order->id.' · '.(string) $order->tracking_number),
            Ui::field('💳', 'مبلغ پرداخت‌شده', Ui::toman($amount)),
            Ui::field('🏦', 'روش', Payment::railLabel($rail, $rail)),
            $toWallet ? Ui::field('👛', 'موجودی جدید کیف پول مشتری', Ui::toman((int) $balance)) : null,
            '',
            $toWallet ? 'نیازی به اقدام نیست.' : 'مبلغ را از درگاه بازپرداخت کنید.',
        ], fn ($line) => $line !== null))), new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('👤 مشتری', callback_data: 'auser:'.(int) $order->bot_user_id),
        ), 'ops');
    }

    /**
     * A crypto invoice paid SHORT: the coins arrived, but less than the invoice asked for.
     *
     * The rail would not confirm it, so the money used to sit at the provider with nobody told —
     * the customer had paid and had nothing. It now goes to the customer's wallet (what reached the
     * shop, in proportion to the invoice's own price) and the order stays unpaid: the customer can
     * finish it from the wallet, or buy something else. The payment is stamped so it can never
     * fulfil the order afterwards, and a later notice about the same provider payment (the buyer
     * sending the rest) credits only the difference — replays credit nothing.
     *
     * @param  string  $providerRef  the provider's own payment id — one invoice can carry several
     * @param  int  $receivedToman  Toman worth of EVERYTHING received so far on that provider payment
     */
    public function creditUnderpayment(Payment $payment, string $rail, string $providerRef, int $receivedToman): void
    {
        $credited = DB::transaction(function () use ($payment, $providerRef, $receivedToman): ?array {
            // Order first, then payment — the order approve() takes its locks in.
            $order = $payment->order_id ? Order::whereKey($payment->order_id)->lockForUpdate()->first() : null;
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();
            // Any state but a fulfilled one: the order may have been paid from the wallet meanwhile,
            // which marks this payment failed — the crypto that still arrives is the customer's.
            if (! $locked || $locked->status === 'confirmed') {
                return null;
            }

            $credits = (array) ($locked->payload[self::UNDERPAID_CREDITS] ?? []);
            $already = (int) ($credits[$providerRef] ?? 0);
            $delta = $receivedToman - $already;
            if ($delta <= 0) {
                return null;   // a replayed notice: already credited
            }

            $buyer = $order?->botUser()->lockForUpdate()->first();
            $credits[$providerRef] = $receivedToman;
            $locked->update(['payload' => array_merge($locked->payload ?? [], [self::UNDERPAID_CREDITS => $credits])]);

            $txn = $buyer
                ? app(WalletService::class)->credit($buyer, $delta, 'late_payment', 'پرداخت ناقص ارز دیجیتال · '.($order->tracking_number ?: '#'.$order->id), $locked)
                : null;

            return ['payment' => $locked, 'order' => $order, 'buyer' => $buyer, 'delta' => $delta, 'balance' => $txn ? (int) $txn->balance_after : null];
        });

        if ($credited === null) {
            return;
        }

        ['payment' => $locked, 'order' => $order, 'buyer' => $buyer, 'delta' => $delta, 'balance' => $balance] = $credited;
        $toWallet = $balance !== null;
        $invoice = RailSurcharge::baseOf($locked);
        $orderLabel = $order ? ($order->tracking_number ?: '#'.$order->id) : '#'.$locked->id;

        AuditLog::record((int) $locked->tenant_id, 'payment.underpaid_to_wallet', null, $locked, [
            'rail' => $rail, 'provider_payment_id' => $providerRef, 'invoice' => $invoice,
            'received' => $receivedToman, 'credited' => $delta, 'credited_to_wallet' => $toWallet,
        ]);

        $tenant = $locked->tenant;
        if (! $tenant) {
            return;
        }

        // Outside the transaction: never a Telegram round-trip while holding the buyer's row.
        if ($toWallet && $buyer->telegram_id) {
            // A wallet charge paid short is still a charge, of what arrived. Any other order is not
            // paid by it: the customer buys again and pays from the balance.
            $explain = match (true) {
                $order && in_array($order->status, Order::PAID_STATES, true) => 'این سفارش پیش‌تر به روش دیگری پرداخت شده بود؛ این مبلغ هم به کیف پولتان اضافه شد.',
                $order && OrderPromise::isWalletTopUp($order) => 'همان مبلغی که رسید به کیف پولتان اضافه شد.',
                default => "پول شما از دست نرفته و در کیف پولتان است، ولی این سفارش پرداخت‌شده حساب نمی‌شود.\nبرای خرید، دوباره از «🛒 خرید» شروع کنید و با موجودی کیف پول پرداخت کنید.",
            };
            TelegramSender::toTenantChat($tenant, (int) $buyer->telegram_id, fn ($bot) => $bot->sendMessage(
                text: "💳 مبلغی که واریز کردید کمتر از مبلغ فاکتور بود\n"
                ."━━━━━━━━━━━━━━\n"
                .'🏷 سفارش: '.$orderLabel."\n"
                .'🧾 مبلغ فاکتور: '.number_format($invoice)." تومان\n"
                .'💰 به کیف پول اضافه شد: '.number_format($delta)." تومان\n\n"
                .$explain."\n"
                .'👛 موجودی جدید: '.number_format($balance).' تومان',
                chat_id: (int) $buyer->telegram_id,
                reply_markup: new InlineKeyboardMarkup()->addRow(
                    NoticeAction::button('👛 کیف پول', 'menu:wallet'),
                    NoticeAction::button('🛒 خرید', 'menu:buy'),
                ),
            ));
        }

        AdminNotifier::send($tenant, Ui::screen('⚠️ پرداخت ناقص ارز دیجیتال', ...array_values(array_filter([
            $toWallet
                ? 'مشتری کمتر از مبلغ فاکتور واریز کرد؛ این پرداخت سفارش را تکمیل نکرد و مبلغ دریافتی به کیف پول او رفت و به خودش هم اطلاع داده شد.'
                : 'مشتری کمتر از مبلغ فاکتور واریز کرد، ولی چون کاربرِ سفارش پیدا نشد، این مبلغ روی هیچ کیف پولی ننشست.',
            '',
            Ui::field('🧾', 'سفارش', $orderLabel),
            Ui::field('🧾', 'مبلغ فاکتور', Ui::toman($invoice)),
            Ui::field('💳', 'این بار به کیف پول رفت', Ui::toman($delta)),
            Ui::field('🏦', 'روش', Payment::railLabel($rail, $rail)),
            $toWallet ? Ui::field('👛', 'موجودی جدید کیف پول مشتری', Ui::toman((int) $balance)) : null,
            '',
            $toWallet ? 'نیازی به اقدام نیست.' : 'مبلغ را از درگاه بازپرداخت کنید.',
        ], fn ($line) => $line !== null))), $order ? new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('👤 مشتری', callback_data: 'auser:'.(int) $order->bot_user_id),
        ) : null, 'ops');
    }

    /**
     * A crypto invoice paid with MORE than it asked for: the order is fulfilled as usual, and what
     * was sent on top goes to the customer's wallet — once, however often the notice is replayed.
     */
    public function creditOverpayment(Payment $payment, string $rail, int $excessToman): void
    {
        if ($excessToman <= 0) {
            return;
        }

        $credited = DB::transaction(function () use ($payment, $excessToman): ?array {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || ($locked->payload['overpaid_credited'] ?? false)) {
                return null;
            }

            $order = $locked->order()->first();
            $buyer = $order?->botUser()->lockForUpdate()->first();
            $locked->update(['payload' => array_merge($locked->payload ?? [], ['overpaid_credited' => $excessToman])]);

            $txn = $buyer
                ? app(WalletService::class)->credit($buyer, $excessToman, 'late_payment', 'مازاد پرداخت ارز دیجیتال · '.($order->tracking_number ?: '#'.$order->id), $locked)
                : null;

            return ['payment' => $locked, 'order' => $order, 'buyer' => $buyer, 'balance' => $txn ? (int) $txn->balance_after : null];
        });

        if ($credited === null) {
            return;
        }

        ['payment' => $locked, 'order' => $order, 'buyer' => $buyer, 'balance' => $balance] = $credited;
        $toWallet = $balance !== null;
        $orderLabel = $order ? ($order->tracking_number ?: '#'.$order->id) : '#'.$locked->id;

        AuditLog::record((int) $locked->tenant_id, 'payment.overpaid_to_wallet', null, $locked, [
            'rail' => $rail, 'excess' => $excessToman, 'credited_to_wallet' => $toWallet,
        ]);

        $tenant = $locked->tenant;
        if (! $tenant) {
            return;
        }

        if ($toWallet && $buyer->telegram_id) {
            TelegramSender::toTenantChat($tenant, (int) $buyer->telegram_id, fn ($bot) => $bot->sendMessage(
                text: "💳 بیشتر از مبلغ فاکتور واریز کرده بودید\n"
                ."━━━━━━━━━━━━━━\n"
                .'🏷 سفارش: '.$orderLabel."\n"
                .'💰 مبلغ اضافه: '.number_format($excessToman)." تومان\n\n"
                ."سفارش انجام شد و مبلغ اضافه به کیف پول شما برگشت.\n"
                .'👛 موجودی جدید: '.number_format($balance).' تومان',
                chat_id: (int) $buyer->telegram_id,
                reply_markup: new InlineKeyboardMarkup()->addRow(
                    NoticeAction::button('👛 کیف پول', 'menu:wallet'),
                ),
            ));
        }

        AdminNotifier::send($tenant, Ui::screen('ℹ️ مازاد پرداخت ارز دیجیتال', ...array_values(array_filter([
            $toWallet
                ? 'مشتری بیشتر از مبلغ فاکتور واریز کرد؛ سفارش انجام شد و مبلغ اضافه به کیف پول او رفت.'
                : 'مشتری بیشتر از مبلغ فاکتور واریز کرد، ولی چون کاربرِ سفارش پیدا نشد، مبلغ اضافه روی هیچ کیف پولی ننشست.',
            '',
            Ui::field('🧾', 'سفارش', $orderLabel),
            Ui::field('💳', 'مبلغ اضافه', Ui::toman($excessToman)),
            Ui::field('🏦', 'روش', Payment::railLabel($rail, $rail)),
            $toWallet ? Ui::field('👛', 'موجودی جدید کیف پول مشتری', Ui::toman((int) $balance)) : null,
            '',
            $toWallet ? 'نیازی به اقدام نیست.' : 'مبلغ اضافه را از درگاه بازپرداخت کنید.',
        ], fn ($line) => $line !== null))), $order ? new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('👤 مشتری', callback_data: 'auser:'.(int) $order->bot_user_id),
        ) : null, 'ops');
    }

    /** Money taken on an invoice the order had already replaced — tell the shop, once. */
    public function paidAfterRetired(Payment $payment, Order $order, string $rail, bool $notify = true): void
    {
        $locked = Payment::whereKey($payment->id)->first();
        if (! $locked || ($locked->payload['paid_after_retired'] ?? false)) {
            return;   // a replayed callback: already reported
        }
        $locked->update(['payload' => array_merge($locked->payload ?? [], ['paid_after_retired' => now()->toIso8601String()])]);
        AuditLog::record((int) $locked->tenant_id, 'payment.paid_after_retired', null, $locked, [
            'rail' => $rail, 'paid' => (int) $locked->amount, 'order_total' => (int) $order->amount,
        ]);

        if ($notify && $tenant = $locked->tenant) {
            AdminNotifier::send($tenant, Ui::screen('⚠️ پرداخت روی فاکتور کنارگذاشته',
                'مشتری فاکتوری را پرداخت کرد که پس از تغییر مبلغ سفارش (مثلاً حذف کد تخفیف) باطل شده بود؛ سفارش خودکار تحویل نشد.',
                '',
                Ui::field('🧾', 'سفارش', '#'.$order->id),
                Ui::field('💳', 'مبلغ پرداخت‌شده', Ui::toman((int) $locked->amount)),
                Ui::field('💰', 'مبلغ فعلی سفارش', Ui::toman((int) $order->amount)),
                '',
                'مبلغ را به کیف پول مشتری برگردانید یا سفارش را دستی تکمیل کنید.',
            ), new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('👤 مشتری', callback_data: 'auser:'.(int) $order->bot_user_id),
            ), 'ops');
        }
    }

    /**
     * Let the buyer know their payment was accepted.
     *
     * Never allowed to fail the approval: the money is already confirmed and the service already
     * dispatched by the time this runs, so a Telegram hiccup must not turn a completed sale into an
     * exception. Provisioning sends the connection details separately when they are ready.
     */
    private function tellCustomer(Payment $payment, ?Order $order, bool $topup, ?int $cashback): void
    {
        $user = $order?->botUser;

        if (! $user || ! $payment->tenant) {
            return;
        }

        // A TOP-UP IS ANNOUNCED BY THE TOP-UP, not here.
        //
        // markPaid() has already run by this point, and for a top-up that means
        // OrderService::notifyWalletTopup() has sent the customer the fuller version of this same
        // sentence — amount, cashback and the new balance in one message. Saying it again from here
        // gave every wallet charge two near-identical confirmations a second apart, which reads as
        // the shop having charged them twice. One event, one message; the one that carries the
        // balance wins.
        if ($topup) {
            return;
        }
        $text = "✅ پرداخت شما تأیید شد.\n"
            .'⏳ سرویس در حال آماده‌سازی است و اطلاعات اتصال به‌زودی ارسال می‌شود.'
            .($cashback ? "\n🎁 ".number_format($cashback).' تومان کش‌بک دریافت کردید.' : '');

        try {
            TelegramSender::toTenantChat($payment->tenant, (int) $user->telegram_id,
                fn ($bot) => $bot->sendMessage(text: $text, chat_id: (int) $user->telegram_id));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Tell the buyer an online payment did not complete, and record that we told them. Their order
     * stays open so they can simply choose another method.
     *
     * NOTE WHAT THIS DELIBERATELY DOES NOT DO: it does not mark the payment failed.
     *
     * The first version of this did, and that was a money-losing bug. The callback endpoint is
     * unauthenticated and payment ids are sequential, so anyone can trigger a verify() for a
     * stranger's payment — and "the gateway does not show this as paid" is not "this will never be
     * paid". Hit it while the buyer is still on the bank's card page and the payment would be closed
     * out from under them; the confirmation that arrives a minute later is then refused, because
     * approve() only ever claims a PENDING payment. Paid customer, no service, no obvious cause.
     *
     * Leaving it pending costs nothing: a later callback or the bot:recover-orders sweep can still
     * confirm it, and bot:purge removes genuinely abandoned orders after three days. It is also why
     * reject() is not reused here — that path is a human judging a card receipt, so it cancels the
     * order, counts a strike against the customer and can escalate to a fraud block, none of which
     * belongs on "the buyer changed their mind at the bank".
     *
     * Told once, claimed under a lock, because the return page is trivially re-opened.
     *
     * @return bool whether this call was the one that told them
     */
    public function tellBuyerPaymentIncomplete(Payment $payment, string $rail, ?string $reason = null): bool
    {
        $claimed = DB::transaction(function () use ($payment, $rail, $reason): bool {
            $locked = Payment::where('tenant_id', $payment->tenant_id)
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->first();

            // Nothing to say about a payment that is no longer waiting: it either went through, or
            // a human already ruled on it.
            if (! $locked || $locked->status !== 'pending' || ($locked->payload['incomplete_notified_at'] ?? null)) {
                return false;
            }

            $locked->update([
                'payload' => array_merge($locked->payload ?? [], [
                    'incomplete_via' => $rail,
                    'incomplete_notified_at' => now()->toIso8601String(),
                    'incomplete_reason' => $reason,
                ]),
            ]);

            return true;
        });

        if ($claimed) {
            AuditLog::record($payment->tenant_id, 'payment.online_incomplete', null, $payment, [
                'amount' => (int) $payment->amount,
                'rail' => $rail,
                'reason' => $reason,
            ]);
            $this->tellCustomerPaymentIncomplete($payment);
        }

        return $claimed;
    }

    /**
     * Tell the buyer the online payment did not go through, with one tap back to the still-open
     * order's payment methods. Without this the customer is bounced back into the bot facing the
     * old "tap here to pay" message and no idea whether their money left their account.
     */
    private function tellCustomerPaymentIncomplete(Payment $payment): void
    {
        // Read fresh rather than off a relation the provider may already have loaded and cached.
        $order = $payment->order()->with('botUser')->first();
        $user = $order?->botUser;

        if (! $user || ! $payment->tenant) {
            return;
        }

        // Careful with the wording: all we know is that the provider does not show this as paid. It
        // must not promise "no money left your account" — if a payment did go through and only the
        // callback was lost, bot:recover-orders confirms it minutes later, and a flat denial would
        // have been a lie the customer acted on.
        $text = "❌ پرداخت آنلاین تکمیل نشد.\n━━━━━━━━━━━━━━\n"
            .'🏷 کد پیگیری: '.($order->tracking_number ?? '—')."\n"
            .'💰 مبلغ: '.number_format((int) $payment->amount)." تومان\n\n"
            ."سفارش شما باز است و می‌توانید با روش دیگری پرداخت کنید.\n"
            .'اگر مبلغ از حساب شما کم شده، چند دقیقه صبر کنید؛ پرداخت به‌صورت خودکار بررسی و تأیید می‌شود.';

        // A canceled order has nothing to go back to, so only offer the retry when it is still open.
        $keyboard = $order->status === 'pending'
            ? new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('🔄 تلاش مجدد پرداخت', callback_data: "orderback:{$order->id}"),
            )
            : null;

        try {
            TelegramSender::toTenantChat(
                $payment->tenant,
                (int) $user->telegram_id,
                fn ($bot) => $bot->sendMessage(
                    text: $text,
                    chat_id: (int) $user->telegram_id,
                    reply_markup: $keyboard,
                ),
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Atomically reject one pending payment, cancel only a still-pending order and optionally
     * block its customer. The pending-state claim makes concurrent admin taps idempotent.
     *
     * @return array{processed: bool, payment: Payment, user: BotUser|null, reason: array{admin: string, customer: string, fraud: bool}, blocked: bool}
     */
    public function reject(Payment $payment, string $reasonCode, int $actorTelegramId, bool $blockUser = false): array
    {
        $reason = self::reason($reasonCode);

        $result = DB::transaction(function () use ($payment, $reasonCode, $reason, $actorTelegramId, $blockUser): array {
            // Order first, as approve() takes them: payment-then-order deadlocked against it.
            $order = $payment->order_id ? Order::whereKey($payment->order_id)->lockForUpdate()->first() : null;
            $locked = Payment::where('tenant_id', $payment->tenant_id)
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();
            $user = $order?->botUser;
            $tenantAdminIds = array_map('intval', $locked->tenant?->branding['admin_ids'] ?? []);
            $shouldBlock = $blockUser && $user && ! in_array((int) $user->telegram_id, $tenantAdminIds, true);

            if ($locked->status !== 'pending') {
                return ['processed' => false, 'payment' => $locked, 'user' => $user, 'reason' => $reason, 'blocked' => false];
            }

            $rejectedAt = now();
            $locked->update([
                'status' => 'failed',
                // A rejected TXID is given back. The column is unique so one transfer can pay one
                // payment — but a customer who pasted somebody ELSE's transfer would otherwise keep
                // it locked to their rejected payment, and the person who actually sent the money
                // could never claim it. The id is kept on the payload for the record.
                ...($locked->txid !== null ? ['txid' => null] : []),
                'payload' => array_merge($locked->payload ?? [], $locked->txid !== null ? ['rejected_txid' => $locked->txid] : [], [
                    'rejection_reason_code' => $reasonCode,
                    'rejection_reason' => $reason['admin'],
                    'rejected_by' => $actorTelegramId,
                    'rejected_at' => $rejectedAt->toIso8601String(),
                    'user_blocked' => (bool) $shouldBlock,
                ]),
            ]);

            // …unless another receipt for the same order is still waiting, or was just confirmed: cancelling
            // under it left the seller approving money for an order that could no longer be delivered.
            $stillOpen = $order?->payments()->whereKeyNot($locked->id)
                ->where(fn ($q) => $q->where('status', 'confirmed')->orWhere(fn ($w) => $w->awaitingReview()))->exists();

            if ($order?->status === 'pending' && ! $stillOpen) {
                $order->update([
                    'status' => 'canceled',
                    'meta' => array_merge($order->meta ?? [], [
                        'payment_rejection' => [
                            'payment_id' => $locked->id,
                            'reason_code' => $reasonCode,
                            'reason' => $reason['admin'],
                            'rejected_at' => $rejectedAt->toIso8601String(),
                        ],
                    ]),
                ]);
                // A canceled order can never be paid, so hand back the discount slot it reserved
                // at apply-time. Otherwise one rejected receipt permanently burns the code for
                // this buyer and against its global cap.
                DiscountReservation::release($order);
            }

            if ($user) {
                $meta = $user->meta ?? [];
                $meta['receipt_rejections'] = (int) ($meta['receipt_rejections'] ?? 0) + 1;
                $meta['last_receipt_rejection'] = [
                    'payment_id' => $locked->id,
                    'reason_code' => $reasonCode,
                    'reason' => $reason['admin'],
                    'at' => $rejectedAt->toIso8601String(),
                ];
                if ($reason['fraud']) {
                    $meta['receipt_fraud_strikes'] = (int) ($meta['receipt_fraud_strikes'] ?? 0) + 1;
                    // When — so one strike can age out (the receipt-fraud strike count ages out).
                    $meta['receipt_fraud_at'] = $rejectedAt->toIso8601String();
                }
                if ($shouldBlock) {
                    $meta['ban_reason'] = $reason['admin'];
                    $meta['banned_at'] = $rejectedAt->toIso8601String();
                    $meta['banned_by'] = $actorTelegramId;
                    $meta['fraud_payment_id'] = $locked->id;
                }
                $user->forceFill(['meta' => $meta, 'is_banned' => $shouldBlock || $user->is_banned])->save();
            }

            return ['processed' => true, 'payment' => $locked->fresh(), 'user' => $user?->fresh(), 'reason' => $reason, 'blocked' => (bool) $shouldBlock];
        });

        // A receipt-fraud block must reach the shop's force-join channels too, not just the bot.
        if ($result['blocked'] && $result['user'] && $payment->tenant) {
            ChannelModeration::banEverywhere($payment->tenant, $result['user']);
        }

        if ($result['processed'] && $payment->rail === OfflineCrypto::RAIL) {
            CardInvoiceMessage::markRejected($result['payment'], $result['payment']->order, $reason['customer']);
        }

        if ($result['processed']) {
            AuditLog::record($payment->tenant_id, 'payment.rejected', $actorTelegramId, $result['payment'], [
                'amount' => (int) $payment->amount,
                'reason_code' => $reasonCode,
                'reason' => $reason['admin'],
                'user_blocked' => $result['blocked'],
            ]);
            if ($result['blocked'] && $result['user']) {
                AuditLog::record($payment->tenant_id, 'user.blocked_for_receipt_fraud', $actorTelegramId, $result['user'], [
                    'payment_id' => $payment->id,
                    'reason_code' => $reasonCode,
                ]);
            }
        }

        return $result;
    }
}
