<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * Buttons the SHOP invents — «کانال ما», «قوانین», «سایت» — beside the eleven the bot ships with.
 *
 * `MainMenuLayout::BUTTONS` is a closed registry, and it has to be: every id in it is a screen this
 * application knows how to draw, and an id from tenant data reaching a `callback_data` is how a
 * crafted button becomes a route nobody wrote. So custom buttons are not added to that list. They get
 * their own namespace (`c_1`, `c_2`, …), and every place that validates an id is told which custom
 * ids the shop currently has — one extra argument rather than a hole in the guard.
 *
 * Two kinds, and no third:
 *
 *  • **url** — opens a link. This is what nine out of ten shops want it for: a channel, a site, a
 *    tutorial. Telegram renders it as a link button; nothing round-trips through the bot.
 *  • **text** — sends a message the seller wrote. «شرایط و قوانین», «آموزش اتصال». Answered by one
 *    callback (`cbtn:{id}`) that looks the text up rather than carrying it, because callback data is
 *    64 bytes and a paragraph is not.
 *
 * A third kind — «open a screen» — is deliberately absent: the screens the bot has are already in the
 * built-in list, and inventing an id that maps to one of them would be a second, worse way to do what
 * the layout editor already does.
 */
final class CustomMenuButtons
{
    /** Every id starts with this, so a custom button can never collide with a built-in one. */
    public const PREFIX = 'c_';

    /**
     * How many a shop may add.
     *
     * Not a technical limit. A main menu is the first thing a customer sees and eight extra buttons
     * is already a menu that needs scrolling on a phone; past that the feature stops being «add a
     * channel link» and starts being a way to make the shop unusable.
     */
    public const MAX = 8;

    /** kind => what the seller is choosing, in their words. */
    public const KINDS = [
        'url' => '🔗 باز کردن یک لینک',
        'text' => '💬 نمایش یک متن',
    ];

    /** Longest label. Telegram truncates a long button label; this refuses it instead. */
    public const MAX_LABEL = 40;

    /** Longest text a `text` button may send — one Telegram message, with room to spare. */
    public const MAX_TEXT = 3000;

    /**
     * This shop's custom buttons, keyed by id and in the order they were added.
     *
     * @return array<string, array{id:string, label:string, kind:string, value:string}>
     */
    public static function of(?Tenant $tenant): array
    {
        $raw = $tenant?->branding['custom_menu_buttons'] ?? [];
        $out = [];

        foreach (is_array($raw) ? $raw : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $id = (string) ($entry['id'] ?? '');
            $label = trim((string) ($entry['label'] ?? ''));
            $kind = (string) ($entry['kind'] ?? '');
            $value = trim((string) ($entry['value'] ?? ''));

            // Anything malformed is dropped rather than half-drawn: a button with no label is an
            // empty button, which Telegram rejects, and a url button with no url is a dead tap.
            if (! preg_match('/^'.self::PREFIX.'\d{1,6}$/', $id)
                || $label === ''
                || ! isset(self::KINDS[$kind])
                || $value === ''
                || isset($out[$id])) {
                continue;
            }

            $out[$id] = [
                'id' => $id,
                'label' => $label,
                'kind' => $kind,
                // A `text` value is capped on the way OUT too: what is stored may predate the cap, or
                // have been written by an importer, and the cut has to fall between tags either way.
                'value' => $kind === 'text' ? self::cleanText($value) : $value,
            ];
        }

        return array_slice($out, 0, self::MAX, preserve_keys: true);
    }

    /** id => label, which is what the layout editor and the reply keyboard need. */
    public static function labels(?Tenant $tenant): array
    {
        return array_map(fn (array $b): string => $b['label'], self::of($tenant));
    }

    /** @return list<string> the ids the layout is allowed to contain on top of the built-ins */
    public static function ids(?Tenant $tenant): array
    {
        return array_keys(self::of($tenant));
    }

    /** @return array{id:string, label:string, kind:string, value:string}|null */
    public static function find(?Tenant $tenant, string $id): ?array
    {
        return self::of($tenant)[$id] ?? null;
    }

    public static function full(?Tenant $tenant): bool
    {
        return count(self::of($tenant)) >= self::MAX;
    }

    /**
     * Add one, and return its new id.
     *
     * The number comes from a stored counter that only ever goes up — not from the count, and not from
     * the highest id still present. Both of those hand a deleted number back out, and a reused id is
     * reused by things this code cannot reach: a `cbtn:c_2` sitting in a customer's chat from last
     * month, or an open layout editor. `remove()` cleans the layout, but it cannot clean somebody's
     * message history, so a returning customer would tap «قوانین» and get whatever now holds that id.
     */
    public static function add(Tenant $tenant, string $label, string $kind, string $value): string
    {
        $buttons = self::of($tenant);
        $branding = $tenant->branding ?? [];

        $next = max(
            (int) ($branding['custom_menu_seq'] ?? 0) + 1,
            // A shop whose buttons predate the counter still gets a free number.
            self::highest($buttons) + 1,
        );

        $new = self::PREFIX.$next;
        $buttons[$new] = ['id' => $new, 'label' => $label, 'kind' => $kind, 'value' => $value];

        $branding['custom_menu_seq'] = $next;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();

        self::save($tenant, $buttons);

        return $new;
    }

    /** The largest number in use, for shops whose buttons predate the counter. */
    private static function highest(array $buttons): int
    {
        $highest = 0;
        foreach (array_keys($buttons) as $id) {
            $highest = max($highest, (int) substr((string) $id, strlen(self::PREFIX)));
        }

        return $highest;
    }

    /** Change one field of one button. Unknown ids and fields are ignored, not created. */
    public static function update(Tenant $tenant, string $id, string $field, string $value): void
    {
        $buttons = self::of($tenant);

        if (! isset($buttons[$id]) || ! in_array($field, ['label', 'kind', 'value'], true)) {
            return;
        }

        $buttons[$id][$field] = $value;
        self::save($tenant, $buttons);
    }

    /**
     * Remove one, and take it out of the layout with it.
     *
     * Leaving the id in `rows` would be harmless — normalize() drops what it does not recognise — but
     * it would also leave its `styles` and `hidden` entries behind, so re-adding a button with the
     * same label would inherit a colour and a hidden flag from a button the seller deleted.
     */
    public static function remove(Tenant $tenant, string $id): void
    {
        $buttons = self::of($tenant);
        unset($buttons[$id]);
        self::save($tenant, $buttons);

        $layout = MainMenuLayout::forTenant($tenant);
        $layout['rows'] = array_values(array_filter(array_map(
            fn (array $row): array => array_values(array_filter($row, fn (string $b): bool => $b !== $id)),
            $layout['rows'],
        )));
        unset($layout['styles'][$id]);
        $layout['hidden'] = array_values(array_filter($layout['hidden'], fn (string $b): bool => $b !== $id));

        MainMenuLayout::save($tenant, $layout);
    }

    /** @param array<string, array{id:string, label:string, kind:string, value:string}> $buttons */
    public static function save(Tenant $tenant, array $buttons): void
    {
        $branding = $tenant->branding ?? [];
        $branding['custom_menu_buttons'] = array_values(array_slice($buttons, 0, self::MAX));
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * A label reduced to what a button can carry, or null when nothing usable is left.
     *
     * Newlines are stripped rather than refused: a seller pasting a label from somewhere else brings
     * one along, and a button label with a line break in it is a button label with a space in it.
     */
    public static function cleanLabel(string $label): ?string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', $label));

        // Cut on what a reader counts, not on characters. A label may now hold a `<tg-emoji …>` tag
        // — an admin can type the premium emoji itself — and that is ~50 characters standing for one
        // glyph, so mb_substr() at 40 would slice through the markup and leave half a tag on a button.
        return $label === '' ? null : PremiumEmoji::truncate($label, self::MAX_LABEL);
    }

    /**
     * A message reduced to what one button may carry — cut where a READER counts, like a label.
     *
     * Here and not only in the screen, because a value that reaches storage over-long is a value that
     * gets cut on the way out instead, and a cut inside a `<tg-emoji …>` tag stores half a tag. Half
     * a tag is printed at every customer on every send, long after the admin who typed it has
     * forgotten about it.
     */
    public static function cleanText(string $value): string
    {
        return PremiumEmoji::truncate(trim($value), self::MAX_TEXT);
    }

    /**
     * A URL a button may open, or null.
     *
     * http/https only. Telegram accepts `tg://` too, and that is exactly why it is refused here: those
     * addresses drive the CLIENT — `tg://resolve`, and the ones that open settings pages — and a shop
     * putting one on a customer's menu is not a link, it is an instruction to their app.
     */
    public static function cleanUrl(string $url): ?string
    {
        $url = trim($url);
        $parts = parse_url($url);

        if (! $parts || empty($parts['host']) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        return mb_substr($url, 0, 512);
    }
}
