<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * How a shop wants its panel usernames BUILT — the shape of «ali_6788755», chosen per shop.
 *
 * ServiceUsername answers «what is this subscription called»; this answers «according to whom». The
 * two were one thing while there was exactly one answer, and the single answer was a good default
 * that is nonetheless wrong for three kinds of shop:
 *
 *  - one whose panel is shared with a partner, where a customer's Telegram id on every row is more
 *    than it wants to hand over;
 *  - one selling to people who never type a latin name, for whom the naming step is a toll gate that
 *    ends in the fallback anyway;
 *  - one that wants its panel to read as inventory (`vpn_…`) rather than as a list of people.
 *
 * So the style is a setting, and the four things that vary with it are named here: what the base is,
 * whether the Telegram id is appended, whether a token is, and — the one with a visible consequence —
 * whether the buyer is ASKED for a name at all. A style that cannot use a name must not make somebody
 * type one; `asksName()` is what BuyScreen reads to skip the step.
 *
 * ── Why the tokens are derived and not random ───────────────────────────────────────────────
 *
 * `prefix_token` and `token` look random and are not: see ServiceUsername::token(). A provisioning
 * job that fails after writing its account row recomputes the name on retry, and a genuinely random
 * one would compute a DIFFERENT name the second time — leaving the account the first attempt created
 * orphaned on the panel, paid for and belonging to nobody. Deriving the token from the order makes it
 * stable for as long as the order exists, which is exactly as long as it needs to be.
 */
final class UsernameStyle
{
    /** The buyer's own name for the service, then their Telegram id. The default since naming exists. */
    public const NAME_ID = 'name_id';

    /** The buyer's name alone — nothing about them leaves this bot. */
    public const NAME_ONLY = 'name_only';

    /** The shop's prefix, then the buyer's Telegram id: the panel reads as inventory, still attributable. */
    public const PREFIX_ID = 'prefix_id';

    /** The shop's prefix, then a token derived from the order. Attributable only from this bot. */
    public const PREFIX_TOKEN = 'prefix_token';

    /** A token and nothing else. */
    public const TOKEN = 'token';

    /** `u42o1337` — the scheme this bot used before names, kept for shops whose panel notes rely on it. */
    public const USER_ORDER = 'user_order';

    /**
     * The shop's prefix (optional), then a random tail of letters and numbers — «vpn_k3x9q2m7».
     *
     * Random for real, unlike `prefix_token`: generated ONCE per order and kept on the order
     * (meta.username_random), so a provisioning retry reads it back instead of rolling a new one.
     */
    public const RANDOM = 'random';

    /** The shop's prefix, then a zero-padded running number — «vpn_0042». Kept on the order too. */
    public const SEQUENTIAL = 'sequential';

    public const DEFAULT = self::NAME_ID;

    /** «🎲 تصادفی»: how long the random tail may be, and what it is until a seller says otherwise. */
    public const RANDOM_MIN = 4;

    public const RANDOM_MAX = 12;

    public const RANDOM_DEFAULT = 8;

    /** «🔢 ترتیبی»: how many places the number is padded to. */
    public const PAD_MIN = 1;

    public const PAD_MAX = 10;

    public const PAD_DEFAULT = 4;

    /** Fallback prefix when a shop has neither set one nor a brand name with latin characters in it. */
    public const FALLBACK_PREFIX = 'srv';

    /**
     * key => [label, what it looks like, does it need the buyer's name].
     *
     * The example is written with `{p}` for the shop's own prefix rather than a made-up one, so the
     * picker shows the seller the name their own shop would produce.
     *
     * @var array<string, array{0:string,1:string,2:bool}>
     */
    public const STYLES = [
        self::NAME_ID => ['نام مشتری + آیدی عددی', 'ali_6788755', true],
        self::NAME_ONLY => ['فقط نام مشتری', 'ali', true],
        self::PREFIX_ID => ['پیشوند فروشگاه + آیدی عددی', '{p}_6788755', false],
        self::PREFIX_TOKEN => ['پیشوند فروشگاه + کد یکتا', '{p}_7f3a9c', false],
        self::TOKEN => ['فقط کد یکتا (بی‌نام)', '7f3a9c2b', false],
        self::USER_ORDER => ['آیدی کاربر و سفارش', 'u42o1337', false],
        // Their examples are drawn from this shop's own settings (length, padding, next number); see
        // example() — the strings here are only what an unconfigured shop would see.
        self::RANDOM => ['🎲 تصادفی', '{p}_k3x9q2m7', false],
        self::SEQUENTIAL => ['🔢 ترتیبی', '{p}_0001', false],
    ];

    /** Every style that exists. */
    public static function all(): array
    {
        return array_keys(self::STYLES);
    }

    public static function supported(string $style): bool
    {
        return isset(self::STYLES[$style]);
    }

    /**
     * This shop's style — its own, else the seller's above it, else the default.
     *
     * A reseller sells the parent's plans onto the PARENT's panels, so the parent's naming is the one
     * its panel rows have to be consistent with; inheriting rather than defaulting is what keeps one
     * panel from carrying two conventions. A reseller that sets its own still wins, because a
     * white-label shop with its own prefix is a thing somebody will want.
     */
    public static function of(?Tenant $tenant): string
    {
        if (! $tenant) {
            return self::DEFAULT;
        }

        $own = ($tenant->branding ?? [])['username_style'] ?? null;
        if (is_string($own) && self::supported($own)) {
            return $own;
        }

        $parent = $tenant->parent_tenant_id
            ? (($tenant->parent?->branding ?? [])['username_style'] ?? null)
            : null;

        return is_string($parent) && self::supported($parent) ? $parent : self::DEFAULT;
    }

    /** Does this shop's style put the buyer's chosen name in the username? */
    public static function asksName(?Tenant $tenant): bool
    {
        return self::STYLES[self::of($tenant)][2];
    }

    public static function label(string $style): string
    {
        return self::STYLES[$style][0] ?? $style;
    }

    /**
     * The prefix the `prefix_*` styles build on: what the shop set, else its brand, else a constant.
     *
     * Slugged through ServiceUsername so a prefix typed in Persian — or one with a space in it —
     * cannot reach a panel that refuses it. The brand fallback is why most shops never set this: a
     * store called «VPN Land» already produces `vpn_land_…` without being asked.
     */
    public static function prefix(?Tenant $tenant): string
    {
        $b = $tenant?->branding ?? [];

        return ServiceUsername::slug($b['username_prefix'] ?? null)
            ?? ServiceUsername::slug($b['name'] ?? null)
            ?? ServiceUsername::slug($tenant?->name)
            ?? self::FALLBACK_PREFIX;
    }

    /**
     * The example for one style, with this shop's real prefix in it.
     *
     * The two configurable styles are drawn from their settings rather than a fixed string: «🎲» at
     * the chosen length and with or without the prefix, «🔢» with the chosen padding and the number
     * the NEXT service will actually get — which is the one thing a seller switching to it asks.
     */
    public static function example(?Tenant $tenant, string $style): string
    {
        if ($style === self::RANDOM) {
            $tail = substr('k3x9q2m7ab4z', 0, self::randomLength($tenant));

            return self::randomPrefixed($tenant) ? self::prefix($tenant).'_'.$tail : $tail;
        }
        if ($style === self::SEQUENTIAL) {
            $next = (int) (self::settingsSource($tenant)?->username_seq ?? 0) + 1;

            return self::prefix($tenant).'_'.str_pad((string) $next, self::padding($tenant), '0', STR_PAD_LEFT);
        }

        return str_replace('{p}', self::prefix($tenant), self::STYLES[$style][1] ?? '');
    }

    /**
     * The shop whose naming settings apply — its own when it chose a style, else the seller above it.
     *
     * The same inheritance as of(), extended to the knobs that come with a style: a reseller bot on
     * its parent's «🔢 ترتیبی» numbers its services from the PARENT's counter at the parent's padding,
     * because the names land on the parent's panels and two counters would hand out one name twice.
     */
    public static function settingsSource(?Tenant $tenant): ?Tenant
    {
        if (! $tenant) {
            return null;
        }
        $own = ($tenant->branding ?? [])['username_style'] ?? null;
        if (is_string($own) && self::supported($own)) {
            return $tenant;
        }

        return $tenant->parent_tenant_id && $tenant->parent ? $tenant->parent : $tenant;
    }

    /** «🎲»: characters in the random tail, 4–12. */
    public static function randomLength(?Tenant $tenant): int
    {
        $raw = (self::settingsSource($tenant)?->branding ?? [])['username_random']['length'] ?? self::RANDOM_DEFAULT;

        return max(self::RANDOM_MIN, min(self::RANDOM_MAX, (int) $raw));
    }

    /** «🎲»: is the shop's prefix put in front of the random tail? On unless switched off. */
    public static function randomPrefixed(?Tenant $tenant): bool
    {
        return (bool) ((self::settingsSource($tenant)?->branding ?? [])['username_random']['prefix'] ?? true);
    }

    /** «🔢»: places the running number is padded to, 1–10. */
    public static function padding(?Tenant $tenant): int
    {
        $raw = (self::settingsSource($tenant)?->branding ?? [])['username_seq']['padding'] ?? self::PAD_DEFAULT;

        return max(self::PAD_MIN, min(self::PAD_MAX, (int) $raw));
    }

    /** Store one of the two styles' knobs: `username_random.length|prefix`, `username_seq.padding`. */
    public static function setOption(Tenant $tenant, string $group, string $key, int|bool $value): void
    {
        $branding = $tenant->branding ?? [];
        $current = is_array($branding[$group] ?? null) ? $branding[$group] : [];
        $branding[$group] = array_merge($current, [$key => $value]);
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }
}
