<?php

namespace App\Support;

use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;

/**
 * «📚 دکمهٔ کانال آموزش» — one link button under every message that hands a customer their service.
 *
 * «میشه دکمه شیشه‌ای بزاریم زیر هر سرویسی که بعد از خرید مشتری براش ارسال میشه و مستقیم وارد کانال
 * آموزش بشه؟» A seller's install guides live in their Telegram channel, and the one moment a buyer is
 * certainly looking is the message with their link and QR in it. «📎 پیام پس از تحویل» can already
 * carry a channel button, but as a separate message AFTER the delivery — under the configs it is one
 * scroll away, and a resend («دریافت لینک») never carries it. This rides ON the link's own message:
 * the subscription QR, each config QR, the config list, a config file — every delivery, resends and
 * gift claims included, since they all go through ConfigDelivery.
 *
 * ── Storage ─────────────────────────────────────────────────────────────────────────────────
 *
 *   switch    `tenants.switches['tutorial_button']` — OFF by default (Switches::OFF_BY_DEFAULT):
 *             a button appearing under every shop's configs overnight is not a change to make for them.
 *   content   `tenants.branding['tutorial_button']` = {url, label}. Kept when the switch goes off, so
 *             turning it back on needs no retyping. On with no link draws nothing.
 *
 * ── A reseller's bot uses its OWN setting, never the parent's ──────────────────────────────
 *
 * A white-label bot exists so its customers see the reseller's brand; a button into the parent
 * shop's channel would hand them straight to the seller above. A reseller who wants the parent's
 * channel can paste its link on their own screen.
 */
final class TutorialButton
{
    public const SWITCH = 'tutorial_button';

    /** The branding key of {url, label}. */
    public const KEY = 'tutorial_button';

    public const DEFAULT_LABEL = '📚 کانال آموزش';

    /** A full-width row of its own — long enough for «📚 آموزش اتصال در کانال ما», short enough to read. */
    public const LABEL_MAX = 40;

    /** The button, or null when the shop has it off or has no link — nothing is drawn then. */
    public static function button(?Tenant $tenant): ?InlineKeyboardButton
    {
        if ($tenant === null || ! Switches::enabled($tenant, self::SWITCH)) {
            return null;
        }
        $url = self::url($tenant);

        return $url === null ? null : InlineKeyboardButton::make(self::label($tenant), url: $url);
    }

    /** The saved link, re-validated on the way out: a hand-edited blob must not take a delivery down. */
    public static function url(Tenant $tenant): ?string
    {
        $raw = ($tenant->branding[self::KEY] ?? [])['url'] ?? null;

        return is_string($raw) ? self::parse($raw) : null;
    }

    public static function label(Tenant $tenant): string
    {
        $label = trim((string) (($tenant->branding[self::KEY] ?? [])['label'] ?? ''));

        return $label !== '' ? $label : self::DEFAULT_LABEL;
    }

    /** Has the seller set their own wording? */
    public static function hasOwnLabel(Tenant $tenant): bool
    {
        return trim((string) (($tenant->branding[self::KEY] ?? [])['label'] ?? '')) !== '';
    }

    /**
     * A Telegram link the seller may give, normalised to https://t.me/…, or null.
     *
     * `@channel`, `t.me/channel`, `https://telegram.me/channel`, a private invite (`t.me/+hash`,
     * `t.me/joinchat/hash`) or one pinned post (`t.me/channel/12`) — the button opens the tutorial
     * channel, so a link to anywhere else is refused rather than stored.
     */
    public static function parse(string $raw): ?string
    {
        $value = trim(Num::normalize($raw));
        if (preg_match('/^@([A-Za-z][A-Za-z0-9_]{3,31})$/', $value, $m)) {
            return 'https://t.me/'.$m[1];
        }

        // Only the shapes a URL button accepts and that open a channel: a public channel, one of its
        // posts, or a private invite. The button rides on the delivery message itself, so a link
        // Telegram rejects (BUTTON_URL_INVALID — `t.me/addstickers/x`, `t.me/a/b/c`) would fail the
        // very message that carries the customer's config.
        $value = preg_replace('#^(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me)/#i', '', $value, 1, $count);
        if ($count !== 1) {
            return null;
        }
        if (preg_match('#^(\+[A-Za-z0-9_-]{8,}|joinchat/[A-Za-z0-9_-]{8,})$#', $value, $m)
            || preg_match('#^([A-Za-z][A-Za-z0-9_]{3,31}(?:/\d{1,10})?)$#', $value, $m)) {
            return 'https://t.me/'.$m[1];
        }

        return null;
    }

    /**
     * The label as stored: one line, clipped, and empty means «the default».
     *
     * @return string|null null when the typed text is empty after cleaning
     */
    public static function cleanLabel(string $raw): ?string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', $raw));

        return $label === '' ? null : mb_substr($label, 0, self::LABEL_MAX);
    }

    /**
     * Merge a change into {url, label} and save it. A null value removes that field.
     *
     * @param  array{url?:?string, label?:?string}  $patch
     */
    public static function save(Tenant $tenant, array $patch): void
    {
        $branding = $tenant->branding ?? [];
        $current = is_array($branding[self::KEY] ?? null) ? $branding[self::KEY] : [];
        $next = array_filter(array_merge($current, $patch), fn ($v) => $v !== null && $v !== '');

        if ($next === []) {
            unset($branding[self::KEY]);
        } else {
            $branding[self::KEY] = $next;
        }
        $tenant->update(['branding' => $branding]);
    }

    /** One line for the settings screens. */
    public static function summary(Tenant $tenant): string
    {
        $url = self::url($tenant);
        if ($url === null) {
            return 'لینکی تنظیم نشده';
        }

        return self::label($tenant).' ← '.preg_replace('#^https://#', '', $url);
    }
}
