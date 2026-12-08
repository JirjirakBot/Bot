<?php

namespace App\Filament\Widgets;

use App\Models\Order;
use App\Models\Plan;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Cache;

/**
 * Sales split by protocol (VLESS / Shadowsocks / …) over the last 90 days — «فروش بر اساس پروتکل».
 * Drawn as the dashboard's own donut beside its legend (`filament.admin.widgets.protocols`), the
 * same figure «منابع درآمد» uses, instead of a Chart.js doughnut with its legend underneath.
 */
class ProtocolSplitWidget extends Widget
{
    protected string $view = 'filament.admin.widgets.protocols';

    protected int|string|array $columnSpan = ['md' => 1, 'xl' => 4];

    protected static ?int $sort = 12;

    /** Cached figures: drawn with the page, no empty box first. */
    protected static bool $isLazy = false;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $data = $this->getData();
        $counts = $data['labels'] === ['—'] ? [] : array_combine($data['labels'], $data['datasets'][0]['data']);

        return ['counts' => $counts, 'colors' => $data['datasets'][0]['backgroundColor']];
    }

    protected function getData(): array
    {
        // Tally per PLAN, not per order. Hydrating every paid order of the last 90 days (with its
        // plan) to count protocols meant a whole quarter's order book in memory on a dashboard
        // render; grouping in SQL yields at most one row per plan, which is a tiny set.
        $counts = Cache::remember('widget:protocol-split', now()->addMinutes(5), function (): array {
            $perPlan = Order::query()
                ->sales()
                ->where('created_at', '>=', now()->subDays(90))
                ->whereNotNull('plan_id')
                ->groupBy('plan_id')
                ->selectRaw('plan_id, COUNT(*) as orders')
                ->pluck('orders', 'plan_id');

            $protocols = Plan::whereIn('id', $perPlan->keys())->pluck('protocols', 'id');

            $counts = [];
            foreach ($perPlan as $planId => $orders) {
                foreach ((array) ($protocols[$planId] ?? []) as $proto) {
                    $proto = strtoupper((string) $proto);
                    $counts[$proto] = ($counts[$proto] ?? 0) + (int) $orders;
                }
            }
            arsort($counts);

            return $counts;
        });

        $palette = ['#7060f7', '#38bdf8', '#22c55e', '#f59e0b', '#f472b6', '#a78bfa'];

        return [
            'datasets' => [[
                'label' => 'سهم پروتکل',
                'data' => array_values($counts) ?: [1],
                'backgroundColor' => array_slice($palette, 0, max(1, count($counts))),
            ]],
            'labels' => array_keys($counts) ?: ['—'],
        ];
    }
}
