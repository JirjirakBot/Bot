<?php

namespace App\Support;

use App\Models\Category;

/**
 * A category as the button a customer taps: «🟢 اقتصادی | حجم محدود برای کاربران عادی».
 *
 * The buy screens each composed `trim($icon.' '.$name)` by hand — four of them — so the subtitle is
 * added HERE, once, or it reaches three of the four and the fourth quietly reads differently. The
 * «|» is the same separator a plan button uses between what it is and what it costs, so the two kinds
 * of row read alike.
 *
 * With no subtitle the label is exactly what it always was, which is every existing category.
 */
final class CategoryLabel
{
    /** Longest subtitle kept on a button; the column itself holds the same, so nothing is cut twice. */
    public const MAX_SUBTITLE = 60;

    /** Longest «متن بالای محصولات» kept — the same ceiling a plan's description has. */
    public const MAX_INTRO = 600;

    public static function button(Category $category): string
    {
        $name = trim(($category->icon ?? '').' '.$category->name);
        // No emoji of its own: let a keyword in the name pick one (a no-op unless the shop has set keywords).
        $name = PremiumEmoji::decorate($category->tenant_id ? (int) $category->tenant_id : null, $name, (string) $category->name);
        $subtitle = self::subtitle($category);

        return $subtitle === '' ? $name : $name.' | '.$subtitle;
    }

    /** The colour the seller chose for this category's button, or null («بدون رنگ»). */
    public static function style(Category $category): ?string
    {
        return ButtonColor::ofCategory($category);
    }

    /** The subtitle, trimmed, or '' — never null, so a caller cannot print «| » by accident. */
    public static function subtitle(Category $category): string
    {
        return trim((string) ($category->subtitle ?? ''));
    }

    /** «📄 متن بالای محصولات», trimmed, or '' when the seller has not written one. */
    public static function intro(Category $category): string
    {
        return trim((string) ($category->intro ?? ''));
    }

    /**
     * The intro as it sits under a list's title: a blank line, then the text — or nothing at all, so a
     * category without one is drawn exactly as it always was.
     */
    public static function introBlock(Category $category): string
    {
        $intro = self::intro($category);

        return $intro === '' ? '' : "\n\n".$intro;
    }
}
