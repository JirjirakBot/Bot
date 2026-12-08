<?php

namespace App\Bot\Kernel;

use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * A question the bot asks opens the keyboard to answer it (Bot API 10.3 `force_reply` on an inline
 * keyboard).
 *
 * Every wizard step — «نام را بفرستید», «قیمت را بفرستید» — waits for typed text, and every one of them
 * carries «❌ لغو». On a phone the admin read the question, then had to tap the message box before
 * typing; with `force_reply` the client opens the reply field itself, and the inline controls stay.
 *
 * ── Why here and not in StepRenderer ────────────────────────────────────────────────────────
 *
 * Telegram fixes `force_reply` when a keyboard is first sent: «the value of the field can't be changed
 * when the inline keyboard is edited». The same step keyboards are drawn by `editMessageText` as
 * often as by `sendMessage` (StepRenderer::keyboardFor feeds both), so setting it at the source would
 * put it on edits too. This sees the endpoint, and touches only a NEW message, in a private chat,
 * whose keyboard holds the wizard's own «❌ لغو» (`cancel`) — the mark of a question waiting for an
 * answer. Nothing else changes; the routing never looked at replies (TextRouter reads `awaiting`).
 */
final class PromptReply
{
    /** The callback every wizard prompt's cancel button carries (StepRenderer::keyboard). */
    private const MARK = 'cancel';

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public static function normalizeRequest(array $request, string $endpoint): array
    {
        if (! str_ends_with($endpoint, 'sendMessage')) {
            return $request;
        }

        $fields = OutgoingRequest::fields($request);
        $chat = $fields['chat_id'] ?? null;
        // A private chat's id is the user's: positive. Groups and channels are negative, and a
        // reply prompt there would pull the whole room into replying.
        if ($fields === null || ! is_numeric($chat) || (int) $chat <= 0) {
            return $request;
        }

        $markup = $fields['reply_markup'] ?? null;

        if ($markup instanceof InlineKeyboardMarkup) {
            if (! self::asks($markup->inline_keyboard ?? [])) {
                return $request;
            }
            $markup = clone $markup;
            $markup->force_reply = true;
        } elseif (is_array($markup) && isset($markup['inline_keyboard']) && is_array($markup['inline_keyboard'])) {
            if (! self::asks($markup['inline_keyboard'])) {
                return $request;
            }
            $markup['force_reply'] = true;
        } else {
            return $request;
        }

        $fields['reply_markup'] = $markup;

        return OutgoingRequest::withFields($request, $fields);
    }

    /** @param  array<int, mixed>  $rows */
    private static function asks(array $rows): bool
    {
        foreach ($rows as $row) {
            foreach (is_array($row) ? $row : [] as $button) {
                $data = $button instanceof InlineKeyboardButton ? $button->callback_data : (is_array($button) ? ($button['callback_data'] ?? null) : null);
                if ($data === self::MARK) {
                    return true;
                }
            }
        }

        return false;
    }
}
