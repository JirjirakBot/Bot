<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\TicketMessage;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Telling a customer what somebody decided about their payment.
 *
 * Every send here is wrapped, because the customer on the other end may have blocked the bot, deleted
 * the chat, or never started it — and none of those must abort the decision that was being recorded.
 * A refund that half-applied because the «your payment was rejected» message failed is a worse
 * outcome than a customer who is not told.
 *
 * `editReview` edits the reviewer's own message rather than sending a new one: a receipt queue that
 * grows a second copy of every payment as it is decided becomes unusable within a day. It tries the
 * caption first and falls back to the text, because a receipt can arrive as a photo or as a document
 * and the reviewer's message is whichever it was.
 */
final class CustomerNotice
{
    /**
     * Re-render the reviewer's own message in place.
     *
     * Caption first, text second, because a receipt arrives as a photo or as a document and the
     * reviewer's message is whichever it was. `$parseMode` is needed now that the decision keeps the
     * whole receipt with it: that caption is HTML, and sending it without the parse mode would print
     * the tags at the reviewer.
     */
    public static function editReview(Nutgram $bot, string $text, ?string $parseMode = null, ?InlineKeyboardMarkup $keyboard = null): void
    {
        // `$keyboard` is what stays under the decided message (a receipt keeps «👤 مشتری»); without
        // one, Telegram drops the keyboard with the edit, which is what a decision has always done.
        try {
            $bot->editMessageCaption(caption: $text, parse_mode: $parseMode, reply_markup: $keyboard);
        } catch (Throwable $e) {
            try {
                $bot->editMessageText(text: $text, parse_mode: $parseMode, reply_markup: $keyboard);
            } catch (Throwable) {
            }
        }
    }

    public static function tellBuyer(Nutgram $bot, ?Order $order, string $text): void
    {
        self::tell($bot, $order?->botUser, $text);
    }

    public static function tell(Nutgram $bot, ?BotUser $user, string $text, ?InlineKeyboardMarkup $keyboard = null): void
    {
        self::deliver($bot, $user, $text, $keyboard);
    }

    /**
     * The same send, but the caller is told WHY it failed — null when it arrived.
     *
     * Written for the two places an admin is waiting on the answer: a ticket reply and a direct
     * message to a customer. Both used to report every failure as «the customer has probably blocked
     * the bot», which is a guess, and for months it was the wrong one — the real reason was a forum
     * topic id inherited from the admin's own group (see ChatScope). A wrong explanation is worse than
     * none: the one person who could have reported the bug was told there was nothing to report.
     *
     * @return string|null a Persian reason, or null on success
     */
    public static function deliver(Nutgram $bot, ?BotUser $user, string $text, ?InlineKeyboardMarkup $keyboard = null): ?string
    {
        return self::deliverTracked($bot, $user, $text, $keyboard)[0];
    }

    /**
     * deliver(), also returning the id Telegram gave the message in the customer's chat — kept by a
     * ticket reply so correcting the reply can correct that copy too. See correct().
     *
     * @return array{0: string|null, 1: int|null} [a Persian reason or null, the delivered message id]
     */
    public static function deliverTracked(Nutgram $bot, ?BotUser $user, string $text, ?InlineKeyboardMarkup $keyboard = null): array
    {
        if (! $user?->telegram_id) {
            return ['شناسهٔ تلگرام این کاربر ثبت نشده است.', null];
        }

        try {
            $sent = $bot->sendMessage(
                text: $text,
                chat_id: $user->telegram_id,
                reply_markup: $keyboard,
            );

            return [null, $sent?->message_id !== null ? (int) $sent->message_id : null];
        } catch (Throwable $e) {
            report($e);

            return [self::reason($e->getMessage()), null];
        }
    }

    /**
     * deliver(), for a ticket message that carries a photo or file: the file goes out with the text
     * as its caption.
     *
     * @return array{0: string|null, 1: int|null} [a Persian reason or null, the delivered message id]
     */
    public static function deliverFile(Nutgram $bot, ?BotUser $user, TicketMessage $message, string $caption, ?InlineKeyboardMarkup $keyboard = null): array
    {
        if (! $user?->telegram_id) {
            return ['شناسهٔ تلگرام این کاربر ثبت نشده است.', null];
        }

        try {
            $sent = TicketAttachments::deliver($bot, $user->telegram_id, $message, $caption, $keyboard);

            return [null, $sent?->message_id !== null ? (int) $sent->message_id : null];
        } catch (Throwable $e) {
            report($e);

            return [self::reason($e->getMessage()), null];
        }
    }

    /**
     * Rewrite the copy of a ticket reply the customer already received.
     *
     * The caption when the reply carried a file, the text otherwise.
     * «message is not modified» is success: the copy already says this.
     *
     * `$marker` («✏️ ویرایش شد») goes at the end and survives any cut a caption needs.
     *
     * @return string|null a Persian reason, or null when the copy now matches
     */
    public static function correct(Nutgram $bot, ?BotUser $user, TicketMessage $message, string $text, ?InlineKeyboardMarkup $keyboard = null, string $marker = ''): ?string
    {
        if (! $user?->telegram_id || ! $message->delivered_message_id) {
            return 'نسخهٔ ارسال‌شده‌ای از این پاسخ ثبت نشده است.';
        }
        // A round video carries no caption — its words went out as a separate message before it (see
        // TicketAttachments::send), and the id kept is the video's. editMessageCaption on it can only
        // fail with Telegram's «there is no caption in the message to edit», so say what is true.
        if ($message->attachment_type === 'video_note') {
            return 'ویدیو مسیج متنی همراه خود ندارد؛ متن اصلاح‌شده فقط در تیکت و مینی‌اپ دیده می‌شود.';
        }

        try {
            if ($message->hasAttachment()) {
                $bot->editMessageCaption(chat_id: $user->telegram_id, message_id: $message->delivered_message_id, caption: TicketAttachments::caption($text, $marker), reply_markup: $keyboard);
            } else {
                $bot->editMessageText(text: $text.$marker, chat_id: $user->telegram_id, message_id: $message->delivered_message_id, reply_markup: $keyboard);
            }

            return null;
        } catch (Throwable $e) {
            if (str_contains(mb_strtolower($e->getMessage()), 'message is not modified')) {
                return null;
            }
            report($e);

            return self::reason($e->getMessage());
        }
    }

    /**
     * A Telegram refusal as something the seller can act on.
     *
     * «Blocked» is claimed only when Telegram actually says so. Everything else is quoted, because an
     * unrecognised refusal is exactly the case where a guess costs the most: it is either a bug in
     * this application or something only the seller can fix, and both need the words Telegram used.
     */
    public static function reason(string $error): string
    {
        $lower = mb_strtolower($error);

        return match (true) {
            str_contains($lower, 'blocked by the user') => 'کاربر ربات را بلاک کرده است.',
            str_contains($lower, 'user is deactivated') => 'حساب تلگرام این کاربر حذف/غیرفعال شده است.',
            str_contains($lower, 'chat not found') => 'ربات به این کاربر دسترسی ندارد (هنوز ربات را استارت نکرده است).',
            str_contains($lower, "can't initiate conversation") => 'کاربر هنوز ربات را استارت نکرده است.',
            // A Premium user can refuse voice notes in their privacy settings; Telegram says so by name.
            str_contains($lower, 'voice_messages_forbidden') => 'کاربر دریافت پیام صوتی را در تنظیمات تلگرامش بسته است؛ پاسخ را متنی یا به‌صورت فایل بفرستید.',
            default => 'خطای تلگرام: '.mb_substr($error, 0, 120),
        };
    }
}
