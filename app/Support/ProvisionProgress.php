<?php

namespace App\Support;

use App\Models\Order;
use Throwable;

/**
 * The «در حال ساخت سرویس ▰▰▱▱ ۴۰٪» message a customer watches while ProvisionAccountJob works.
 *
 * ONE message per order, remembered in `meta.progress_msg` so a queue retry edits it instead of
 * sending another. A trial's tap screen is registered there by TrialScreenCustomer (it already is
 * the waiting message); a purchase gets one sent by the first step. Every call is best-effort:
 * a message Telegram refuses to edit must never fail, or even slow down, provisioning.
 */
final class ProvisionProgress
{
    /** Only a new service the customer is waiting for shows progress — never a renewal, gift or reward. */
    public static function applies(Order $order): bool
    {
        $m = $order->meta ?? [];
        if (in_array($order->type, ['renew', 'migrate'], true)) {
            return false;
        }
        foreach (['add_gb', 'add_days', 'add_users', 'emergency', 'bulk_gift', 'referral_config', 'referral_milestone', 'gift_claim', 'wheel_prize', 'raffle_id', 'admin_gift'] as $k) {
            if (! empty($m[$k])) {
                return false;
            }
        }

        return (bool) ($order->tenant?->bot_token && $order->botUser?->telegram_id);
    }

    /** Show (or move forward) the bar. `$ratio` 0..1; `$step` the plain-words step. */
    public static function step(Order $order, float $ratio, string $step): void
    {
        try {
            if (! self::applies($order)) {
                return;
            }
            $tenant = $order->tenant;
            $chatId = (int) $order->botUser->telegram_id;
            $bot = TelegramSender::bot($tenant);
            if (! $bot) {
                return;
            }
            $isTrial = (bool) ($order->meta['trial'] ?? false);
            $text = Ui::screen(
                $isTrial ? '🎁 تست رایگان در حال آماده‌سازی' : '⏳ در حال ساخت سرویس',
                Ui::bar($ratio),
                $step,
            );

            $id = (int) ($order->meta['progress_msg'] ?? 0);
            if ($id > 0) {
                TelegramSender::send((string) $tenant->id, fn () => $bot->editMessageText(
                    text: $text, chat_id: $chatId, message_id: $id,
                ));

                return;
            }
            [$outcome, $m] = TelegramSender::send((string) $tenant->id, fn () => $bot->sendMessage(text: $text, chat_id: $chatId));
            if ($outcome === 'sent' && ($mid = $m?->message_id ?? null)) {
                $order->stampMeta(['progress_msg' => (int) $mid]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The service is delivered (or the order is dead): take the progress message away. */
    public static function finish(Order $order): void
    {
        try {
            $id = (int) ($order->meta['progress_msg'] ?? 0);
            if ($id <= 0) {
                return;
            }
            $tenant = $order->tenant;
            $chatId = (int) ($order->botUser?->telegram_id ?? 0);
            $bot = $tenant ? TelegramSender::bot($tenant) : null;
            if (! $bot || ! $chatId) {
                return;
            }
            [$outcome] = TelegramSender::send((string) $tenant->id, fn () => $bot->deleteMessage(chat_id: $chatId, message_id: $id));
            if ($outcome !== 'sent') {
                TelegramSender::send((string) $tenant->id, fn () => $bot->editMessageText(
                    text: Ui::screen('✅ سرویس شما آماده شد', Ui::bar(1.0)), chat_id: $chatId, message_id: $id,
                ));
            }
            $order->stampMeta(['progress_msg' => null]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
