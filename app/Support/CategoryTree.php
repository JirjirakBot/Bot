<?php

namespace App\Support;

use App\Models\Category;
use Illuminate\Support\Collection;

/**
 * A shop's categories in the order a person reads them: each group, then what sits inside it.
 *
 * Written once because it is drawn in three places that must agree — the category list, the picker
 * that attaches a ready product to a shelf, and the one that moves it to another. They were the same
 * loop copied twice already, and a picker that orders its rows differently from the list the seller
 * just read is how a product lands under the wrong brand.
 */
final class CategoryTree
{
    /** Rows a picker draws: Telegram refuses a keyboard over 100 buttons, and a picker has a few of its own. */
    public const PICKER_LIMIT = 90;

    /**
     * @param  Collection<int, Category>  $categories  every category, already ordered by sort_order
     * @return list<array{0:Category,1:bool}> the category, and whether it sits inside another
     */
    public static function rows(Collection $categories): array
    {
        $children = $categories->groupBy('parent_id');
        $rows = [];
        $emitted = [];

        foreach ($categories->whereNull('parent_id') as $category) {
            $rows[] = [$category, false];
            $emitted[$category->id] = true;
            foreach ($children[$category->id] ?? [] as $child) {
                $rows[] = [$child, true];
                $emitted[$child->id] = true;
            }
        }

        // Whatever the walk above did not reach, appended rather than dropped.
        //
        // Two ways a row gets missed, and the second is why this is keyed on «did we emit it» rather
        // than on «is its parent here». A group filtered out of the query, or deleted (`parent_id` is
        // nullOnDelete, so that one cannot happen) leaves a child whose parent is absent — the
        // obvious case. But a row three deep, which the admin refuses to create and hand-edited data
        // can still produce, has a parent that IS in the collection and is not top-level: the walk
        // never visits it, and a check for a missing parent would not notice. A category a seller
        // cannot see is one they cannot fix, so nothing is allowed to fall out of the list.
        foreach ($categories as $category) {
            if (! isset($emitted[$category->id])) {
                $rows[] = [$category, true];
            }
        }

        return $rows;
    }

    /** «↳ 🛍 جمنای» — the row's own label, indented when it sits inside a group. */
    public static function label(Category $category, bool $nested, bool $withKind = true): string
    {
        return ($nested ? '↳ ' : '')
            .($withKind ? ProductKind::badge($category).' ' : '')
            .trim(($category->icon ?? '').' '.$category->name);
    }

    /** @return array<int, int|null> category id → its parent's id, for one shop */
    public static function parents(int $tenantId): array
    {
        return Category::where('tenant_id', $tenantId)->pluck('parent_id', 'id')
            ->map(fn ($p) => $p === null ? null : (int) $p)->all();
    }

    /**
     * The ids from the top down to this category, itself included.
     *
     * @param  array<int, int|null>  $parents
     * @return list<int>
     */
    public static function path(int $id, array $parents): array
    {
        $path = [];
        for ($at = $id; $at !== null && array_key_exists($at, $parents) && ! in_array($at, $path, true); $at = $parents[$at]) {
            $path[] = $at;
        }

        return array_reverse($path);
    }

    /**
     * These categories and everything inside them, at any depth.
     *
     * @param  list<int>  $ids
     * @param  array<int, int|null>  $parents
     * @return list<int>
     */
    public static function withDescendants(array $ids, array $parents): array
    {
        $found = array_fill_keys(array_map('intval', $ids), true);
        do {
            $before = count($found);
            foreach ($parents as $id => $parent) {
                if ($parent !== null && isset($found[$parent])) {
                    $found[$id] = true;
                }
            }
        } while (count($found) > $before);

        return array_keys($found);
    }
}
