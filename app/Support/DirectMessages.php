<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\DirectMessage;
use App\Models\Tenant;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * An admin's private message to one customer — «✉️ ارسال پیام» on the customer's card, in the shop's
 * bot or in a reseller's — delivered with a way to answer it.
 *
 * The message used to arrive as a dead end. Now it carries «🎫 پاسخ / تیکت», which opens a ticket
 * in the SAME bot's queue (the context tenant: a reseller's customer answers the reseller, a shop's
 * customer the shop), starting with the admin's own words.
 *
 * The button is offered only where it can work: the shop's ticket queue is switched on — a button
 * into a queue nobody reads is worse than none.
 */
final class DirectMessages
{
    public const HEADER = "✉️ پیام از پشتیبانی:\n━━━━━━━━━━━━━━\n";

    /**
     * Deliver the message; report why it failed.
     *
     * @return string|null a Persian reason, or null on success
     */
    public static function send(Nutgram $bot, Tenant $tenant, BotUser $user, int $authorId, string $body): ?string
    {
        $replyable = Switches::enabled($tenant, 'support_tickets');

        // Written first so the button can name it; removed again if Telegram refuses the message,
        // since nobody will ever tap a button that was never delivered.
        $record = $replyable
            ? DirectMessage::create([
                'tenant_id' => $tenant->id,
                'bot_user_id' => $user->id,
                'author_id' => $authorId,
                'body' => $body,
            ])
            : null;

        $keyboard = $record
            ? InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🎫 پاسخ / تیکت', callback_data: "dmreply:{$record->id}"))
            : null;

        $failure = CustomerNotice::deliver($bot, $user, self::HEADER.$body, $keyboard);
        if ($failure !== null) {
            $record?->delete();
        }

        return $failure;
    }
}
