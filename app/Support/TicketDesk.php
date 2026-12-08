<?php

namespace App\Support;

use App\Models\Ticket;
use App\Models\TicketMessage;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The two things support does TO a ticket — answer it and close it — written once.
 *
 * An admin answers from the bot (TicketAdminScreen, a canned reply, a channel post, the mini-app).
 * Each of those is the same event: the same row in the thread, the same status change, the same
 * message in the customer's chat with the same «✏️ ادامه گفتگو» button, the same record of which
 * Telegram message it became so a correction can follow it. Kept here, free of any BotContext, so
 * the callers cannot drift into a second set of rules about what a reply is.
 */
final class TicketDesk
{
    /**
     * Record a staff reply on the ticket and deliver it to the customer.
     *
     * @param  array<string, mixed>  $attachment  a photo/file the reply carries (see TicketAttachments)
     * @param  int|null  $authorId  the admin's Telegram id, when an admin typed it
     * @return array{0: TicketMessage, 1: string|null} the recorded message, and a Persian reason when
     *                                                 it was recorded but could not be delivered
     */
    public static function reply(
        Nutgram $bot,
        Ticket $ticket,
        string $reply,
        array $attachment = [],
        ?int $authorId = null,
    ): array {
        $ticket->loadMissing('botUser');

        // Threaded — a reply no longer auto-closes; the ticket stays open for back-and-forth.
        $message = $ticket->post('admin', $reply, $attachment, $authorId);
        $ticket->staffStoppedTyping();

        // Whether the customer actually received it is the only thing the sender wants to know, so it
        // is sent here rather than through a fire-and-forget notice, and the reason Telegram gave is
        // reported rather than a guess at one. See ChatScope for the guess that was wrong for months.
        $text = self::replyText($ticket, $reply);
        $keyboard = self::replyKeyboard($ticket);
        [$failure, $deliveredId] = $message->hasAttachment()
            ? CustomerNotice::deliverFile($bot, $ticket->botUser, $message, $text, $keyboard)
            : CustomerNotice::deliverTracked($bot, $ticket->botUser, $text, $keyboard);
        // Kept so that correcting this reply later corrects the copy in the customer's chat too.
        if ($deliveredId !== null) {
            $message->update(['delivered_message_id' => $deliveredId]);
        }

        return [$message, $failure];
    }

    /** Close the ticket and tell the customer, who otherwise finds out by being ignored. */
    public static function close(Nutgram $bot, Ticket $ticket): void
    {
        $ticket->loadMissing('botUser');
        $ticket->update(['status' => 'closed']);
        CustomerNotice::tell($bot, $ticket->botUser, "🔒 تیکت #{$ticket->id} بسته شد. در صورت نیاز می‌توانید تیکت جدیدی بسازید.");
    }

    /** What a reply looks like in the customer's chat — the same words on first send and on correction. */
    public static function replyText(Ticket $ticket, string $reply): string
    {
        return "💬 پاسخ پشتیبانی (تیکت #{$ticket->id}):"
            .(trim($reply) !== '' ? "\n{$reply}" : '');
    }

    public static function replyKeyboard(Ticket $ticket): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('✏️ ادامه گفتگو', callback_data: "uticket:{$ticket->id}"),
        );
    }
}
