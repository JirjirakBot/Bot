<?php

namespace App\Support;

use Closure;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * The status tabs over a Super Admin list — «همه · منتظر بررسی ۴ · تأییدشده …» — so the slice an
 * operator came for is one tap, and its size is visible before the tap. Counts are real, cached for
 * a minute per page (a 17,000-row payments table must not be counted five times on every render).
 */
final class AdminTabs
{
    /**
     * @param  class-string<Model>  $model
     * @param  array<string, array{0: string, 1: Closure|null, 2?: string, 3?: string}>  $defs  key => [label, scope or null for all, badge colour, icon]
     * @param  int|null  $shop  the shop console passes its shop: every count is that shop's alone, and
     *                          the cache key carries it, so one shop's tab never shows another's number
     * @return array<string, Tab>
     */
    public static function make(string $page, string $model, array $defs, ?int $shop = null): array
    {
        $key = $shop === null ? "admin-tabs:{$page}" : "store-tabs:{$shop}:{$page}";
        $counts = Cache::remember($key, now()->addMinute(), function () use ($model, $defs, $shop): array {
            $out = [];
            foreach ($defs as $key => $def) {
                $q = $model::query();
                if ($shop !== null) {
                    $q->where($q->getModel()->qualifyColumn('tenant_id'), $shop);
                }
                if ($def[1] !== null) {
                    ($def[1])($q);
                }
                $out[$key] = $q->count();
            }

            return $out;
        });

        $tabs = [];
        foreach ($defs as $key => $def) {
            $tab = Tab::make($def[0])
                ->badge(AdminFormat::num((int) ($counts[$key] ?? 0)))
                ->badgeColor($def[2] ?? 'gray');
            if (isset($def[3])) {
                $tab->icon($def[3]);
            }
            if ($def[1] !== null) {
                $scope = $def[1];
                $tab->modifyQueryUsing(fn (Builder $query) => $scope($query));
            }
            $tabs[$key] = $tab;
        }

        return $tabs;
    }
}
