<?php

namespace App\Support;

use SergiX44\Nutgram\Telegram\Types\Keyboard\CopyTextButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * A one-tap "copy this" button (Telegram's copy_text, Bot API 7.11+).
 *
 * Anything the customer has to re-type is a place they give up: a 16-digit card number, a discount
 * code, a crypto address, a tracking number. Several of those were being sent as plain text.
 *
 * Preferred over wrapping the value in <code> tags, for two reasons: it works the same on every
 * client rather than relying on tap-to-copy on the message body, and it needs no parse_mode — so a
 * message that also carries admin-written text cannot be broken (or injected into) by an unescaped
 * angle bracket in that text.
 */
final class CopyButton
{
    /** Telegram's own limit on copy_text. */
    private const MAX = 256;

    /**
     * A copy button for $value, or null when the value is empty or too long for Telegram to carry
     * (a long subscription URI belongs in a <code> block instead — see ConfigDelivery).
     */
    public static function for(string $label, ?string $value): ?InlineKeyboardButton
    {
        $value = trim((string) $value);
        // Counted the way Telegram counts — UTF-16 units — not in code points: a link whose remark
        // carries a raw flag (🇩🇪, four units) under-counted by mb_strlen, and ONE rejected button
        // fails the whole message it sits on.
        if ($value === '' || strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2 > self::MAX) {
            return null;
        }

        return InlineKeyboardButton::make($label, copy_text: CopyTextButton::make($value));
    }

    /** «📋 کپی کد» for a discount/gift code. */
    public static function code(?string $code): ?InlineKeyboardButton
    {
        return self::for('📋 کپی کد تخفیف', $code);
    }

    /** «📋 کپی شماره کارت» — the one people most often mistype. */
    public static function card(?string $number): ?InlineKeyboardButton
    {
        return self::for('📋 کپی شماره کارت', $number);
    }

    /** Add the button to a keyboard as its own row, when there is something to copy. */
    public static function addTo(InlineKeyboardMarkup $kb, ?InlineKeyboardButton $button): void
    {
        if ($button !== null) {
            $kb->addRow($button);
        }
    }

    /**
     * Whether a keyboard has any rows.
     *
     * Nutgram leaves `inline_keyboard` UNINITIALISED until the first addRow(), so reading it
     * directly on a fresh markup throws "must not be accessed before initialization". Callers that
     * build a keyboard conditionally need this to decide whether to send one at all.
     */
    public static function isEmpty(InlineKeyboardMarkup $kb): bool
    {
        return ($kb->inline_keyboard ?? []) === [];
    }
}
