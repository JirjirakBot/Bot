<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Plan;

/**
 * The colour a seller chose for one plan's or one category's button in the shop.
 *
 * Telegram's InlineKeyboardButton `style` — primary (blue), success (green), danger (red) — with the
 * same palette and labels a custom gateway's button already uses (CustomGateways::COLORS), so a
 * seller who has coloured a gateway recognises the picker. Stored on `plans.button_style` and
 * `categories.button_style`; null is «بدون رنگ» and keeps Ui.php's rule that the default is
 * unstyled — a colour carries information only while most buttons do not have one.
 *
 * Only customer-facing catalogue buttons read it (the buy lists, the product shelves, a reseller's
 * own buy list, the bottom reply menu). A sold-out plan's «⛔️» button is never coloured: that button
 * is not a buy action, and a green one would read as «buy».
 */
final class ButtonColor
{
    /** @var array<string,string> style => label; '' is «none» */
    public const COLORS = CustomGateways::COLORS;

    /** The callback key for «none» — '' cannot ride in callback data. */
    public const NONE = 'none';

    /** A valid Telegram style, or null for none/unknown. */
    public static function normalize(?string $style): ?string
    {
        $style = (string) $style;

        return $style !== '' && array_key_exists($style, self::COLORS) ? $style : null;
    }

    /** A callback key («none», «primary», …) to the stored value, or false when it is not one. */
    public static function fromKey(string $key): string|false|null
    {
        if ($key === self::NONE) {
            return null;
        }

        return self::normalize($key) ?? false;
    }

    public static function ofPlan(?Plan $plan): ?string
    {
        return self::normalize($plan?->button_style);
    }

    public static function ofCategory(?Category $category): ?string
    {
        return self::normalize($category?->button_style);
    }

    public static function label(?string $style): string
    {
        return self::COLORS[self::normalize($style) ?? ''];
    }

    /** @return array<string,string> callback key => label, in picker order */
    public static function choices(): array
    {
        $out = [];
        foreach (self::COLORS as $style => $label) {
            $out[$style === '' ? self::NONE : $style] = $label;
        }

        return $out;
    }
}
