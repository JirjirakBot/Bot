<?php

namespace App\Filament\Widgets;

use App\Models\Order;
use App\Support\Jalali;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;

/** Daily gross revenue across all tenants for the last 30 days. */
class RevenueChartWidget extends ChartWidget
{
    protected ?string $heading = 'روند درآمد';

    protected ?string $description = 'فروش پرداخت‌شده (تومان)';

    protected string $view = 'filament.admin.widgets.chart';

    protected int|string|array $columnSpan = ['md' => 2, 'xl' => 8, '2xl' => 5];

    protected static ?int $sort = 4;

    /** Cached figures: drawn with the page, no empty box first. */
    protected static bool $isLazy = false;

    protected ?string $maxHeight = '260px';

    public ?string $filter = '30';

    protected function getType(): string
    {
        return 'line';
    }

    protected function getFilters(): ?array
    {
        // Daily for the short ranges, weekly and monthly for the long ones.
        return [
            '7' => '۷ روز',
            '30' => '۳۰ روز',
            'w26' => '۶ ماه',
            'm12' => '۱۲ ماه',
        ];
    }

    protected function getData(): array
    {
        // Daily, weekly or monthly — one query for the days either way, folded in PHP: SQL's week
        // and month functions differ between MySQL and SQLite, and a year of days is 365 rows.
        [$days, $step] = match ($this->filter) {
            'w26' => [26 * 7, 'week'],
            'm12' => [365, 'month'],
            default => [max(1, (int) ($this->filter ?? 30)), 'day'],
        };
        $since = now()->subDays($days - 1)->startOfDay();

        // `->all()` is load-bearing: cache a plain array, never a Collection.
        // Redis serializes what it stores, and a Collection came back out as __PHP_Incomplete_Class,
        // so the dashboard threw "Cannot use object of type __PHP_Incomplete_Class as array" on every
        // refresh until the cache expired. TenantResolver already carries the same warning for the
        // same reason ("caching Eloquent models breaks under serialization"); the widgets missed it.
        $byDay = Cache::remember('widget:revenue-chart:'.$days, now()->addMinutes(5), fn () => Order::query()
            ->sales()
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as d, SUM(amount) as total')
            ->groupBy('d')
            ->pluck('total', 'd')
            ->all());

        $buckets = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = now()->subDays($i);
            $key = match ($step) {
                'week' => 'w'.intdiv($days - 1 - $i, 7),
                'month' => mb_substr(Jalali::date($day), 0, 7),
                default => $day->toDateString(),
            };
            $buckets[$key] ??= ['label' => match ($step) {
                'month' => mb_substr(Jalali::date($day), 0, 7),
                default => mb_substr(Jalali::date($day), -5),
            }, 'total' => 0];
            $buckets[$key]['total'] += (int) ($byDay[$day->toDateString()] ?? 0);
        }

        return [
            'datasets' => [[
                'label' => 'درآمد (تومان)',
                'data' => array_column($buckets, 'total'),
                'borderColor' => '#7060f7',
                'backgroundColor' => 'rgba(112,96,247,.12)',
                'fill' => 'start',
                'tension' => .4,
                'pointRadius' => 3,
                'pointBackgroundColor' => '#ffffff',
                'pointBorderColor' => '#7060f7',
                'pointBorderWidth' => 2,
                'borderWidth' => 2.5,
            ]],
            'labels' => array_column($buckets, 'label'),
        ];
    }

    protected function getOptions(): RawJs
    {
        // Persian digits on the axes, as everywhere else in the panel; no tilted day labels.
        return RawJs::make(<<<'JS'
            {
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: (ctx) => new Intl.NumberFormat('fa-IR').format(ctx.parsed.y) + ' تومان' } },
                },
                scales: {
                    x: { grid: { display: false }, ticks: { maxTicksLimit: 8, maxRotation: 0 } },
                    y: {
                        beginAtZero: true,
                        border: { display: false },
                        ticks: { maxTicksLimit: 5, callback: (v) => new Intl.NumberFormat('fa-IR', { notation: 'compact' }).format(v) },
                    },
                },
            }
        JS);
    }
}
