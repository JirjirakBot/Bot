<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «⚠️ پرداخت‌های معطل» — online payments only a person can decide.
 *
 * Two kinds. One the gateway reported as paid but with a figure or an order that did not match (`held_for_support`):
 * finance was alerted «لطفاً بررسی کنید» and had no screen to act on it. And one whose customer says they paid while the
 * bot has no way to ask — a custom gateway with neither a verify link nor a key, or a gateway since deleted
 * (`buyer_says_paid`). Card receipts and TXIDs have their own queue and are never here.
 */
final class HeldPayments
{
    public const SAYS_PAID = 'buyer_says_paid';

    /** @return Builder<Payment> */
    public static function query(Tenant $tenant): Builder
    {
        return Payment::query()->where('tenant_id', $tenant->id)->where('status', 'pending')
            ->whereIn('rail', Payment::OPEN_INVOICE_RAILS)
            ->where(fn ($q) => $q->whereNotNull('payload->held_for_support')->orWhereNotNull('payload->'.self::SAYS_PAID))
            // Money that already went to the customer's wallet is settled, whatever the row's status says.
            ->whereNull('payload->paid_on_settled_order');
    }

    public static function keyboard(Payment $payment): InlineKeyboardMarkup
    {
        return new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('🔍 بررسی و تصمیم', callback_data: "heldpay:{$payment->id}", style: Ui::PRIMARY),
        );
    }

    /**
     * The customer says they paid and the bot cannot ask anybody. Recorded once, and finance told once.
     *
     * @return bool false when it was already on the list
     */
    public static function buyerSaysPaid(Payment $payment): bool
    {
        $fresh = $payment->fresh();
        if (! $fresh || $fresh->status !== 'pending' || isset($fresh->payload[self::SAYS_PAID]) || isset($fresh->payload['held_for_support'])) {
            return false;
        }
        $fresh->update(['payload' => array_merge($fresh->payload ?? [], [self::SAYS_PAID => now()->toIso8601String()])]);

        AdminNotifier::send($fresh->tenant, Ui::screen(
            '⚠️ مشتری می‌گوید پرداخت کرده',
            Ui::field('💰', 'مبلغ', AdminFormat::money((int) $fresh->amount)),
            Ui::field('🏧', 'روش', Payment::railLabel($fresh->rail, (string) $fresh->rail)),
            Ui::field('🏷', 'کد پیگیری', (string) ($fresh->order?->tracking_number ?? '#'.$fresh->order_id)),
            '',
            'ربات نمی‌تواند این درگاه را خودش استعلام کند. پنل درگاه را ببینید و همین‌جا تأیید یا رد کنید.',
        ), self::keyboard($fresh), stream: 'orders', scope: 'finance');

        return true;
    }
}
