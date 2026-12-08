<?php

namespace App\Filament\Widgets;

use App\Models\Order;
use App\Support\Jalali;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Cache;

/**
 * «سفارش‌های روزانه»: the last seven days as the dashboard's own bar card
 * (`filament.admin.widgets.orders-week`) — the week's total against the week before, the daily
 * average, the best day, and one column per weekday with today marked.
 */
class OrdersChartWidget extends Widget
{
    protected string $view = 'filament.admin.widgets.orders-week';

    protected int|string|array $columnSpan = ['md' => 1, 'xl' => 8];

    protected static ?int $sort = 11;

    /** Cached figures: drawn with the page, no empty box first. */
    protected static bool $isLazy = false;

    private const DAYS = 7;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $data = $this->getData();

        return [
            'days' => $data['days'],
            'total' => array_sum(array_column($data['days'], 'count')),
            'previous' => $data['previous'],
        ];
    }

    /**
     * The last seven days, oldest first, plus the seven before them for the comparison.
     *
     * @return array{datasets: list<array{label: string, data: list<int>}>, labels: list<string>, days: list<array{label: string, date: string, count: int, today: bool}>, previous: int}
     */
    protected function getData(): array
    {
        // Cached: a chart is an overview, not a live feed — and re-aggregating on every
        // dashboard render is what makes the admin panel slow once there is real volume.
        $since = now()->subDays(self::DAYS * 2 - 1)->startOfDay();

        // `->all()` is load-bearing — a cached Collection comes back out of Redis as
        // __PHP_Incomplete_Class and breaks the dashboard. See RevenueChartWidget for the detail.
        $byDay = Cache::remember('widget:orders-chart:'.self::DAYS, now()->addMinutes(5), fn () => Order::query()
            ->sales()
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as c')
            ->groupBy('d')
            ->pluck('c', 'd')
            ->all());

        $weekdays = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'];
        $days = [];
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            $day = now()->subDays($i);
            $days[] = [
                'label' => $weekdays[$day->dayOfWeek],
                'date' => mb_substr(Jalali::date($day), -5),
                'count' => (int) ($byDay[$day->toDateString()] ?? 0),
                'today' => $i === 0,
            ];
        }

        $previous = 0;
        for ($i = self::DAYS * 2 - 1; $i >= self::DAYS; $i--) {
            $previous += (int) ($byDay[now()->subDays($i)->toDateString()] ?? 0);
        }

        return [
            'datasets' => [['label' => 'سفارش‌ها', 'data' => array_column($days, 'count')]],
            'labels' => array_column($days, 'date'),
            'days' => $days,
            'previous' => $previous,
        ];
    }
}
