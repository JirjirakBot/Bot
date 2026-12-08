<?php

namespace App\Support;

/**
 * A Telegram `@username`, in one shape, checked once.
 *
 * ── Why this is worth a class ───────────────────────────────────────────────────────────────
 *
 * It arrives four ways — «@ali», «ali», «t.me/ali», «https://t.me/ali» — from a customer typing on a
 * phone, and it leaves one way: the bare handle, lower-cased, no `@`, because that is what every
 * supplier's `username` field takes. Every place that normalised it by hand got a slightly different
 * answer, and the difference is a supplier order delivered to nobody.
 *
 * ── The rules are Telegram's own ────────────────────────────────────────────────────────────
 *
 * Five to thirty-two characters, letters, digits and underscores, starting with a letter. A name
 * that fails this is not a name a supplier can be asked about, so it is refused BEFORE the money
 * rather than after — which is the cheapest validation in the whole feature (V12).
 */
final class TelegramUsername
{
    /** Telegram's own rule for a public username. */
    private const PATTERN = '/^[A-Za-z][A-Za-z0-9_]{4,31}$/';

    /** The bare handle, lower-cased and without its `@` — or null when it is not one. */
    public static function normalise(?string $raw): ?string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }

        // A pasted profile link is what a customer copies from the recipient's chat.
        $value = preg_replace('~^(https?://)?(www\.)?(t\.me|telegram\.me|telegram\.dog)/~i', '', $value) ?? $value;
        $value = ltrim(trim($value), '@');
        // Persian and Arabic digits arrive from Persian keyboards, and Telegram accepts neither.
        $value = Num::normalize($value);

        return preg_match(self::PATTERN, $value) === 1 ? strtolower($value) : null;
    }

    public static function isValid(?string $raw): bool
    {
        return self::normalise($raw) !== null;
    }

    /** «@ali» — how a handle is shown back to whoever typed it. */
    public static function display(?string $raw): ?string
    {
        $handle = self::normalise($raw);

        return $handle === null ? null : '@'.$handle;
    }
}
