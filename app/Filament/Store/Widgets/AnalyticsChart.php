<?php

namespace App\Filament\Store\Widgets;

use App\Filament\Store\Concerns\ReadsShopAnalytics;
use App\Support\Jalali;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\HtmlString;

/**
 * The look every chart on the store dashboard shares.
 *
 * One series per chart and one value axis, always: revenue and order counts are different scales,
 * and a second y-axis is how a chart says something its data does not. Each single-series chart
 * takes the first categorical hue — the heading names the series, so it needs no legend.
 *
 * Thin marks (2px lines, bars no wider than 18px with 4px rounded ends), a recessive hairline grid,
 * points only on hover, and a screen-reader table of the same numbers under every chart.
 */
abstract class AnalyticsChart extends ChartWidget
{
    use ReadsShopAnalytics;

    /** Categorical slot 1 (blue) — the single-series colour. */
    // The design system's brand violet (shared/jirjirak.css), not Chart.js's default blue.
    protected const SERIES = '#7060f7';

    protected const SERIES_FILL = 'rgba(112, 96, 247, 0.12)';

    protected const GRID = 'rgba(120, 131, 156, 0.16)';

    protected const MUTED = '#5f6982';

    protected ?string $maxHeight = '260px';

    /**
     * The rows the chart draws, as label => value, for the assistive table.
     *
     * @return array<string, int|float|string>
     */
    abstract protected function tableRows(): array;

    abstract protected function valueHeading(): string;

    protected function getOptions(): array
    {
        return [
            // Persian digits and separators on the axes and in the tooltips, like every other number
            // on the page.
            'locale' => 'fa-IR',
            'maintainAspectRatio' => false,
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'plugins' => [
                'legend' => ['display' => false],
                'tooltip' => ['rtl' => true, 'displayColors' => false],
            ],
            'elements' => [
                'line' => ['borderWidth' => 2.5, 'tension' => 0.35],
                'point' => ['radius' => 0, 'hoverRadius' => 4, 'hitRadius' => 12],
                'bar' => ['borderRadius' => 8, 'borderSkipped' => false],
            ],
            'datasets' => ['bar' => ['maxBarThickness' => 18, 'categoryPercentage' => .7]],
            'scales' => [
                'x' => [
                    'grid' => ['display' => false],
                    'ticks' => ['color' => self::MUTED, 'maxRotation' => 0, 'autoSkipPadding' => 12],
                ],
                'y' => [
                    'beginAtZero' => true,
                    'grid' => ['color' => self::GRID],
                    'border' => ['display' => false],
                    'ticks' => ['color' => self::MUTED, 'precision' => 0, 'maxTicksLimit' => 5],
                ],
            ],
        ];
    }

    public function getChartAssistiveContent(): HtmlString
    {
        $rows = '';
        foreach ($this->tableRows() as $label => $value) {
            $cell = is_string($value) ? e($value) : Jalali::digits(number_format($value));
            $rows .= '<tr><th scope="row">'.e((string) $label).'</th><td>'.$cell.'</td></tr>';
        }

        return new HtmlString('<table><caption>'.e((string) $this->getHeading()).'</caption>'
            .'<thead><tr><th scope="col">تاریخ / مرحله</th><th scope="col">'.e($this->valueHeading()).'</th></tr></thead>'
            .'<tbody>'.$rows.'</tbody></table>');
    }

    /**
     * The window's days, labelled «۰۷/۱۸», with one field picked from ShopAnalytics::daily().
     *
     * @return array{labels:list<string>, values:list<int>}
     */
    protected function dailySeries(string $field): array
    {
        $period = $this->period();
        $daily = $this->figure('daily', $period, fn () => $this->analytics()->daily($period));

        return [
            'labels' => array_map(fn (array $d) => mb_substr(Jalali::date($d['date']), -5), $daily),
            'values' => array_map(fn (array $d) => (int) $d[$field], $daily),
        ];
    }
}
