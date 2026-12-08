<?php

namespace App\Support;

use App\Models\Plan;
use Illuminate\Support\Collection;

/**
 * Where a plan sits in the shop, and how an admin moves it.
 *
 * ── The bug this exists to fix ───────────────────────────────────────────────────────────────
 *
 * Every plan was created with `sort_order = 0`, the storefront sorted ASCENDING, and the field that
 * set it clamped with `max(0, …)`. So «عدد کوچک‌تر بالاتر» was true and useless at the same time:
 * to move a plan above the others an admin needed a number below zero, and zero was the floor. Any
 * number they sent — 1, 5, 100 — moved the plan DOWN or left it where it was. A seller reported it
 * exactly: «اینو هر کار می‌کنم بالا نمیره».
 *
 * The order was not even stable. `orderBy('sort_order')` with every row at 0 leaves the tie to the
 * database, so the storefront's order came out of insertion order on MySQL and could differ from what
 * the admin list showed — which sorted by category, duration and price, a third order again.
 *
 * ── Why moving, not numbering ────────────────────────────────────────────────────────────────
 *
 * The answer is an ORDER, and the only honest way to set an order is to move things in it: the
 * main-menu layout editor has worked that way since it existed. A number typed into a field is a
 * position expressed relative to numbers the admin cannot see, on plans they are not looking at.
 * `move()` renumbers the neighbours so an admin never has to think about the values at all — and
 * `normalize()` gives a category with every row at 0 something to swap in the first place.
 *
 * Positions are per CATEGORY, because that is the list a customer sees on one screen.
 */
final class PlanOrder
{
    /**
     * The plans a customer sees beside this one, in the order they see them.
     *
     * Same category, and the id tie-break is what makes «the order» a fact rather than whatever the
     * database felt like returning. Inactive plans are included: a plan switched off for a week is
     * still in the seller's arrangement, and dropping it here would renumber around it and shuffle the
     * shop the moment it came back.
     *
     * @return Collection<int, Plan>
     */
    public static function siblings(Plan $plan): Collection
    {
        return Plan::where('tenant_id', $plan->tenant_id)
            ->where('category_id', $plan->category_id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** 1-based position in its category, and how many are in it: «۳ از ۵». */
    public static function position(Plan $plan): array
    {
        $siblings = self::siblings($plan);
        $index = $siblings->search(fn (Plan $p): bool => (int) $p->id === (int) $plan->id);

        return [$index === false ? 1 : $index + 1, $siblings->count()];
    }

    /**
     * Give every plan in this category a distinct position, keeping the order they are in now.
     *
     * Idempotent, and only writes the rows whose number actually changes — this runs on the way into
     * a move, and a category of thirty plans should not be thirty writes every time somebody nudges
     * one.
     *
     * @return Collection<int, Plan> the same plans, renumbered
     */
    public static function normalize(Plan $plan): Collection
    {
        $siblings = self::siblings($plan);

        foreach ($siblings->values() as $i => $sibling) {
            $wanted = $i + 1;
            if ((int) $sibling->sort_order !== $wanted) {
                $sibling->update(['sort_order' => $wanted]);
            }
        }

        return $siblings;
    }

    /**
     * Move a plan one place up or down among its siblings. False when it is already at the end.
     *
     * A swap of the two `sort_order` values rather than a re-index of the whole list: the two rows
     * that move are the only two rows written, and every other plan's number is left exactly as the
     * admin arranged it.
     */
    public static function move(Plan $plan, string $direction): bool
    {
        $siblings = self::normalize($plan)->values();
        $at = $siblings->search(fn (Plan $p): bool => (int) $p->id === (int) $plan->id);

        if ($at === false) {
            return false;
        }

        $to = $direction === 'up' ? $at - 1 : $at + 1;
        $other = $siblings->get($to);

        if (! $other) {
            return false;
        }

        // Re-read both through the ids: normalize() wrote to its own instances, and $plan is the
        // caller's, so its in-memory sort_order can be one write behind.
        $mine = Plan::find($plan->id);
        $theirs = Plan::find($other->id);

        if (! $mine || ! $theirs) {
            return false;
        }

        $mineOrder = (int) $mine->sort_order;
        $mine->update(['sort_order' => (int) $theirs->sort_order]);
        $theirs->update(['sort_order' => $mineOrder]);

        return true;
    }

    /**
     * Put one duration's plans in a category in volume order, smallest first — what «🪄 چند پلن» does
     * after it adds a batch, so «۲۵ گیگ» lands between the «۲۰» and «۳۰» already on the shelf instead
     * of after the «۱۰۰».
     *
     * Only the positions those plans ALREADY hold are reshuffled among them. A shelf that mixes
     * durations keeps every other plan exactly where the seller put it; a shelf of one duration — the
     * usual «۱ ماهه» category — simply comes out sorted. Unlimited plans go last, as the biggest.
     */
    public static function sortByVolume(int $tenantId, int $categoryId, int $durationHours): void
    {
        $siblings = Plan::where('tenant_id', $tenantId)->where('category_id', $categoryId)
            ->orderBy('sort_order')->orderBy('id')->get();
        if ($siblings->isEmpty()) {
            return;
        }
        // Distinct positions first: rows born at 0 tie, and a tie has no slot to hand out.
        $siblings = self::normalize($siblings->first());

        $same = $siblings->filter(fn (Plan $p): bool => $p->durationHours() === $durationHours)->values();
        $slots = $same->map(fn (Plan $p): int => (int) $p->sort_order)->sort()->values();
        // The volume the customer reads: the stored cap, or — on a plan saved as unlimited whose name
        // says «۲۵ گیگ» — the name's figure, so it sits beside the other 25s rather than at the end.
        $volume = fn (Plan $p): ?float => (float) $p->data_limit_gb > 0
            ? (float) $p->data_limit_gb
            : (PlanLabel::volumesInName((string) $p->name)[0] ?? null);
        $ordered = $same->sortBy([
            fn (Plan $a, Plan $b) => ($volume($a) !== null ? 0 : 1) <=> ($volume($b) !== null ? 0 : 1),
            fn (Plan $a, Plan $b) => ($volume($a) ?? 0) <=> ($volume($b) ?? 0),
            fn (Plan $a, Plan $b) => ((float) $a->data_limit_gb > 0 ? 0 : 1) <=> ((float) $b->data_limit_gb > 0 ? 0 : 1),
            fn (Plan $a, Plan $b) => (int) $a->price_retail <=> (int) $b->price_retail,
            fn (Plan $a, Plan $b) => (int) $a->id <=> (int) $b->id,
        ])->values();

        foreach ($ordered as $i => $plan) {
            if ((int) $plan->sort_order !== $slots[$i]) {
                Plan::whereKey($plan->id)->update(['sort_order' => $slots[$i]]);
            }
        }
    }

    /**
     * The number a NEW plan should get: after everything already in its category.
     *
     * Replaces the flat `sort_order = 0` every plan used to be born with. A new plan appearing at the
     * end is the one placement that cannot disturb an arrangement the seller has already made.
     */
    public static function nextFor(int $tenantId, ?int $categoryId): int
    {
        return 1 + (int) Plan::where('tenant_id', $tenantId)
            ->where('category_id', $categoryId)
            ->max('sort_order');
    }
}
