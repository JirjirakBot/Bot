<?php

namespace App\Filament\Store\Widgets;

/**
 * The acquisition funnel for the people who joined in the window — see ShopAnalytics::funnel() for
 * why it is a cohort.
 *
 * Horizontal bars, one per stage, shaded along a single blue ramp from dark (everyone who started)
 * to light (those who have renewed): the stages are ordered, so the colour is too. Each category
 * label carries its own count and share of the cohort, which is the number the seller came for —
 * the bar length alone would make them estimate it.
 */
class ConversionFunnelChart extends AnalyticsChart
{
    protected static ?int $sort = 13;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '220px';

    protected ?string $heading = 'قیف تبدیل اعضای جدید';

    protected ?string $description = 'از کسانی که در این بازه ربات را شروع کردند، چند نفر تا کجا آمدند';

    /** Ordinal blue ramp, steps 550 → 250: validated monotone and visible on both surfaces. */
    private const RAMP = ['#5a49ec', '#7060f7', '#8f7dff', '#b3a9ff'];

    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array<string, int> stage label => people */
    private function stages(): array
    {
        $period = $this->period();
        $f = $this->figure('funnel', $period, fn () => $this->analytics()->funnel($period));

        return [
            'شروع ربات' => $f['started'],
            'تست رایگان' => $f['trial'],
            'خرید اول' => $f['purchased'],
            'تمدید' => $f['renewed'],
        ];
    }

    protected function getData(): array
    {
        $stages = $this->stages();
        $started = $stages['شروع ربات'];

        $labels = [];
        foreach ($stages as $name => $count) {
            $labels[] = $name.' · '.self::fa($count).($started > 0 ? ' ('.self::share($count, $started).')' : '');
        }

        return [
            'datasets' => [[
                'label' => 'نفر',
                'data' => array_values($stages),
                'backgroundColor' => self::RAMP,
                'hoverBackgroundColor' => self::RAMP,
                'maxBarThickness' => 22,
            ]],
            'labels' => $labels,
        ];
    }

    protected function getOptions(): array
    {
        $options = parent::getOptions();
        $options['indexAxis'] = 'y';
        // On a horizontal bar the value axis is x: the hairline grid moves there and the category
        // axis loses its grid entirely. Bars grow from the right and the stage names sit on the
        // right, the way the page reads.
        $options['scales'] = [
            'x' => [
                'reverse' => true,
                'beginAtZero' => true,
                'grid' => ['color' => self::GRID],
                'border' => ['display' => false],
                'ticks' => ['color' => self::MUTED, 'precision' => 0, 'maxTicksLimit' => 5],
            ],
            'y' => [
                'position' => 'right',
                'grid' => ['display' => false],
                'ticks' => ['color' => self::MUTED],
            ],
        ];

        return $options;
    }

    protected function tableRows(): array
    {
        return $this->stages();
    }

    protected function valueHeading(): string
    {
        return 'نفر';
    }
}
