<?php

namespace App\Support;

use App\Models\Panel;
use Illuminate\Support\Collection;

/**
 * Where a server sits in the customer's lists, and how the owner moves it.
 *
 * `panels.sort_order` has existed since the panels table did, and nothing the owner could reach
 * ever wrote it: the buy menu, the free-test list, the mini app's catalogue and the storefront all
 * listed servers by id — creation order — and only a RESELLER could rearrange their own sub-bot
 * (ResellerCatalog). A seller who added their cheap server after their premium one had the premium
 * one first for every customer, for ever.
 *
 * ── Positions, not numbers ──────────────────────────────────────────────────────────────────
 *
 * PlanOrder and CategoryOrder move a row one place at a time. A shop has a handful of servers and
 * the owner usually knows exactly where one belongs — «put Germany second» — so this one takes a
 * POSITION: moveTo() lifts the panel out of the list and puts it back at the asked place, and the
 * others close the gap. The numbers underneath are renumbered 1..N on every move, so the owner is
 * never asked to reason about them; the prompt shows the position («۳ از ۵»), and a position is
 * what it asks for.
 *
 * ── Nothing moves until somebody moves it ───────────────────────────────────────────────────
 *
 * Every existing panel is at 0 and sorts by id, so the shop looks exactly as it did until the owner
 * moves a server. A NEW panel joins at the end (nextFor), which is the one placement that cannot
 * disturb an arrangement already made — born at 0 it would have jumped in front of everything.
 *
 * The whole shop is one list: a server is shown beside every other server in the buy menu, so that
 * is the list a position is measured in. Disabled and shop-hidden panels keep their place in it, for
 * the reason PlanOrder gives — a server switched off for a week is still part of the arrangement.
 */
final class PanelOrder
{
    /**
     * The shop's servers in display order.
     *
     * @return Collection<int, Panel>
     */
    public static function siblings(int $tenantId): Collection
    {
        return Panel::where('tenant_id', $tenantId)->orderBy('sort_order')->orderBy('id')->get();
    }

    /** 1-based position in the shop, and how many servers it has: «۳ از ۵». */
    public static function position(Panel $panel): array
    {
        $siblings = self::siblings((int) $panel->tenant_id);
        $index = $siblings->search(fn (Panel $p): bool => (int) $p->id === (int) $panel->id);

        return [$index === false ? 1 : $index + 1, $siblings->count()];
    }

    /**
     * Put the panel at a 1-based position; everything between its old and new place shifts one.
     *
     * Renumbers the whole list 1..N in the resulting order — a shop has few servers, and distinct
     * consecutive numbers are what make the next position prompt truthful. Only rows whose number
     * changes are written. False when the position is outside 1..N.
     */
    public static function moveTo(Panel $panel, int $position): bool
    {
        $siblings = self::siblings((int) $panel->tenant_id)->values();
        $count = $siblings->count();
        if ($position < 1 || $position > $count) {
            return false;
        }

        $at = $siblings->search(fn (Panel $p): bool => (int) $p->id === (int) $panel->id);
        if ($at === false) {
            return false;
        }

        $ids = $siblings->pluck('id')->map(fn ($id) => (int) $id)->all();
        [$moved] = array_splice($ids, $at, 1);
        array_splice($ids, $position - 1, 0, [$moved]);

        foreach ($ids as $i => $id) {
            $row = $siblings->firstWhere('id', $id);
            if ((int) $row->sort_order !== $i + 1) {
                $row->update(['sort_order' => $i + 1]);
            }
        }

        return true;
    }

    /** The number a NEW server should get: after everything already in the shop. */
    public static function nextFor(int $tenantId): int
    {
        return 1 + (int) Panel::where('tenant_id', $tenantId)->max('sort_order');
    }
}
