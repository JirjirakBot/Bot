<?php

namespace App\Support;

use App\Models\Order;
use App\Models\PaymentCashbackRule;

/**
 * Telling both sides that cashback was paid.
 *
 * Cashback was the one money movement in the bot nobody was told about. `WalletService::apply()`
 * announces a DEBIT — «➖ از کیف پول شما کسر شد» — and deliberately leaves credits to whichever path
 * created them, because most of them (top-up, referral, lottery) send their own tailored message.
 * Cashback on a purchase had no such path: the customer's balance simply went up, unexplained, and
 * the shop's owner had no idea it had happened at all.
 *
 * ── Why the customer is not always told from here ───────────────────────────────────────────
 *
 * A wallet top-up already sends one message carrying the principal, the cashback and the new balance
 * together, which reads better than two. So the top-up path keeps its combined message and only asks
 * for the ADMIN half; a purchase, which has no such message, asks for both. Sending unconditionally
 * from here would give every top-up two notifications about one event.
 */
final class CashbackNotice
{
    /**
     * «شما ۱۲٬۰۰۰ تومان کش‌بک گرفتید» — for the paths where nothing else says so.
     *
     * The new balance is included because the amount alone does not answer the question a customer
     * actually has when their wallet changes on its own.
     */
    public static function toCustomer(Order $order, int $amount, ?PaymentCashbackRule $rule = null): void
    {
        $user = $order->botUser;

        if ($amount <= 0 || ! $user?->telegram_id || ! $order->tenant?->bot_token) {
            return;
        }

        // Built as a list and splatted once: a positional argument after an unpack is a compile
        // error, and the optional rule line sits in the middle.
        //
        // Sent through TelegramSender rather than a bot of our own, because markPaid() is reached
        // from the scheduled recovery sweep as well as from a webhook — and a customer DM outside
        // the fleet-wide send budget is the bug BulkThroughputTest exists to prevent: on a busy
        // queue a 429 is swallowed and the recipient is discarded as «blocked».
        $lines = [Ui::field('💰', 'مبلغ کش‌بک', '<b>'.Ui::toman($amount).'</b>')];
        if ($rule?->name) {
            $lines[] = Ui::field('🏷', 'بابت', e((string) $rule->name));
        }
        $lines[] = Ui::field('👛', 'موجودی جدید', Ui::toman((int) $user->fresh()->wallet_balance));
        $lines[] = '';
        $lines[] = 'می‌توانید از همین موجودی برای خرید بعدی استفاده کنید.';

        $text = Ui::screen('🎁 کش‌بک به کیف پول شما اضافه شد', ...$lines);

        TelegramSender::toTenantChat(
            $order->tenant,
            (int) $user->telegram_id,
            fn ($bot) => $bot->sendMessage(text: $text, chat_id: (int) $user->telegram_id, parse_mode: 'HTML'),
        );
    }

    /**
     * The shop's own side of it: money left the till, and the owner should know.
     *
     * Gated on `notify_admin_sales`, the switch that already governs «a sale happened» alerts — a
     * cashback is always attached to one, and an admin who muted those has said what they want.
     * Routed to the `sales` stream so a shop with a sales channel gets it there rather than in DMs.
     */
    public static function toAdmins(Order $order, int $amount, string $scope, ?PaymentCashbackRule $rule = null): void
    {
        $tenant = $order->tenant;

        if ($amount <= 0 || ! $tenant || ! $tenant->switch('notify_admin_sales', true)) {
            return;
        }

        $user = $order->botUser;
        $who = trim((string) ($user?->first_name ?? '')) ?: (string) ($user?->telegram_id ?? '—');

        $lines = [
            Ui::field('👤', 'مشتری', e($who).($user?->telegram_id ? ' · <code>'.$user->telegram_id.'</code>' : '')),
            Ui::field('💰', 'مبلغ کش‌بک', '<b>'.Ui::toman($amount).'</b>'),
            Ui::field('🧾', 'بابت', $scope === 'topup' ? 'شارژ کیف پول' : 'خرید سرویس'),
        ];
        if ($rule?->name) {
            $lines[] = Ui::field('🏷', 'قانون', e((string) $rule->name));
        }
        $lines[] = Ui::field('🏷', 'کد پیگیری', '<code>'.e((string) $order->tracking_number).'</code>');

        AdminNotifier::sendHtml($tenant, Ui::screen('🎁 کش‌بک پرداخت شد', ...$lines), null, 'sales');
    }
}
