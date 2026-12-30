<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * The shop's own support contact, as something a customer can tap.
 *
 * `branding['support']` has been collected for a long time — the setup checklist asks for it and the
 * mini-app shows it — and the BOT never once put it in front of a customer. So a seller who wanted to
 * answer people in their own DMs instead of running a ticket queue had typed the id in, seen it
 * ticked off the checklist, and had no way to show it to anybody: «some one no need to use ticket…
 * want just add support telegram id show to customer».
 *
 * ── Three shapes arrive in that field, and only two can be a link ───────────────────────────
 *
 * A seller types whatever they have: `@shop_support`, a bare `shop_support`, a pasted
 * `https://t.me/shop_support`, or — often — their numeric Telegram id. The first three are the same
 * username and become one `t.me` URL. A numeric id cannot: `tg://user?id=…` only resolves for a
 * client that has already seen that user, so an inline button built on it is a button that opens
 * nothing for most people. Those are shown as text to copy instead, which is the honest version of
 * the same thing.
 *
 * A group or channel invite (`t.me/+AbC…`, `t.me/joinchat/…`) is kept whole rather than parsed into a
 * username, because the part after the slash is an invite hash and not a name.
 */
final class SupportContact
{
    /** Telegram's own rule: 5–32 of [A-Za-z0-9_], not starting with a digit. */
    private const USERNAME = '/^[A-Za-z][A-Za-z0-9_]{4,31}$/';

    /**
     * The raw value typed in THIS bot, trimmed; '' when none is set.
     *
     * Never the parent shop's in a reseller's bot: the reseller answers their own customers and types
     * their own id on «🆘 آیدی پشتیبانی». Reading the parent's printed the main shop's account to the
     * customers of a white-label bot, whatever the reseller had typed, and an empty one stays empty for
     * the same reason.
     */
    public static function raw(Tenant $tenant): string
    {
        return trim((string) ($tenant->branding['support'] ?? ''));
    }

    public static function isSet(Tenant $tenant): bool
    {
        return self::raw($tenant) !== '';
    }

    /**
     * A URL a button can carry, or null when the value cannot be one.
     *
     * Null is not a failure to report: a numeric id is a perfectly good answer to «who do I contact»,
     * it just is not a link. See text().
     */
    public static function url(Tenant $tenant): ?string
    {
        $value = self::raw($tenant);

        if ($value === '') {
            return null;
        }

        // An invite link (or any t.me URL) is already the answer — do not take it apart.
        if (preg_match('#^(https?://)?(t\.me|telegram\.me)/#i', $value)) {
            return str_starts_with(strtolower($value), 'http') ? $value : 'https://'.ltrim($value, '/');
        }

        $handle = ltrim($value, '@');

        return preg_match(self::USERNAME, $handle) === 1 ? 'https://t.me/'.$handle : null;
    }

    /**
     * How the contact reads in a message — «@shop_support» or a bare numeric id.
     *
     * Used for the shops whose value is not linkable, and in the admin screen so the seller sees
     * exactly what they typed rather than a tidied version of it.
     */
    public static function label(Tenant $tenant): string
    {
        $value = self::raw($tenant);

        if ($value === '') {
            return '—';
        }

        // A username is shown with the @ whether or not they typed one; anything else as-is.
        $handle = ltrim($value, '@');

        return preg_match(self::USERNAME, $handle) === 1 ? '@'.$handle : $value;
    }

    /** Is the shop offering a direct contact at all: switched on AND actually filled in. */
    public static function offered(Tenant $tenant): bool
    {
        return Switches::enabled($tenant, 'support_direct') && self::isSet($tenant);
    }
}
