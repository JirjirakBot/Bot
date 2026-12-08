<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * The shop's own words for the buttons the bot ships with.
 *
 * «🛒 خرید سرویس» was a constant in `MainMenuLayout::BUTTONS`, which meant a white-label bot could
 * choose which buttons a customer sees, where they sit, what colour they are — and not what they
 * SAY. Every shop's menu read identically, in wording somebody else wrote, and the admin search
 * already promised otherwise («کدام دکمه‌ها در منوی مشتری باشد و با چه نامی»).
 *
 * ── Stored apart from the layout, on purpose ────────────────────────────────────────────────
 *
 * Names live in `branding['menu_labels']`, not inside `main_menu_layout`. «♻️ بازنشانی همه تنظیمات
 * دکمه‌ها» resets order, rows, colour and on/off — it says so — and a seller who has renamed six
 * buttons should not lose that wording to a tap meant to tidy the arrangement.
 *
 * ── Why a rename is a TEXT and not a label ──────────────────────────────────────────────────
 *
 * A stored name may carry `<tg-emoji …>` markup, because an admin can now simply type the premium
 * emoji they want (see MessageHtml::withPremiumEmoji). Nothing here has to know that — PremiumEmoji
 * turns the first tag into the button's icon at the API boundary and reduces the rest to their
 * glyphs — but two things follow from it: the length limit counts what a READER sees rather than
 * characters of markup, and the reply keyboard cannot recognise a tapped button by string equality
 * with what is stored (see ReplyMenu::actionFor).
 */
final class MenuLabels
{
    /**
     * Longest name a button may carry, counted in visible characters.
     *
     * Telegram truncates a long button label rather than refusing it, and a truncated label is a
     * button nobody can read. Matches CustomMenuButtons::MAX_LABEL so both kinds of button behave
     * the same way.
     */
    public const MAX = 40;

    /**
     * This shop's renames, keyed by button id — only the ids the bot actually draws.
     *
     * Filtered against BUTTONS rather than trusted, because these come out of tenant JSON: an id
     * from stored data reaching a keyboard is how a value nobody wrote becomes a `callback_data`.
     *
     * @return array<string, string>
     */
    public static function of(?Tenant $tenant): array
    {
        $raw = $tenant?->branding['menu_labels'] ?? [];
        $out = [];

        foreach (is_array($raw) ? $raw : [] as $id => $label) {
            if (! is_string($id) || ! isset(MainMenuLayout::BUTTONS[$id]) || ! is_string($label)) {
                continue;
            }
            $label = self::clean($label);
            if ($label !== null) {
                $out[$id] = $label;
            }
        }

        return $out;
    }

    /** What this shop calls one built-in button — its own name for it, or the shipped one. */
    public static function label(?Tenant $tenant, string $id): string
    {
        return self::of($tenant)[$id] ?? (MainMenuLayout::BUTTONS[$id] ?? $id);
    }

    /** Has the seller written their own name for this button? */
    public static function isRenamed(?Tenant $tenant, string $id): bool
    {
        return isset(self::of($tenant)[$id]);
    }

    /**
     * Rename one button, or hand it back its shipped name.
     *
     * A reset REMOVES the override rather than writing the default into it — the same rule the bot's
     * editable texts follow, so an improved shipped wording still reaches every shop that never
     * renamed that button.
     */
    public static function set(Tenant $tenant, string $id, ?string $label): void
    {
        if (! isset(MainMenuLayout::BUTTONS[$id])) {
            return;
        }

        $labels = self::of($tenant);
        $clean = $label === null ? null : self::clean($label);

        if ($clean === null) {
            unset($labels[$id]);
        } else {
            $labels[$id] = $clean;
        }

        $branding = $tenant->branding ?? [];
        $branding['menu_labels'] = $labels;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * A name reduced to what a button can carry, or null when nothing usable is left.
     *
     * Newlines collapse to spaces — a label pasted from elsewhere brings one along, and a button
     * label with a line break in it is a button label with a space in it. Collapsing runs over the
     * markup too, which is safe: the only whitespace a generated `<tg-emoji …>` tag contains is the
     * single space after its name, and the tag pattern accepts exactly that.
     */
    public static function clean(string $label): ?string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', $label));

        return $label === '' ? null : PremiumEmoji::truncate($label, self::MAX);
    }
}
