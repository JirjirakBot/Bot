<?php

namespace App\Filament\Store\Widgets;

use App\Accounting\Period;
use App\Filament\Store\Concerns\ReadsShopAnalytics;
use App\Support\Jalali;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\HtmlString;

/**
 * A top-N table of the window's revenue split one way — by plan, server, rail, channel or group.
 *
 * ── Why the rows always add up ──────────────────────────────────────────────────────────────
 *
 * Every split ShopAnalytics returns for these tables covers all of the window's sales, with an
 * explicit bucket for the ones that have no plan / server / payment. Past TOP_N rows the rest are
 * folded into «سایر» rather than dropped, so the revenue column sums to the KPI above it and the
 * share column to 100% — a breakdown whose rows silently stop short of the total is one the seller
 * learns not to trust.
 *
 * A table rather than a pie: the seller wants the figures and the ranking, and a dozen slices of a
 * circle give neither.
 */
abstract class BreakdownTable extends TableWidget
{
    use ReadsShopAnalytics;

    protected const TOP_N = 8;

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    abstract protected function title(): string;

    /**
     * The window's rows, each with at least `key`, `label`, `orders` and `revenue`.
     *
     * @return list<array<string, mixed>>
     */
    abstract protected function rows(Period $period): array;

    /** Extra columns a subclass shows between the label and the money. @return list<TextColumn> */
    protected function extraColumns(): array
    {
        return [];
    }

    protected function ordersHeading(): string
    {
        return 'فروش';
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading($this->title())
            ->description(fn (): HtmlString => new HtmlString(
                'جمع <b>'.e(self::toman($this->total())).'</b> · <span class="jj-nowrap">'.e($this->period()->rangeLabel()).'</span>'
            ))
            ->records(fn (): array => $this->folded())
            ->paginated(false)
            ->emptyStateHeading('در این بازه فروشی ثبت نشده است')
            ->emptyStateIcon('heroicon-o-chart-bar')
            ->columns([
                TextColumn::make('label')->label('عنوان')->wrap(),
                ...$this->extraColumns(),
                TextColumn::make('orders')->label($this->ordersHeading())
                    ->formatStateUsing(fn ($state): string => self::fa((int) $state))
                    ->alignEnd(),
                TextColumn::make('revenue')->label('درآمد (تومان)')
                    ->formatStateUsing(fn ($state): string => self::fa((int) $state))
                    ->alignEnd(),
                TextColumn::make('share')->label('سهم')
                    ->html()
                    ->formatStateUsing(fn ($state): HtmlString => self::shareBar((float) $state)),
            ]);
    }

    /** @return list<array<string, mixed>> */
    private function cachedRows(): array
    {
        $period = $this->period();

        return $this->figure('breakdown:'.static::class, $period, fn () => $this->rows($period));
    }

    private function total(): int
    {
        return array_sum(array_column($this->cachedRows(), 'revenue'));
    }

    /**
     * The top rows by revenue, the remainder as «سایر», each with its share of the total.
     *
     * @return array<string, array<string, mixed>>
     */
    private function folded(): array
    {
        $rows = $this->cachedRows();
        usort($rows, fn (array $a, array $b) => $b['revenue'] <=> $a['revenue']);
        $total = array_sum(array_column($rows, 'revenue'));

        $top = array_slice($rows, 0, self::TOP_N);
        $rest = array_slice($rows, self::TOP_N);
        if ($rest !== []) {
            $other = ['key' => 'other', 'label' => 'سایر ('.self::fa(count($rest)).' مورد)'];
            foreach (['orders', 'revenue', 'members', 'active'] as $field) {
                if (array_key_exists($field, $rest[0])) {
                    $other[$field] = array_sum(array_column($rest, $field));
                }
            }
            $top[] = $other;
        }

        $out = [];
        foreach ($top as $row) {
            $row['share'] = $total > 0 ? $row['revenue'] / $total * 100 : 0.0;
            $out[(string) $row['key']] = $row;
        }

        return $out;
    }

    /** The share as a figure with a thin bar beside it — the ranking readable at a glance. */
    private static function shareBar(float $pct): HtmlString
    {
        $width = max(0.0, min(100.0, $pct));

        return new HtmlString(
            '<div style="display:flex;align-items:center;gap:.5rem;min-width:5.5rem;max-width:9rem">'
            .'<span style="flex:1;height:6px;border-radius:3px;background:rgba(120,131,156,.16);overflow:hidden">'
            .'<span style="display:block;height:100%;width:'.number_format($width, 1, '.', '').'%;background:#7060f7;border-radius:3px"></span>'
            .'</span>'
            .'<span style="font-variant-numeric:tabular-nums;white-space:nowrap">'.Jalali::digits(number_format($pct, 1)).'٪</span>'
            .'</div>'
        );
    }
}
