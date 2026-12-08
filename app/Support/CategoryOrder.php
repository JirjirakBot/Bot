<?php

namespace App\Support;

use App\Models\Category;
use Illuminate\Support\Collection;

/**
 * Where a category sits among its siblings, and how an admin moves it.
 *
 * PlanOrder's twin, fixing the same bug one level up. Every category was created with
 * `sort_order = 0` and there was no way to change it from the bot, so the order a customer saw was
 * the order the seller happened to create things in: a shop that added «پرو» before «اقتصادی» could
 * never put the cheaper one first. Asked for from another shop's bot, which has «مدیریت ترتیب نمایش».
 *
 * ── Siblings, not the whole shop ────────────────────────────────────────────────────────────
 *
 * A category is only ever shown NEXT TO the categories that share its parent and its kind: a VPN
 * category under a server, a product category under «محصولات آماده» or inside its group. Moving one
 * «up» past something the customer never sees beside it would be a tap that changes nothing on
 * screen, so the list a move works on is exactly that one.
 *
 * ── Nothing moves until somebody moves it ───────────────────────────────────────────────────
 *
 * Every existing category is at 0 and sorts by id — creation order. `normalize()` turns that into
 * distinct numbers IN THAT SAME ORDER on the way into the first move, so the shop looks identical
 * until the seller changes it, and only the rows that need a number are written.
 */
final class CategoryOrder
{
    /**
     * The categories shown beside this one, in the order they are shown.
     *
     * Hidden ones included, for the reason PlanOrder gives: a category switched off for a week is
     * still part of the seller's arrangement, and renumbering around it would reshuffle the shop the
     * day it came back.
     *
     * @return Collection<int, Category>
     */
    public static function siblings(Category $category): Collection
    {
        return Category::where('tenant_id', $category->tenant_id)
            ->where('parent_id', $category->parent_id)
            ->where('kind', (string) $category->kind)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** 1-based position among its siblings, and how many there are: «۲ از ۴». */
    public static function position(Category $category): array
    {
        $siblings = self::siblings($category);
        $index = $siblings->search(fn (Category $c): bool => (int) $c->id === (int) $category->id);

        return [$index === false ? 1 : $index + 1, $siblings->count()];
    }

    /**
     * Distinct positions for every sibling, keeping the order they are in now. Idempotent; writes
     * only the rows whose number changes.
     *
     * @return Collection<int, Category>
     */
    public static function normalize(Category $category): Collection
    {
        $siblings = self::siblings($category);

        foreach ($siblings->values() as $i => $sibling) {
            $wanted = $i + 1;
            if ((int) $sibling->sort_order !== $wanted) {
                $sibling->update(['sort_order' => $wanted]);
            }
        }

        return $siblings;
    }

    /** Move one place up or down among its siblings. False when it is already at that end. */
    public static function move(Category $category, string $direction): bool
    {
        $siblings = self::normalize($category)->values();
        $at = $siblings->search(fn (Category $c): bool => (int) $c->id === (int) $category->id);

        if ($at === false) {
            return false;
        }

        $other = $siblings->get($direction === 'up' ? $at - 1 : $at + 1);
        if (! $other) {
            return false;
        }

        // Re-read both: normalize() wrote to its own instances, so the caller's copy can be one
        // write behind.
        $mine = Category::find($category->id);
        $theirs = Category::find($other->id);
        if (! $mine || ! $theirs) {
            return false;
        }

        $mineOrder = (int) $mine->sort_order;
        $mine->update(['sort_order' => (int) $theirs->sort_order]);
        $theirs->update(['sort_order' => $mineOrder]);

        return true;
    }

    /**
     * The number a category should get when it joins a list: after everything already in it.
     *
     * Replaces the flat `sort_order = 0` every category was born with. Once a seller has arranged a
     * list, a newcomer at 0 would jump to the very top of it; at the end is the one place a new
     * category cannot disturb an arrangement somebody already made. Used for a category that moves
     * into a new group as well as for one that is created.
     */
    public static function nextFor(int $tenantId, ?int $parentId, string $kind): int
    {
        return 1 + (int) Category::where('tenant_id', $tenantId)
            ->where('parent_id', $parentId)
            ->where('kind', $kind)
            ->max('sort_order');
    }
}
