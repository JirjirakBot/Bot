<?php

namespace App\Filament\Store\Widgets;

/** People who started the bot, per day. */
class NewCustomersChart extends AnalyticsChart
{
    protected static ?int $sort = 7;

    protected ?string $heading = 'کاربران جدید روزانه';

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $series = $this->dailySeries('users');

        return [
            'datasets' => [[
                'label' => 'کاربر جدید',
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
        $series = $this->dailySeries('users');

        return array_combine($series['labels'], $series['values']) ?: [];
    }

    protected function valueHeading(): string
    {
        return 'کاربر جدید';
    }
}
