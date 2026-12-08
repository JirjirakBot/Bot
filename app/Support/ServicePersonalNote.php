<?php

namespace App\Support;

use App\Models\Account;

/**
 * A customer's own free-text note on one of their services — «📝 یادداشت».
 *
 * Not ServiceNote, which is the line the BOT writes into the panel's note field for the operator.
 * And separate from the service's NAME (accounts.meta.label): a name is a short tag drawn on buttons,
 * a note is a sentence the owner keeps for themselves — «گوشی مامان»، «تا آخر ماه تمدید نکن». It lives
 * in accounts.meta.note, is written only by the account's owner, and is shown on their service card
 * (and read-only on the operator's).
 *
 * The text is the customer's, so it is treated as untrusted wherever it is drawn: escaped in an HTML
 * message, and in a plain one stripped of anything the outgoing premium-emoji normalizer would read as
 * markup — a typed `<tg-emoji …>` must not turn the message into HTML behind the screen's back.
 */
final class ServicePersonalNote
{
    public const MAX = 300;

    /** Tidy what was typed: no control characters but newlines, no runs of blank lines, clamped. */
    public static function clean(string $text): string
    {
        return self::clip(self::tidy($text), self::MAX);
    }

    /**
     * Would clean() have to shorten this? Measured on the TIDIED text — the control characters and
     * blank-line runs clean() drops are not text the customer lost, and counting them told somebody
     * their note had been cut when every character they could see was kept.
     */
    public static function wouldClip(string $text): bool
    {
        return self::length(self::tidy($text)) > self::MAX;
    }

    private static function tidy(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/(?![\n\x{200C}\x{200D}])\p{C}/u', '', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * Characters as a reader counts them — grapheme clusters, when intl is there to find them.
     *
     * By code point, «👨‍👩‍👧» is five and a skin-toned thumb two, so a clamp landing inside one left a
     * lone ZWJ or modifier glued to the end of the note. The image ships intl; without it the code
     * point count is still a safe (if slightly stricter) limit.
     */
    private static function length(string $text): int
    {
        if (function_exists('grapheme_strlen') && ($n = grapheme_strlen($text)) !== false && $n !== null) {
            return $n;
        }

        return mb_strlen($text);
    }

    private static function clip(string $text, int $max): string
    {
        if (function_exists('grapheme_substr') && ($cut = grapheme_substr($text, 0, $max)) !== false) {
            return $cut;
        }

        return mb_substr($text, 0, $max);
    }

    /**
     * Keep this text as the account's note. Returns the cleaned note, or null when nothing was left
     * of it (blank, or only control characters) and so nothing was written.
     *
     * Merged into `meta` rather than replacing it, as the name and the Stars record are beside it.
     */
    public static function write(Account $account, string $text): ?string
    {
        $note = self::clean($text);
        if ($note === '') {
            return null;
        }
        $account->update(['meta' => array_merge($account->meta ?? [], ['note' => $note])]);

        return $note;
    }

    /** Take the note off the account. */
    public static function clear(Account $account): void
    {
        $meta = $account->meta ?? [];
        unset($meta['note']);
        $account->update(['meta' => $meta]);
    }

    public static function of(Account $account): ?string
    {
        $note = trim((string) ($account->meta['note'] ?? ''));

        return $note === '' ? null : $note;
    }

    /** For a message sent WITHOUT a parse mode. */
    public static function plain(Account $account): ?string
    {
        $note = self::of($account);

        return $note === null ? null : PremiumEmoji::strip(PremiumEmoji::unescape($note));
    }

    /**
     * For a message sent with parse_mode HTML.
     *
     * Reduced to plain() first, then escaped. Escaping alone is not enough for a typed tag: the
     * outgoing normalizer deliberately turns `&lt;tg-emoji …&gt;` BACK into a tag (PremiumEmoji::
     * unescape — nobody means to show the markup), so an escaped note re-emerged as a live custom
     * emoji of whatever id the customer typed, and an id Telegram does not know takes the whole
     * service card down with it.
     */
    public static function html(Account $account): ?string
    {
        $note = self::plain($account);

        return $note === null ? null : htmlspecialchars($note, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
