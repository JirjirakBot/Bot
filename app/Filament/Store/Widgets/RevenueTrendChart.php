<?php

namespace App\Filament\Store\Widgets;

/** Revenue per day across the selected window — sales only, as ShopAnalytics::daily() defines them. */
class RevenueTrendChart extends AnalyticsChart
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'روند درآمد روزانه (تومان)';

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $series = $this->dailySeries('revenue');

        return [
            'datasets' => [[
                'label' => 'درآمد (تومان)',
                'data' => $series['values'],
                'borderColor' => self::SERIES,
                'backgroundColor' => self::SERIES_FILL,
                'pointBackgroundColor' => self::SERIES,
                // Markers only under the cursor: a dot per day turns ninety days into a bead string.
                'pointRadius' => 0,
                'pointHoverRadius' => 4,
                'borderWidth' => 2,
                'fill' => 'start',
            ]],
            'labels' => $series['labels'],
        ];
    }

    protected function tableRows(): array
    {
        $series = $this->dailySeries('revenue');

        return array_combine($series['labels'], $series['values']) ?: [];
    }

    protected function valueHeading(): string
    {
        return 'درآمد (تومان)';
    }
}
