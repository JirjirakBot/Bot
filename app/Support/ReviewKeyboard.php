<?php

namespace App\Support;

use App\Models\Payment;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The three buttons under a payment receipt: approve, reject with a reason, reject as fraud — and
 * «👤 مشتری» beneath them, which outlives the decision.
 *
 * «Reject with a reason» and «fake receipt» are separate deliberately. The first is an ordinary no —
 * wrong amount, unreadable image — and the customer can try again. The second rejects AND blocks in
 * one tap, because a forged receipt is not a mistake and making the reviewer perform two actions
 * against somebody actively defrauding them is a design that loses.
 */
final class ReviewKeyboard
{
    /**
     * @param  int|null  $customerId  the paying customer's bot_users id — adds «👤 مشتری» (see withCustomer)
     * @param  bool  $reseller  the receipt is reviewed inside a reseller's own bot
     */
    public static function forPayment(int $paymentId, ?int $customerId = null, bool $reseller = false): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();

        $kb->addRow(
            InlineKeyboardButton::make('✅ تأیید', callback_data: "approve:{$paymentId}", style: Ui::CONFIRM),
            InlineKeyboardButton::make('❌ رد با علت', callback_data: "reject:{$paymentId}", style: Ui::DESTRUCTIVE),
        )
            ->addRow(InlineKeyboardButton::make('⛔ رسید جعلی: رد و مسدودسازی فوری', callback_data: "prejban:{$paymentId}:fake", style: Ui::DESTRUCTIVE));

        return self::withCustomer($kb, $customerId, $reseller);
    }

    /** The keyboard for this payment. */
    public static function of(Payment $payment): InlineKeyboardMarkup
    {
        [$customerId, $reseller] = self::customerOf($payment);

        return self::forPayment($payment->id, customerId: $customerId, reseller: $reseller);
    }

    /**
     * What stays under a receipt once it is decided: only «👤 مشتری».
     *
     * The decision buttons go (the payment is no longer pending), but the question a reviewer asks of
     * a settled receipt days later — who was this, what else have they bought, are they blocked —
     * still starts from the customer. Emptying the keyboard took that away with the buttons.
     */
    public static function settled(Payment $payment): InlineKeyboardMarkup
    {
        [$customerId, $reseller] = self::customerOf($payment);

        return self::withCustomer(InlineKeyboardMarkup::make(), $customerId, $reseller);
    }

    /**
     * «👤 مشتری» — the paying customer's card, opened BESIDE the receipt (NoticeAction) rather than
     * over it: the receipt is the record of the payment and must survive the tap.
     *
     * The card is the owner's «👤 کاربران» screen (`auser:`), which checks the tapper holds the
     * `users` scope and reads the user only within this bot's tenant. Inside a reseller's bot the
     * same customer lives under «👥 مشتریان من» (`rcuu:`), the reseller's own view of their customers.
     */
    private static function withCustomer(InlineKeyboardMarkup $kb, ?int $customerId, bool $reseller): InlineKeyboardMarkup
    {
        if ($customerId !== null && $customerId > 0) {
            $kb->addRow(NoticeAction::button('👤 مشتری', ($reseller ? 'rcuu:' : 'auser:').$customerId));
        }

        return $kb;
    }

    /** @return array{0: int|null, 1: bool} [the paying customer's id, reviewed inside a reseller bot] */
    private static function customerOf(Payment $payment): array
    {
        $customerId = $payment->order?->bot_user_id;

        return [$customerId !== null ? (int) $customerId : null, $payment->tenant?->type === 'reseller'];
    }
}
