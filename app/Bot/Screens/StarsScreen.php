<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Payment;
use App\Payments\PaymentManager;
use App\Services\OrderService;
use App\Services\PaymentReviewService;
use App\Support\AdminNotifier;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\Stars;
use App\Support\StarSubscriptions;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Telegram Stars — the shop's settings for it, and the two updates that make a payment.
 *
 * Settings and delivery in one class because a Stars payment has no gateway to put them apart: the
 * only thing to configure is the exchange rate, and the only thing to handle is Telegram telling us
 * it happened. Splitting a two-method rail across a screen and a controller would be filing, not
 * design.
 *
 * ── The two updates, and why one of them cannot say no ──────────────────────────────────────
 *
 * A Stars purchase is a handshake. Telegram sends `pre_checkout_query` — «this person is about to
 * spend N stars, is that all right?» — and gives the bot ten seconds to answer. Answer false and
 * nothing is charged; answer true and Telegram takes the stars and sends `successful_payment`.
 *
 * So pre-checkout is the ONLY place a shop may refuse. Every reason to say no — an order that has
 * vanished, one already paid, an amount that does not match — has to be found there, because by the
 * time the payment lands the customer's stars are gone and a refusal would just be a bug that keeps
 * their money. Anything that goes wrong after that is fixed forward, or refunded with the charge id
 * the provider stores.
 */
class StarsScreen extends BotScreen
{
    // ── Settings ────────────────────────────────────────────────────────────────────────────

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $tenant = $context->tenant;
        $rate = Stars::rate($tenant);
        $on = $tenant->switch('payment_stars', Switches::defaultFor('payment_stars'));

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $rate > 0 ? '💱 تغییر نرخ هر استار' : '💱 تعیین نرخ هر استار',
                callback_data: 'admin:starsrate',
                style: $rate > 0 ? null : Ui::PRIMARY,
            ))
            ->addRow(Switches::button($tenant, 'payment_stars', 'پرداخت با استارز'))
            ->addRow(InlineKeyboardButton::make('💰 موجودی استارز ربات', callback_data: 'admin:starsbalance'));

        $example = $rate > 0 ? Stars::forToman($tenant, 100_000) : null;

        $lines = [
            Ui::field('💱', 'نرخ هر استار', $rate > 0 ? Ui::toman($rate) : '— تعیین نشده'),
            Ui::field('🔌', 'وضعیت', $on ? '🟢 روشن' : '🔴 خاموش'),
        ];
        if ($example !== null) {
            $lines[] = Ui::field('🧮', 'نمونه', 'سفارش '.Ui::toman(100_000).' ≈ '.Stars::label($example));
        }
        $lines[] = '';
        $lines[] = 'مشتری بدون کارت بانکی و بدون درگاه، مستقیم داخل تلگرام پرداخت می‌کند.';
        $lines[] = 'نرخ را طوری بگذارید که کارمزد تلگرام و زمان تسویه را پوشش دهد؛ مبلغ همیشه به بالا گرد می‌شود.';
        if ($rate <= 0) {
            $lines[] = '';
            $lines[] = '⚠️ تا وقتی نرخ تعیین نشود، این روش به مشتری نمایش داده نمی‌شود.';
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:payments'));

        $context->bot->editMessageText(
            text: Ui::screen('⭐ استارز تلگرام', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function askRate(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, 'starsrate');
        $context->bot->editMessageText(
            text: "💱 نرخ هر استار\n━━━━━━━━━━━━━━\n"
                ."ارزش «یک استار» را به تومان بفرستید (فقط رقم).\n\n"
                .'مثال: اگر ۱۵۰۰۰ بفرستید، سفارش ۳۰٬۰۰۰ تومانی با ۲ استار پرداخت می‌شود.',
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveRate(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $rate = (int) preg_replace('/\D+/', '', Num::normalize($value));
        if ($rate < 1) {
            $this->wizard->arm($admin, 'starsrate');
            $context->bot->sendMessage(text: '❌ این یک عدد نیست. ارزش هر استار را به تومان و فقط با رقم بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }

        Stars::setRate($context->tenant, $rate);
        AuditLog::record($context->tenant->id, 'stars.rate_changed', (int) $admin->telegram_id, $context->tenant, ['rate' => $rate]);

        $context->bot->sendMessage(
            text: '✅ نرخ هر استار روی '.Ui::toman($rate).' تنظیم شد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('⭐ استارز تلگرام', callback_data: 'admin:stars')),
            parse_mode: 'HTML',
        );
    }

    /** What Telegram is holding for this bot. Read live, because nothing else tracks it. */
    public function balance(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        try {
            $balance = $context->bot->getMyStarBalance();
            $amount = (int) ($balance->amount ?? 0);
            $context->bot->answerCallbackQuery(text: '⭐ موجودی ربات: '.number_format($amount), show_alert: true);
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'دریافت موجودی ممکن نشد.', show_alert: true);
        }
    }

    // ── The purchase ────────────────────────────────────────────────────────────────────────

    /**
     * Telegram's «may this go ahead?». The last moment the shop can decline.
     *
     * Every branch answers within the one call, including the failures: an unanswered pre-checkout
     * leaves the customer staring at a spinner until Telegram times it out, which reads to them as
     * the shop being broken rather than the order being unavailable.
     */
    public function preCheckout(BotContext $context): void
    {
        $query = $context->bot->preCheckoutQuery();
        if (! $query) {
            return;
        }

        // A monthly subscription's first payment: held to its own quote. See StarSubscriptions.
        $sub = StarSubscriptions::parse($query->invoice_payload ?? null);
        if ($sub !== null) {
            if ($sub[0] !== (int) $context->tenant->id) {
                try {
                    $context->bot->answerPreCheckoutQuery(ok: false, error_message: 'این فاکتور معتبر نیست.');
                } catch (Throwable $e) {
                    report($e);
                }

                return;
            }
            app(StarSubscriptionScreen::class)->preCheckout($context, $sub[1]);

            return;
        }

        $refuse = function (string $why) use ($context): void {
            try {
                $context->bot->answerPreCheckoutQuery(ok: false, error_message: $why);
            } catch (Throwable $e) {
                report($e);
            }
        };

        $parsed = Stars::parse($query->invoice_payload ?? null);
        if ($parsed === null || $parsed[0] !== (int) $context->tenant->id) {
            $refuse('این فاکتور معتبر نیست.');

            return;
        }

        $payment = Payment::where('tenant_id', $context->tenant->id)->find($parsed[1]);
        if (! $payment || $payment->rail !== 'stars') {
            $refuse('این فاکتور پیدا نشد.');

            return;
        }
        if ($payment->status !== 'pending') {
            $refuse('این سفارش قبلاً پرداخت شده است.');

            return;
        }
        if ($payment->order?->status !== 'pending') {
            $refuse('این سفارش دیگر در دسترس نیست.');

            return;
        }
        // The order's total went up after this invoice was drawn: refused here, before the stars move.
        if (PaymentReviewService::belowOrder($payment, $payment->order)) {
            $refuse('مبلغ فاکتور تغییر کرده است؛ لطفاً دوباره از ربات خرید کنید.');

            return;
        }
        if (PaymentReviewService::anotherRenewalPending($payment->order)) {
            $refuse('تمدید قبلی این سرویس هنوز اعمال نشده است؛ پس از آن دوباره تمدید کنید.');

            return;
        }

        // The stars we quoted, not the stars the rate would give today — the customer is paying the
        // invoice they were shown, and the seller may have changed the rate since it was sent.
        $expected = (int) ($payment->payload['stars'] ?? 0);
        if ($expected > 0 && (int) ($query->total_amount ?? 0) !== $expected) {
            $refuse('مبلغ فاکتور تغییر کرده است؛ لطفاً دوباره از ربات خرید کنید.');

            return;
        }

        try {
            $context->bot->answerPreCheckoutQuery(ok: true);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The stars are spent. Confirm and fulfil, through the same door every other rail uses.
     *
     * PaymentReviewService::approve() is what gives an online sale its audit entry, its buyer
     * notification and its cashback; OrderService::markPaid() is what provisions. Doing either by
     * hand here would be a second, quieter version of a payment being accepted.
     */
    public function paid(BotContext $context): void
    {
        $successful = $context->bot->message()?->successful_payment;
        if (! $successful) {
            return;
        }

        // Every charge of a monthly subscription — the first and each one after — renews its service.
        $sub = StarSubscriptions::parse($successful->invoice_payload ?? null);
        if ($sub !== null) {
            if ($sub[0] === (int) $context->tenant->id) {
                app(StarSubscriptionScreen::class)->charged($context, $successful, $sub[1]);
            }

            return;
        }

        $parsed = Stars::parse($successful->invoice_payload ?? null);
        if ($parsed === null || $parsed[0] !== (int) $context->tenant->id) {
            return;
        }

        $payment = Payment::where('tenant_id', $context->tenant->id)->find($parsed[1]);
        if (! $payment || $payment->rail !== 'stars') {
            return;
        }

        $expected = (int) ($payment->payload['stars'] ?? 0);
        $paidStars = (int) ($successful->total_amount ?? 0);
        if ($expected <= 0 || $paidStars !== $expected) {
            AdminNotifier::send($context->tenant, '⚠️ پرداخت استارز تأیید نشد
'.Ui::RULE.'
'
                .Ui::field('🧾', 'پرداخت', '#'.$payment->id).'
'
                .Ui::field('⭐', 'پرداخت‌شده', (string) $paidStars).'
'
                .'مبلغ استارز با فاکتور یکی نیست — سفارش تأیید نشد.',
                // A payment the shop refused is a customer who thinks they paid. The operator's
                // move is to look at them, and the alert gave them a payment number to search for.
                InlineKeyboardMarkup::make()->addRow(
                    NoticeAction::button('👤 پروندهٔ مشتری', 'auser:'.(int) $context->user()->id),
                ),
                'sales');

            return;
        }

        $result = app(PaymentManager::class)->forRail('stars')->handleCallback([
            'telegram_payment_charge_id' => $successful->telegram_payment_charge_id,
            'provider_payment_charge_id' => $successful->provider_payment_charge_id,
            'total_amount' => $successful->total_amount,
            'currency' => $successful->currency,
        ]);

        // Did the order actually get taken forward? The stars are spent either way — Telegram has
        // already moved them — but «سرویس شما به‌زودی فعال می‌شود» is a different claim from «پرداخت
        // شد», and it was being made unconditionally: a callback that came back unconfirmed, or an
        // approve() that threw, still sent the customer away expecting a service nobody was
        // building. Now the money is always acknowledged and only the second half is conditional.
        $fulfilled = false;
        $settled = false;

        try {
            if ($result->isConfirmed()) {
                // The charge id onto the COLUMN, not only into the payload approve() merges.
                //
                // `telegram_payment_charge_id` is the only handle that can ever refund a Stars
                // payment — refundStarPayment takes it and nothing else — and this is the one rail
                // with nothing to put in `external_ref` at invoice time, because Telegram issues no
                // invoice id. approve() writes `reference_id` into the payload and never touches the
                // column, so every Stars sale was landing with an empty reference: the handle was
                // there, just not where every other rail keeps it.
                if (($ref = (string) $result->externalRef) !== '' && (string) $payment->external_ref !== $ref) {
                    $payment->update(['external_ref' => $ref]);
                }

                $decision = app(PaymentReviewService::class)->approve($payment, null, 'stars', array_filter([
                    'reference_id' => $result->externalRef,
                    'stars_paid' => $result->paidAmount,
                ], fn ($v): bool => $v !== null));

                // Already claimed — a re-delivered update, or an earlier attempt whose fulfilment
                // never ran. markPaid is idempotent, and a paid customer with no service is the one
                // failure worth an extra no-op call.
                // Only a payment that IS confirmed: one approve() refused (a stale or retired invoice)
                // must not be fulfilled at the old figure through this back door.
                $claimed = $decision['processed'] || $payment->fresh()?->status === 'confirmed';
                if (! $decision['processed'] && $claimed) {
                    $order = $payment->order()->first();
                    if ($order && $order->status === 'pending') {
                        app(OrderService::class)->markPaid($order);
                    }
                }

                // …except when the order was settled ANOTHER way after pre-checkout let this through:
                // the payment stays open, nothing is built for it, and the shop is the one who has to
                // hand the stars back — so this takes the «not fulfilled» branch below, not the promise.
                $settled = (bool) ($decision['order_settled'] ?? false);
                $fulfilled = $claimed;
            }
        } catch (Throwable $e) {
            report($e);
        }

        // Stars on an outgrown invoice already went to the wallet, and both sides were told
        // (PaymentReviewService::paidOnSettledOrder) — a second, contradictory alert helps nobody.
        if (! $fulfilled && ($payment->fresh()?->payload['paid_on_settled_order'] ?? false)) {
            return;
        }

        if (! $fulfilled) {
            // The shop has to hear about this one: the customer's stars are gone and the order is
            // sitting untouched, which is the single worst state this rail can reach and the only
            // one no retry fixes on its own.
            AdminNotifier::send($context->tenant, '⚠️ پرداخت استارز تأیید نشد
'.Ui::RULE.'
'
                .Ui::field('🧾', 'پرداخت', '#'.$payment->id).'
'
                .Ui::field('⭐', 'پرداخت‌شده', (string) ((int) ($successful->total_amount ?? 0))).'
'
                .($settled
                    ? 'سفارش پیش‌تر از راه دیگری پرداخت شده بود و این ستاره‌ها روی هیچ سفارشی اعمال نشد؛ آن‌ها را به مشتری برگردانید.'
                    : 'ستاره‌ها از کاربر کسر شده ولی سفارش تأیید نشد.'),
                // The comment above calls this the worst state this rail can reach; the message
                // ended with «لطفاً دستی بررسی کنید» and gave them nothing to do it with. The
                // customer paid, so the retry is the first move and their file is the second.
                // On an order already settled another way there is nothing left to deliver — a retry
                // there is the wrong move, and the stars go back instead.
                // provretry only builds a paid order; on a pending one it only answers «پرداخت نشده».
                $settled || ! in_array($payment->order()->value('status'), ['paid', 'provisioning', 'failed'], true)
                    ? InlineKeyboardMarkup::make()
                        ->addRow(NoticeAction::button('👤 پروندهٔ مشتری', 'auser:'.(int) $context->user()->id))
                    : InlineKeyboardMarkup::make()
                        ->addRow(NoticeAction::button('🔄 تلاش مجدد برای تحویل', 'provretry:'.(int) $payment->order_id))
                        ->addRow(NoticeAction::button('👤 پروندهٔ مشتری', 'auser:'.(int) $context->user()->id)),
                'sales');
        }

        try {
            $context->bot->sendMessage(
                text: Ui::screen(
                    '✅ پرداخت با استارز انجام شد',
                    Ui::field('⭐', 'پرداخت‌شده', number_format((int) ($successful->total_amount ?? 0))),
                    Ui::field('🏷', 'کد پیگیری', '<code>'.e((string) ($payment->order?->tracking_number ?? '')).'</code>'),
                    '',
                    $fulfilled
                        ? 'سرویس شما به‌زودی فعال و ارسال می‌شود.'
                        : '⚠️ ثبت پرداخت شما با مشکل روبه‌رو شد. مبلغ شما محفوظ است و پشتیبانی در جریان قرار گرفت؛ لطفاً چند دقیقه دیگر «📦 سرویس‌های من» را ببینید یا با پشتیبانی تماس بگیرید.',
                ),
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('📦 سرویس‌های من', callback_data: 'menu:services', style: Ui::PRIMARY))
                    ->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main')),
                parse_mode: 'HTML',
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
