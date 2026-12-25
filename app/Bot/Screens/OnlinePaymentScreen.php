<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Payment;
use App\Payments\PaymentManager;
use App\Payments\Providers\CustomGatewayProvider;
use App\Services\PaymentReviewService;
use App\Support\AdminFormat;
use App\Support\AdminNav;
use App\Support\CustomGateways;
use App\Support\HeldPayments;
use App\Support\Jalali;
use App\Support\RejectNotice;
use App\Support\Ui;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Online payments that did not settle themselves: the customer's «✅ پرداخت کردم», and the finance staff's
 * «⚠️ پرداخت‌های معطل» ({@see HeldPayments}).
 *
 * Every confirmation still goes through PaymentReviewService, so a payment approved here gets the same audit entry, the
 * same message and the same delivery as one the gateway confirmed.
 */
class OnlinePaymentScreen extends BotScreen
{
    private const PAGE = 8;

    /** «✅ پرداخت کردم» on an online invoice: ask the gateway now, instead of waiting for its notice or the ten-minute sweep. */
    public function check(BotContext $context, int $paymentId): void
    {
        $context->bot->answerCallbackQuery(...$this->checked($context, $paymentId));
    }

    /** Back from a gateway that returns the customer to the bot (t.me/<bot>?start=paid-<id>). False: not this customer's. */
    public function returned(BotContext $context, int $paymentId): bool
    {
        $answer = $this->checked($context, $paymentId);
        if ($answer['text'] === self::UNKNOWN) {
            return false;
        }
        $context->bot->sendMessage(text: $answer['text'], reply_markup: new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('🔄 بررسی دوباره', callback_data: "paychk:{$paymentId}"),
            new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main'),
        ));

        return true;
    }

    private const UNKNOWN = 'این فاکتور پیدا نشد.';

    /** @return array{text: string, show_alert: bool} */
    private function checked(BotContext $context, int $paymentId): array
    {
        $user = $context->user();
        $payment = Payment::where('tenant_id', $context->tenant->id)->whereKey($paymentId)
            ->whereIn('rail', Payment::OPEN_INVOICE_RAILS)
            ->whereHas('order', fn ($q) => $q->where('bot_user_id', $user->id))->first();
        if (! $payment) {
            return ['text' => self::UNKNOWN, 'show_alert' => true];
        }
        if ($payment->status === 'confirmed') {
            return ['text' => '✅ این پرداخت قبلاً تأیید شده است.', 'show_alert' => true];
        }
        if (! Cache::add("paychk:{$payment->id}", true, now()->addSeconds(15))) {
            return ['text' => 'چند ثانیه صبر کنید و دوباره بزنید.', 'show_alert' => false];
        }

        try {
            $result = app(PaymentManager::class)->ask($payment);
            app(PaymentReviewService::class)->settleVerdict($payment, $result, $payment->rail, ['asked_by_buyer' => true]);
        } catch (Throwable $e) {
            report($e);
        }

        $fresh = $payment->fresh() ?? $payment;
        $credited = ($fresh->payload['paid_on_settled_order'] ?? false) || ! empty($fresh->payload[PaymentReviewService::UNDERPAID_CREDITS] ?? null);
        $text = match (true) {
            $fresh->status === 'confirmed' => '✅ پرداخت شما تأیید شد.',
            $credited => '✅ پول شما رسید و به کیف پولتان اضافه شد؛ جزئیات را در پیام بعدی ببینید.',
            isset($fresh->payload['held_for_support']) => 'پرداخت شما به درگاه رسیده ولی باید یک نفر آن را بررسی کند. به فروشنده خبر داده‌ایم.',
            $this->onlyByHand($fresh) => HeldPayments::buyerSaysPaid($fresh)
                ? '🧾 به فروشنده خبر دادیم. بعد از بررسی، نتیجه همین‌جا به شما گفته می‌شود.'
                : '🧾 پرداخت شما در صف بررسی فروشنده است.',
            default => "درگاه هنوز پرداختی ثبت نکرده است.\nاگر همین حالا پرداخت کرده‌اید، یکی دو دقیقه بعد دوباره بزنید؛ تأیید خودکار هم ادامه دارد.",
        };

        return ['text' => $text, 'show_alert' => true];
    }

    /** Nobody to ask about this one: a custom gateway the shop deleted, or one set up with neither link nor key. */
    private function onlyByHand(Payment $payment): bool
    {
        if ($payment->rail !== 'customgw') {
            return false;
        }
        $gateway = app(CustomGatewayProvider::class)->gateway($payment);

        return $gateway === null || ! CustomGateways::confirmable($gateway);
    }

    public function held(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $total = HeldPayments::query($context->tenant)->count();
        $page = max(0, min($page, intdiv(max(0, $total - 1), self::PAGE)));
        $rows = HeldPayments::query($context->tenant)->with('order.botUser')->orderBy('id')
            ->skip($page * self::PAGE)->take(self::PAGE)->get();

        $kb = new InlineKeyboardMarkup;
        foreach ($rows as $payment) {
            $kb->addRow(new InlineKeyboardButton(
                (isset($payment->payload['held_for_support']) ? '🚨 ' : '🕓 ').AdminFormat::compact((int) $payment->amount).' · '.(self::name($payment->order?->botUser)),
                callback_data: "heldpay:{$payment->id}",
            ));
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = new InlineKeyboardButton('◀️ قبلی', callback_data: 'admin:heldpays:'.($page - 1));
        }
        if (($page + 1) * self::PAGE < $total) {
            $nav[] = new InlineKeyboardButton('بعدی ▶️', callback_data: 'admin:heldpays:'.($page + 1));
        }
        if ($nav !== []) {
            $kb->addRow(...$nav);
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:payments'));

        $context->bot->editMessageText(
            text: Ui::screen('⚠️ پرداخت‌های معطل', ...($total === 0
                ? ['هیچ پرداخت آنلاینی منتظر تصمیم شما نیست.']
                : [
                    'این پرداخت‌ها خودکار تعیین تکلیف نشده‌اند و تا تصمیم شما، سفارش مشتری معطل است.',
                    '',
                    '🚨 درگاه خبر پرداخت داده ولی مبلغ یا سفارش جور نیست',
                    '🕓 مشتری می‌گوید پرداخت کرده و ربات راهی برای استعلام ندارد',
                ])),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function show(BotContext $context, int $paymentId): void
    {
        if (! $this->requireOwner($context, 'finance') || ! ($payment = $this->find($context, $paymentId))) {
            return;
        }

        $hold = $payment->payload['held_for_support'] ?? null;
        $details = is_array($hold['details'] ?? null) ? $hold['details'] : [];
        $lines = [
            Ui::field('👤', 'مشتری', e(self::name($payment->order?->botUser))),
            Ui::field('💰', 'مبلغ سفارش', AdminFormat::money((int) $payment->amount)),
            Ui::field('🏧', 'روش', e(Payment::railLabel($payment->rail, (string) $payment->rail))),
            Ui::field('🏷', 'کد پیگیری', '<code>'.e((string) ($payment->order?->tracking_number ?? '—')).'</code>'),
            Ui::field('🔢', 'شناسه نزد درگاه', '<code>'.e((string) ($payment->external_ref ?: '—')).'</code>'),
            Ui::field('🗓', 'ساخت فاکتور', Jalali::dateTime($payment->created_at)),
        ];
        if (is_numeric($details['paid_amount'] ?? null)) {
            $lines[] = Ui::field('💵', 'مبلغی که درگاه گفته', AdminFormat::money((int) $details['paid_amount']));
        }
        $lines[] = '';
        $lines[] = '📌 '.e((string) ($hold['reason'] ?? 'مشتری می‌گوید پرداخت کرده؛ ربات راهی برای استعلام این درگاه ندارد.'));
        $lines[] = '';
        $lines[] = 'اول پنل درگاه را ببینید. «تأیید» سفارش را همین حالا تحویل می‌دهد و «رد» آن را لغو می‌کند.';

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('✅ پول رسیده، تأیید کن', callback_data: "heldpayok:{$payment->id}", style: Ui::CONFIRM))
            ->addRow(new InlineKeyboardButton('❌ پولی نرسیده، رد کن', callback_data: "heldpayno:{$payment->id}", style: Ui::DESTRUCTIVE))
            ->addRow(new InlineKeyboardButton('👤 مشتری', callback_data: 'auser:'.(int) $payment->order?->bot_user_id))
            ->addRow(new InlineKeyboardButton('🔙 پرداخت‌های معطل', callback_data: 'admin:heldpays'));

        $context->bot->editMessageText(text: Ui::screen('⚠️ پرداخت معطل', ...$lines), reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    public function decide(BotContext $context, int $paymentId, bool $approve): void
    {
        if (! $this->requireOwner($context, 'finance') || ! ($payment = $this->find($context, $paymentId))) {
            return;
        }

        $context->bot->answerCallbackQuery(text: $approve ? 'تأیید شد ✅' : 'رد شد ❌');
        $reviews = app(PaymentReviewService::class);
        if ($approve) {
            $result = $reviews->approve($payment, $context->telegramId());
            // The order went another way meanwhile: the money is still the customer's.
            if (! $result['processed'] && ($result['order_settled'] ?? false) && $result['order']) {
                $reviews->paidOnSettledOrder($payment, $result['order'], $payment->rail);
            }
            $verdict = match (true) {
                $result['processed'] => '✅ تأیید شد و سفارش به جریان افتاد.',
                $result['order_settled'] ?? false => '✅ سفارش قبلاً از راه دیگری تسویه شده بود؛ مبلغ به کیف پول مشتری رفت.',
                $result['stale'] ?? false => '✅ مبلغ سفارش بعد از این فاکتور بیشتر شده بود؛ پول به کیف پول مشتری رفت.',
                default => 'این پرداخت همین حالا جای دیگری تعیین تکلیف شد.',
            };
        } else {
            $result = $reviews->reject($payment, 'failed', $context->telegramId());
            if ($result['processed']) {
                RejectNotice::tell($context->bot, $payment, $result);
            }
            $verdict = $result['processed'] ? '❌ رد شد و به مشتری خبر داده شد.' : 'این پرداخت همین حالا جای دیگری تعیین تکلیف شد.';
        }

        $context->bot->editMessageText(
            text: Ui::screen('⚠️ پرداخت معطل', Ui::field('💰', 'مبلغ', AdminFormat::money((int) $payment->amount)), '', $verdict),
            reply_markup: $this->backTo('admin:heldpays', '⚠️ پرداخت‌های معطل'),
        );
    }

    private static function name(?BotUser $user): string
    {
        return trim((string) $user?->first_name) ?: ($user?->username ? '@'.$user->username : 'مشتری');
    }

    private function find(BotContext $context, int $paymentId): ?Payment
    {
        $payment = HeldPayments::query($context->tenant)->with('order.botUser')->find($paymentId);
        if (! $payment) {
            $context->bot->answerCallbackQuery(text: 'این پرداخت قبلاً تعیین تکلیف شده است.', show_alert: true);
        }

        return $payment;
    }
}
