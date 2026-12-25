<?php

namespace App\Bot\Kernel;

use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * A mini-app button exists in a private chat only, and one of them loses the whole message elsewhere.
 *
 * Telegram takes an inline `web_app` button in a chat between a person and the bot and nowhere else.
 * In a group it does not drop the button, it refuses the send: «Bad Request: BUTTON_TYPE_INVALID».
 *
 * Shops run their notifications into a group, and every screen opened from there is drawn there. So
 * an admin who tapped «🔙 منوی اصلی» under a notification, in a shop with a mini app, got nothing:
 * the menu was refused as a photo, then as text, and the tap looked dead.
 *
 * The rule is the API's, not a screen's (the main menu, the account card, a coin invoice and the menu
 * editor all draw such a button), so it is applied where every send passes. The rest of the screen
 * goes out as it is.
 */
final class PrivateOnlyButtons
{
    /**
     * @param  array<string,mixed>  $request
     * @return array<string,mixed>
     */
    public static function normalizeRequest(array $request, Nutgram $bot): array
    {
        try {
            $fields = OutgoingRequest::fields($request);
            if ($fields === null || self::isPrivate($fields['chat_id'] ?? null, $bot)) {
                return $request;
            }

            // The object, or the array a multipart body is decoded to. See ReplyMirror.
            $markup = $fields['reply_markup'] ?? null;
            if ($markup instanceof InlineKeyboardMarkup) {
                $grid = $markup->inline_keyboard ?? [];
            } elseif (is_array($markup) && is_array($markup['inline_keyboard'] ?? null)) {
                $grid = $markup['inline_keyboard'];
            } else {
                return $request;
            }

            $rows = [];
            foreach ($grid as $row) {
                $kept = array_values(array_filter(
                    $row,
                    fn ($button): bool => (is_array($button) ? ($button['web_app'] ?? null) : ($button->web_app ?? null)) === null,
                ));
                if ($kept !== []) {
                    $rows[] = $kept;
                }
            }
            if ($rows === $grid) {
                return $request;
            }

            if ($rows === []) {
                unset($fields['reply_markup']);   // Telegram refuses an empty keyboard
            } elseif ($markup instanceof InlineKeyboardMarkup) {
                $fields['reply_markup'] = new InlineKeyboardMarkup;
                foreach ($rows as $row) {
                    $fields['reply_markup']->addRow(...$row);
                }
            } else {
                $fields['reply_markup'] = ['inline_keyboard' => $rows] + $markup;
            }

            return OutgoingRequest::withFields($request, $fields);
        } catch (Throwable) {
            // A normalizer in the send path must never be the reason a message does not go out.
            return $request;
        }
    }

    /** Is the bot being spoken to one-to-one? An update with no chat counts as one. */
    public static function here(Nutgram $bot): bool
    {
        $type = $bot->chat()?->type;

        return $type === null || ($type instanceof ChatType ? $type->value : (string) $type) === ChatType::PRIVATE->value;
    }

    /** A person's id is positive; a group's or a channel's is negative, or «@name». No target is the current chat. */
    private static function isPrivate(mixed $target, Nutgram $bot): bool
    {
        return $target === null || $target === '' ? self::here($bot) : is_numeric($target) && (int) $target > 0;
    }
}
