<?php

namespace App\Support;

use App\Models\Payment;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * What a customer is told when their receipt is rejected — the same words wherever a reviewer
 * rejects it (the bot's «رد» button, the mini app's staff page).
 */
final class RejectNotice
{
    /**
     * @param  array{reason: array{customer: string}, blocked: bool}  $result  PaymentReviewService::reject()'s answer
     */
    public static function tell(Nutgram $bot, Payment $payment, array $result): void
    {
        $blocked = (bool) ($result['blocked'] ?? false);
        $text = "❌ رسید پرداخت شما رد شد.\n━━━━━━━━━━━━━━\n"
            .'📌 علت: '.$result['reason']['customer']."\n"
            .'🏷 کد پیگیری: '.($payment->order?->tracking_number ?? '—')."\n\n"
            .($blocked
                ? '⛔ به‌دلیل ارسال رسید جعلی یا سوءاستفاده از پرداخت، دسترسی شما به این ربات مسدود شد. برای اعتراض با پشتیبانی تماس بگیرید.'
                : 'در صورت امکان، پرداخت صحیح را انجام دهید و سفارش جدیدی ثبت کنید؛ برای پیگیری نیز می‌توانید با پشتیبانی تماس بگیرید.');

        // The order was cancelled with the receipt, so the invoice they paid from is dead: without a
        // button the text pointed at support and a new order and offered no way to reach either. A
        // blocked customer gets none — every door behind them is closed to them now.
        CustomerNotice::tell($bot, $payment->order?->botUser, $text, $blocked ? null : InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('🆘 پشتیبانی', 'menu:support'),
            NoticeAction::button('🏠 منوی اصلی', 'menu:main'),
        ));
    }
}
