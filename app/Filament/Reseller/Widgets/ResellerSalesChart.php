<?php

namespace App\Filament\Reseller\Widgets;

use App\Models\Order;
use App\Models\Reseller;
use App\Support\Jalali;
use Filament\Facades\Filament;
use Filament\Widgets\ChartWidget;

class ResellerSalesChart extends ChartWidget
{
    protected ?string $heading = 'روند فروش ۱۴ روز اخیر';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 2;

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        /** @var Reseller $reseller */
        $reseller = Filament::auth()->user();
        $since = now()->subDays(13)->startOfDay();
        $sales = collect();

        $botIds = $reseller->botIds();   // every bot they run
        if ($botIds !== []) {
            $sales = Order::query()
                ->whereIn('tenant_id', $botIds)
                ->sales()
                ->where('created_at', '>=', $since)
                ->selectRaw('DATE(created_at) as day, SUM(amount) as total')
                ->groupBy('day')
                ->pluck('total', 'day');
        }

        $labels = [];
        $values = [];
        for ($i = 13; $i >= 0; $i--) {
            $day = now()->subDays($i);
            $labels[] = mb_substr(Jalali::date($day), -5);
            $values[] = (int) ($sales[$day->toDateString()] ?? 0);
        }

        return [
            'datasets' => [[
                'label' => 'فروش (تومان)',
                'data' => $values,
                'borderColor' => '#0284c7',
                'backgroundColor' => 'rgba(14, 165, 233, .12)',
                'fill' => 'start',
                'tension' => .38,
                'pointRadius' => 2,
            ]],
            'labels' => $labels,
        ];
    }
}
