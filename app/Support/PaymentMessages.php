<?php

namespace App\Support;

use App\Models\BotMessageExpiry;
use App\Models\Payment;
use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use Throwable;

/**
 * «🧹 حذف خودکار پیام‌های پرداخت» — the invoice messages a shop wants gone from its customers' chats.
 *
 * A card-to-card invoice is the seller's personal card number and name, sitting in the customer's
 * chat for as long as the chat exists — screenshotted, forwarded, and read by whoever borrows the
 * phone. A pay link is a live URL to the shop's merchant account. Neither is worth keeping once the
 * customer has paid (or plainly is not going to), so a shop may have the bot delete them after N hours.
 *
 * Only the CUSTOMER'S copy is recorded: the invoice screen, the Stars invoice and the «رسید دریافت
 * شد» acknowledgement. The receipt the admins review lives in their chats, on messages this class
 * never sees, so deleting a customer's invoice cannot touch a payment still waiting for approval.
 *
 * Telegram lets a bot delete its own messages for 48 hours and no longer, which is why the setting
 * stops at 47: a longer delay would be a promise the sweep cannot keep. Off by default — it changes
 * what customers find in their chat, and a shop has to choose that.
 */
final class PaymentMessages
{
    /** The longest delay the sweep can honour: Telegram refuses deletes after 48h. */
    public const MAX_HOURS = 47;

    /** What «روشن» starts at when a shop has never chosen a number. */
    public const DEFAULT_HOURS = 24;

    /** After this the row is closed without trying — Telegram would refuse. */
    public const TELEGRAM_LIMIT_HOURS = 48;

    /** Is auto-delete switched on for this shop? */
    public static function enabled(Tenant $tenant): bool
    {
        return (bool) ($tenant->branding['paymsg_delete'] ?? false);
    }

    /** The configured delay, clamped to what Telegram allows. */
    public static function hours(Tenant $tenant): int
    {
        $hours = (int) ($tenant->branding['paymsg_hours'] ?? self::DEFAULT_HOURS);

        return max(1, min(self::MAX_HOURS, $hours ?: self::DEFAULT_HOURS));
    }

    /** Is a typed number an acceptable delay? */
    public static function validHours(?int $hours): bool
    {
        return $hours !== null && $hours >= 1 && $hours <= self::MAX_HOURS;
    }

    /** The message id of whatever a Nutgram send returned, or null. */
    public static function idOf(mixed $sent): ?int
    {
        return $sent instanceof Message && $sent->message_id ? (int) $sent->message_id : null;
    }

    /** Margin under Telegram's 48 hours for the sweep's own cadence (every ten minutes) and backlog. */
    private const SWEEP_MARGIN_MINUTES = 30;

    /**
     * Would a delete of THIS message, due `hours()` from now, land past Telegram's 48-hour window?
     *
     * The invoice is edited into the message the customer tapped, and Telegram's window runs from
     * when that message was first SENT, not from the edit. A menu opened two days ago and navigated
     * to the checkout today was the invoice nobody could ever delete: the sweep got «message can't be
     * deleted», closed the row, and the card number stayed in the chat for good. When this answers
     * yes the invoice goes out as a new message instead, whose clock starts now.
     *
     * `$sentAt` is the tapped message's `date` (0 when Telegram no longer shows it to the bot —
     * old by definition). Null means «not known», and keeps the in-place edit.
     */
    public static function tooOldToDelete(Tenant $tenant, ?int $sentAt): bool
    {
        if ($sentAt === null || ! self::enabled($tenant)) {
            return false;
        }
        $deadline = $sentAt + self::TELEGRAM_LIMIT_HOURS * 3600 - self::SWEEP_MARGIN_MINUTES * 60;

        return $sentAt <= 0 || now()->timestamp + self::hours($tenant) * 3600 >= $deadline;
    }

    /**
     * The customer tapped a button on this message, so the screen on it is about to be replaced.
     *
     * Every button on a recorded invoice is either a copy button (no callback) or one that edits the
     * message into another screen — «❌ انصراف» into the order, «🔙 بازگشت» into the menu. From then
     * on the message is the customer's CURRENT screen, not a payment message, and deleting it N hours
     * later deleted whatever they had navigated to since: their services, a config link, the menu.
     * The card number left with the edit, so there is nothing left to delete. Recording it again
     * (paying from the same message) reopens the row — remember() runs after this.
     */
    public static function replaced(Tenant $tenant, int|string|null $chatId, ?int $messageId): void
    {
        if (! $chatId || ! $messageId || ! self::enabled($tenant)) {
            return;
        }

        try {
            BotMessageExpiry::acrossTenants()
                ->where('tenant_id', $tenant->id)
                ->where('chat_id', (int) $chatId)
                ->where('message_id', $messageId)
                ->whereNull('done_at')
                ->update(['done_at' => now(), 'outcome' => 'replaced']);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The shop switched the feature off: nothing still waiting is deleted, now or after a later «on».
     *
     * Left open, those rows sat until the 48-hour close and were swept the moment the shop switched
     * back on — messages the tap hook (see replaced()) had stopped watching while it was off, so
     * possibly no longer invoices at all.
     */
    public static function abandonPending(Tenant $tenant): void
    {
        BotMessageExpiry::acrossTenants()
            ->where('tenant_id', $tenant->id)
            ->whereNull('done_at')
            ->update(['done_at' => now(), 'outcome' => 'off']);
    }

    /**
     * Note a payment message for later deletion — only when the shop asked for it.
     *
     * Never throws: this runs in the middle of taking somebody's money, and a bookkeeping failure
     * here must not cost the customer their invoice. The same message may be recorded twice (the
     * invoice screen is edited in place, so paying again reuses it); the clock restarts, because the
     * message the customer is looking at is the new invoice, not the old one.
     */
    public static function remember(Tenant $tenant, int|string|null $chatId, ?int $messageId, ?Payment $payment = null, string $kind = 'invoice'): void
    {
        if (! $chatId || ! $messageId || ! self::enabled($tenant)) {
            return;
        }

        try {
            $row = BotMessageExpiry::acrossTenants()->firstOrNew([
                'tenant_id' => $tenant->id,
                'chat_id' => (int) $chatId,
                'message_id' => $messageId,
            ]);
            $row->fill([
                'payment_id' => $payment?->id,
                'kind' => mb_substr($kind, 0, 24),
                'attempts' => 0,
                'done_at' => null,
                'outcome' => null,
            ]);
            $row->created_at = now();
            $row->save();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
