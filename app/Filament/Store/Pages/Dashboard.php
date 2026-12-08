<?php

namespace App\Filament\Store\Pages;

use App\Filament\Store\Support\AnalyticsRange;
use App\Filament\Store\Widgets\AnalyticsKpis;
use App\Filament\Store\Widgets\ConversionFunnelChart;
use App\Filament\Store\Widgets\ConversionStats;
use App\Filament\Store\Widgets\NewCustomersChart;
use App\Filament\Store\Widgets\OrdersTrendChart;
use App\Filament\Store\Widgets\ReceiptStats;
use App\Filament\Store\Widgets\RevenueTrendChart;
use App\Filament\Store\Widgets\SalesByGroupTable;
use App\Filament\Store\Widgets\SalesByPanelTable;
use App\Filament\Store\Widgets\SalesByPlanTable;
use App\Filament\Store\Widgets\SalesByRailTable;
use App\Filament\Store\Widgets\SalesBySourceTable;
use App\Filament\Store\Widgets\ServicesStats;
use App\Filament\Store\Widgets\TopTrafficTable;
use App\Models\TenantAdmin;
use App\Support\AdminArt;
use App\Support\Jalali;
use App\Support\StoreAttention;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;

/**
 * The shop owner's dashboard: the at-a-glance summary, then the statistics, all under one filter.
 *
 * The filter row sits above every chart and drives all of them at once — a dashboard whose widgets
 * each kept their own range would show «revenue: last 7 days» beside «by plan: last 30» and invite a
 * comparison that is not one. The statistics widgets need the bot's `stats` scope (see
 * ReadsShopAnalytics); an admin without it still gets the summary and the shortcuts.
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static ?string $navigationLabel = 'داشبورد';

    public function getTitle(): string|Htmlable
    {
        $user = Filament::auth()->user();
        $shop = $user instanceof TenantAdmin ? $user->tenant : null;
        $name = trim((string) ($shop?->brandName() ?? ''));

        return $name !== '' ? $name : 'پنل فروشگاه';
    }

    /**
     * The dashboard's head is the hero (filament.store.hero): the shop's name, what waits for its
     * owner, and the places a seller goes most — the plans/servers buttons that sat here are tiles
     * in it now.
     */
    public function getHeader(): ?View
    {
        $user = Filament::auth()->user();
        $shop = $user instanceof TenantAdmin ? $user->tenant : null;

        return view('filament.store.hero', [
            'shop' => $this->getTitle(),
            'waiting' => StoreAttention::open($shop),
            'date' => Jalali::date(now()),
            'weekday' => now()->locale('fa')->dayName,
            'art' => AdminArt::url('hero'),
        ]);
    }

    /** Scopes the slim range-filter styling to this page: a form elsewhere keeps its section cards. */
    public function getPageClasses(): array
    {
        return ['jj-dashboard-page'];
    }

    public function filtersForm(Schema $schema): Schema
    {
        $custom = fn (Get $get): bool => $get('range') === 'custom';

        return $schema->components([
            Section::make()
                ->schema([
                    Select::make('range')
                        ->label('بازهٔ گزارش')
                        ->options(AnalyticsRange::PRESETS)
                        ->default(AnalyticsRange::DEFAULT)
                        ->selectablePlaceholder(false)
                        ->live(),
                    // Typed Jalali dates rather than a Gregorian picker; see AnalyticsRange.
                    TextInput::make('from')
                        ->label('از تاریخ')
                        ->placeholder('۱۴۰۵/۰۷/۰۱')
                        ->helperText('تاریخ شمسی، مثل ۱۴۰۵/۰۷/۰۱')
                        ->visible($custom)
                        ->live(onBlur: true),
                    TextInput::make('until')
                        ->label('تا تاریخ')
                        ->placeholder('۱۴۰۵/۰۷/۳۰')
                        ->visible($custom)
                        ->live(onBlur: true),
                ])
                ->columns(['default' => 1, 'md' => 3])
                ->columnSpanFull(),
        ]);
    }

    public function getWidgets(): array
    {
        // A seller's order of questions: how is it going (KPIs, revenue), what needs me now
        // (services, receipts), what sold and where it came from, then how visitors convert.
        // ShopOverview's three figures live on in the hero's tiles and the KPIs.
        return [
            AnalyticsKpis::class,
            RevenueTrendChart::class,
            ServicesStats::class,
            ReceiptStats::class,
            OrdersTrendChart::class,
            NewCustomersChart::class,
            SalesByPlanTable::class,
            SalesByPanelTable::class,
            SalesByRailTable::class,
            SalesBySourceTable::class,
            ConversionStats::class,
            ConversionFunnelChart::class,
            SalesByGroupTable::class,
            TopTrafficTable::class,
        ];
    }

    public function getColumns(): int|array
    {
        return ['default' => 1, 'lg' => 2];
    }
}
