<?php

namespace App\Filament\Widgets;

use App\Accounting\Period;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Support\AdminFormat;
use App\Support\Jalali;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Financial health: month-over-month revenue, estimated MRR and ARPU — drawn as one card
 * of three tiles in the dashboard's own style (`filament.admin.widgets.financial`), not Filament's
 * stat boxes.
 */
class FinancialStatsWidget extends Widget
{
    protected string $view = 'filament.admin.widgets.financial';

    protected static ?int $sort = 9;

    /** Cached figures: drawn with the page, no empty box first. */
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['tiles' => $this->getStats()];
    }

    /** @return list<array{label: string, value: string, hint: string, icon: string, tone: string, trend: string|null}> */
    protected function getStats(): array
    {
        // The Shamsi month — «این ماه» to the reader, and the month the profit-and-loss page closes.
        $period = Period::currentMonth();
        $thisMonthStart = $period->startsAt;
        $lastMonthStart = $period->previous()->startsAt;

        // Two revenue SUMs, a three-table join aggregate and a whereHas count. Cached for five
        // minutes so opening the admin panel does not re-aggregate the whole order book.
        $m = Cache::remember('widget:financial-stats', now()->addMinutes(5), fn () => [
            // The month's name, e.g. «مهر ۱۴۰۵»: beside a «30 days» card, «این ماه» was a different
            // number with no visible reason.
            'period' => $period->title,
            // `sales()` — this widget kept its own copy of «what counts as revenue», and its copy was
            // wrong twice over: it omitted `provisioning` and it counted a wallet top-up as well as
            // the purchase that top-up paid for.
            'thisMonth' => (int) Order::query()->sales()
                ->where('created_at', '>=', $thisMonthStart)->sum('amount'),
            'lastMonth' => (int) Order::query()->sales()
                ->whereBetween('created_at', [$lastMonthStart, $thisMonthStart])->sum('amount'),
            // MRR estimate: each active paid account's plan value normalised to 30 days.
            'mrr' => (int) round((float) Account::query()
                ->where('accounts.status', 'active')
                ->join('orders', 'orders.id', '=', 'accounts.order_id')
                ->join('plans', 'plans.id', '=', 'orders.plan_id')
                // Days plus the extra hours as a fraction of a day, so an hourly plan is normalised
                // to thirty days like any other instead of being divided by zero and dropped.
                ->whereRaw('(plans.duration_days * 24 + COALESCE(plans.duration_hours, 0)) > 0')
                ->sum(DB::raw('plans.price_retail * 720.0 / (plans.duration_days * 24 + COALESCE(plans.duration_hours, 0))'))),
            'payingCustomers' => BotUser::whereHas('accounts', fn ($q) => $q->where('status', 'active'))->count(),
        ]);

        $thisMonth = $m['thisMonth'];
        $lastMonth = $m['lastMonth'];
        $mrr = $m['mrr'];
        $payingCustomers = $m['payingCustomers'];

        $delta = $lastMonth > 0 ? (int) round(($thisMonth - $lastMonth) / $lastMonth * 100) : null;
        $arpu = $payingCustomers > 0 ? (int) round($mrr / $payingCustomers) : 0;

        $trend = $delta === null ? null : ($delta >= 0 ? 'up' : 'down');

        return [
            [
                'label' => 'درآمد '.($m['period'] ?? $period->title),
                'value' => AdminFormat::money($thisMonth),
                'hint' => $delta === null
                    ? 'ماه قبل فروشی نبود که مقایسه شود'
                    : Jalali::digits(($delta >= 0 ? '+' : '−').abs($delta).'٪').' نسبت به ماه قبل',
                'icon' => 'heroicon-o-chart-bar-square',
                'tone' => 'primary',
                'trend' => $trend,
            ],
            [
                'label' => 'درآمد ماهانهٔ تخمینی',
                'value' => AdminFormat::money($mrr),
                'hint' => 'اشتراک‌های فعال، در مقیاس ۳۰ روز',
                'icon' => 'heroicon-o-arrow-path-rounded-square',
                'tone' => 'sky',
                'trend' => null,
            ],
            [
                'label' => 'میانگین درآمد هر مشتری',
                'value' => AdminFormat::money($arpu),
                'hint' => AdminFormat::num($payingCustomers).' مشتری با سرویس فعال',
                'icon' => 'heroicon-o-user-circle',
                'tone' => 'pink',
                'trend' => null,
            ],
        ];
    }
}
