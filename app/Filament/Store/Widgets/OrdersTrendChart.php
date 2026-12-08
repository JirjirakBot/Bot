<?php

namespace App\Filament\Store\Widgets;

/**
 * Sales per day. A chart of its own rather than a second axis on the revenue chart: a count and a
 * sum of Toman are different scales, and two y-axes invite reading a crossing that means nothing.
 */
class OrdersTrendChart extends AnalyticsChart
{
    protected static ?int $sort = 6;

    protected ?string $heading = 'تعداد فروش روزانه';

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $series = $this->dailySeries('orders');

        return [
            'datasets' => [[
                'label' => 'فروش',
                'data' => $series['values'],
                'backgroundColor' => self::SERIES,
                'hoverBackgroundColor' => self::SERIES,
                'maxBarThickness' => 18,
            ]],
            'labels' => $series['labels'],
        ];
    }

    protected function tableRows(): array
    {
        $series = $this->dailySeries('orders');

        return array_combine($series['labels'], $series['values']) ?: [];
    }

    protected function valueHeading(): string
    {
        return 'تعداد فروش';
    }
}
