<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The card-to-card invoice on the customer's screen, and turning it into «paid» once it is.
 *
 * Approval used to leave the invoice exactly as it was: card number, «دقیقاً این مبلغ را واریز کنید و
 * سپس رسید را بفرستید», and a cancel button — with «✅ پرداخت شما تأیید شد» arriving as a separate
 * message below it. A customer who had been approved was
 * still looking at an invoice that asked for a receipt, so they sent one and bought again. The
 * invoice now says it is paid.
 *
 * The message id lives on the customer (`meta['invoice_screen']`), not the payment, because what
 * matters is whether that message is STILL the invoice: any button tapped on it edits it into another
 * screen (the order, the menu, their services), and editing «paid» over that would replace whatever
 * the customer is now looking at. A tap on it releases it; a newer invoice replaces it.
 */
final class CardInvoiceMessage
{
    private const KEY = 'invoice_screen';

    /** This message now shows the invoice for this payment. */
    public static function remember(BotUser $user, Payment $payment, ?int $messageId): void
    {
        if (! $messageId) {
            return;
        }

        $fresh = $user->fresh() ?? $user;
        $fresh->update(['meta' => array_merge($fresh->meta ?? [], [self::KEY => ['p' => $payment->id, 'm' => $messageId]])]);
        $user->setRawAttributes($fresh->getAttributes(), true);
    }

    /** A button on this message was tapped: whatever it shows next is not the invoice any more. */
    public static function released(?BotUser $user, ?int $messageId): void
    {
        if (! $user || ! $messageId || (int) ($user->meta[self::KEY]['m'] ?? 0) !== $messageId) {
            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], [self::KEY => null])]);
    }

    /**
     * Redraw the invoice of a payment that was just approved. Never throws: the money is confirmed
     * and the service dispatched before this runs, and a redraw is not worth failing either.
     */
    public static function markPaid(Payment $payment, ?Order $order): void
    {
        $user = $order?->botUser?->fresh();
        $screen = $user?->meta[self::KEY] ?? null;

        if (! $user || ! $payment->tenant || ! is_array($screen) || (int) ($screen['p'] ?? 0) !== $payment->id) {
            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], [self::KEY => null])]);

        $text = "✅ این فاکتور پرداخت و تأیید شد.\n\n"
            .'🏷 کد پیگیری: '.($order->tracking_number ?? '—')
            .($payment->rail === 'card' && ! $payment->receipt_path ? "\n\n📸 واریزتان شناسایی شد؛ نیازی به فرستادن رسید نیست." : '');

        try {
            TelegramSender::toTenantChat(
                $payment->tenant,
                (int) $user->telegram_id,
                fn ($bot) => $bot->editMessageText(
                    text: $text,
                    chat_id: (int) $user->telegram_id,
                    message_id: (int) $screen['m'],
                    reply_markup: InlineKeyboardMarkup::make()->addRow(self::button($order)),
                ),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The invoice of a payment a reviewer just REJECTED (the manual crypto rail): it stops asking for a hash and says
     * so, with the way on — a new invoice from the order, or support. Never throws.
     */
    public static function markRejected(Payment $payment, ?Order $order, string $reason): void
    {
        $user = $order?->botUser?->fresh();
        $screen = $user?->meta[self::KEY] ?? null;

        if (! $user || ! $payment->tenant || ! is_array($screen) || (int) ($screen['p'] ?? 0) !== $payment->id) {
            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], [self::KEY => null])]);

        try {
            TelegramSender::toTenantChat(
                $payment->tenant,
                (int) $user->telegram_id,
                fn ($bot) => $bot->editMessageText(
                    text: "❌ پرداخت این فاکتور تأیید نشد.\n📌 ".$reason."\n\nاگر مبلغ را فرستاده‌اید با پشتیبانی تماس بگیرید.",
                    chat_id: (int) $user->telegram_id,
                    message_id: (int) $screen['m'],
                    reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🆘 پشتیبانی', callback_data: 'menu:support')),
                ),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Where a paid order can be seen: the wallet for a wallet load, else the services. */
    public static function button(?Order $order): InlineKeyboardButton
    {
        return match (true) {
            $order && OrderPromise::isWalletTopUp($order) && ! OrderPromise::isHybridTopUp($order) => InlineKeyboardButton::make(MainMenuLayout::BUTTONS['wallet'], callback_data: 'menu:wallet'),
            default => InlineKeyboardButton::make(MainMenuLayout::BUTTONS['services'], callback_data: 'menu:services'),
        };
    }
}
