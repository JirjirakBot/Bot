<?php

namespace App\Support;

use App\Models\Panel;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A reseller's own say over the parent's catalogue in their sub-bot: products they do not sell
 * («مخفی کردن محصول توسط نماینده») and the order servers and products are listed in («ترتیب نمایش
 * پنل‌ها و محصولات»).
 *
 * Kept on the SUB-BOT's own tenant (`branding.reseller_catalog`), never on the parent's rows: the
 * parent's catalogue is shared by every reseller, and one reseller's choices must not reach another.
 * Hiding only narrows what the sub-bot offers — it can never add a product the parent does not sell
 * to it, because every query still starts from the parent's own visibility rules.
 */
final class ResellerCatalog
{
    private const KEY = 'reseller_catalog';

    /** A panel_style value meaning «no colour», as opposed to null, which means «not chosen». */
    public const NO_STYLE = 'none';

    /** @return list<int> */
    public static function hiddenPlans(Tenant $tenant): array
    {
        return $tenant->type === 'reseller' ? self::ids($tenant, 'hidden_plans') : [];
    }

    public static function isHidden(Tenant $tenant, int $planId): bool
    {
        return in_array($planId, self::hiddenPlans($tenant), true);
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, T>  $rows  in the parent's order
     * @return Collection<int, T>
     */
    public static function ordered(Tenant $tenant, string $kind, Collection $rows): Collection
    {
        $order = $tenant->type === 'reseller' ? self::ids($tenant, $kind.'_order') : [];
        if ($order === []) {
            return $rows->values();
        }
        $rank = array_flip($order);

        // The reseller's order first; anything they never placed keeps the parent's order after it.
        return $rows->values()->map(fn ($row, $i) => [$row, $rank[(int) $row->id] ?? (100000 + $i)])
            ->sortBy(fn ($pair) => $pair[1])->map(fn ($pair) => $pair[0])->values();
    }

    /**
     * The servers a reseller's sub-bot could sell, in the order its customers see them — the one list
     * behind the bot's «🖥 ترتیب سرورها» and the mini app's panel editor.
     *
     * Only servers this sub-bot can actually sell: the owner's hidden list for this reseller and the
     * retail audience its customers are sold from, the same two the buy menu applies.
     *
     * @return Collection<int, Panel>
     */
    public static function sellablePanels(Tenant $tenant): Collection
    {
        $hidden = ServiceTargets::hiddenPanels($tenant);
        $rows = OfferCode::source($tenant)->panels()->where('status', 'active')->shopVisible()
            ->whereIn('audience', ServiceTargets::audiencesFor(null))
            ->when($hidden !== [], fn ($q) => $q->whereNotIn('id', $hidden))
            ->orderBy('id')->get();

        return self::ordered($tenant, 'panel', $rows);
    }

    /**
     * The colour this reseller gave a server's button in THEIR bot: a Telegram style, `none` for «no
     * colour at all», or null while they have not chosen — and then the shop's own colour (PanelDisplay)
     * shows, exactly as before.
     */
    public static function panelStyle(Tenant $tenant, int $panelId): ?string
    {
        if ($tenant->type !== 'reseller') {
            return null;
        }
        $style = ((array) ($tenant->branding[self::KEY]['panel_style'] ?? []))[$panelId] ?? null;

        return $style === self::NO_STYLE || ButtonColor::normalize(is_string($style) ? $style : null) !== null ? $style : null;
    }

    /** `none`, a valid style, or null (inherit) — anything else is ignored. */
    public static function setPanelStyle(Tenant $tenant, int $panelId, ?string $style): void
    {
        if ($style !== null && $style !== self::NO_STYLE && ButtonColor::normalize($style) === null) {
            return;
        }
        self::write($tenant, function (array $catalog) use ($panelId, $style): array {
            $map = (array) ($catalog['panel_style'] ?? []);
            unset($map[$panelId]);
            if ($style !== null) {
                $map[$panelId] = $style;
            }
            $catalog['panel_style'] = $map;

            return $catalog;
        });
    }

    /**
     * Keep `$ids` — the servers as the reseller arranged them in one go — as their order. Ids that are
     * not on `$known` (a server the shop has since taken away) are dropped, and `$known` ones the list
     * forgot keep the shop's order after it (ordered()).
     *
     * @param  list<int>  $ids
     * @param  list<int>  $known
     */
    public static function setOrder(Tenant $tenant, string $kind, array $ids, array $known): void
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => in_array($id, $known, true))));
        self::write($tenant, function (array $catalog) use ($kind, $clean): array {
            $catalog[$kind.'_order'] = $clean;

            return $catalog;
        });
    }

    public static function setHidden(Tenant $tenant, int $planId, bool $hidden): void
    {
        self::write($tenant, function (array $catalog) use ($planId, $hidden): array {
            $list = array_values(array_diff(array_map('intval', (array) ($catalog['hidden_plans'] ?? [])), [$planId]));
            if ($hidden) {
                $list[] = $planId;
            }
            $catalog['hidden_plans'] = $list;

            return $catalog;
        });
    }

    /**
     * Move one row up or down among `$current` (the ids as listed now), and keep that as the order.
     *
     * @param  list<int>  $current
     */
    public static function move(Tenant $tenant, string $kind, array $current, int $id, int $step): void
    {
        $at = array_search($id, $current, true);
        $to = $at === false ? false : $at + $step;
        if ($at === false || $to < 0 || $to >= count($current)) {
            return;
        }
        [$current[$at], $current[$to]] = [$current[$to], $current[$at]];
        self::write($tenant, function (array $catalog) use ($kind, $current): array {
            $catalog[$kind.'_order'] = array_values(array_map('intval', $current));

            return $catalog;
        });
    }

    /** @return list<int> */
    private static function ids(Tenant $tenant, string $key): array
    {
        return array_values(array_map('intval', (array) ($tenant->branding[self::KEY][$key] ?? [])));
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    private static function write(Tenant $tenant, callable $change): void
    {
        DB::transaction(function () use ($tenant, $change): void {
            $locked = Tenant::whereKey($tenant->id)->lockForUpdate()->first() ?? $tenant;
            $branding = $locked->branding ?? [];
            $branding[self::KEY] = $change((array) ($branding[self::KEY] ?? []));
            $locked->update(['branding' => $branding]);
        });
        $tenant->refresh();
    }
}
