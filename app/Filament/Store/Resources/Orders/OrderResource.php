<?php

namespace App\Filament\Store\Resources\Orders;

use App\Bot\Kernel\Guards;
use App\Filament\Store\Concerns\ScopedToShop;
use App\Filament\Store\Resources\Orders\Pages\ListOrders;
use App\Models\Order;
use App\Support\AdminFormat;
use App\Support\AdminLabels;
use App\Support\AdminPanelScope;
use App\Support\Jalali;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Sales, to be read. Refunds, approvals and receipt review stay in the bot, where the money is.
 */
class OrderResource extends Resource
{
    use ScopedToShop {
        canViewAny as shopCanViewAny;
    }

    public static function shopScopes(): array
    {
        return ['finance', 'stats'];
    }

    public static function shopReadOnly(): bool
    {
        return true;
    }

    /**
     * «stats» alone does not open the list for an admin the owner limited to some panels.
     *
     * The list carries every panel's orders and a shop-wide «فروش ۳۰ روز» on top, and the bot shows
     * that admin their own panels' 30 days: the hidden panels would come out by subtraction
     * (AdminPanelScope). «finance» still opens it — receipts and refunds cover every panel anyway, and
     * the owner's panel picker says so.
     */
    public static function canViewAny(): bool
    {
        if (! static::shopCanViewAny()) {
            return false;
        }

        $admin = self::shopAdmin();

        return ! AdminPanelScope::restricted($admin->tenant, (int) $admin->telegram_id)
            || app(Guards::class)->hasScope($admin->tenant, (int) $admin->telegram_id, 'finance');
    }

    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static string|UnitEnum|null $navigationGroup = 'فروش';

    protected static ?string $navigationLabel = 'سفارش‌ها';

    protected static ?string $modelLabel = 'سفارش';

    protected static ?string $pluralModelLabel = 'سفارش‌ها';

    protected static ?int $navigationSort = 10;

    public static function table(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست سفارش‌ها')
            // The people and plans in one read, never a query per row.
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['botUser:id,first_name,username,telegram_id', 'plan:id,name']))
            ->columns([
                TextColumn::make('tracking_number')->label('کد رهگیری')->searchable()->copyable()
                    ->weight('bold')
                    ->extraAttributes(['class' => 'jj-ltr']),
                TextColumn::make('customer')->label('مشتری')
                    ->state(fn (Order $record) => $record->botUser ? (string) $record->botUser->id : null)
                    ->formatStateUsing(fn ($state, Order $record) => AdminFormat::person($record->botUser))
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas('botUser', fn (Builder $u) => $u
                        ->where('first_name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%")
                        ->orWhere('telegram_id', 'like', "%{$search}%"))),
                TextColumn::make('plan.name')->label('پلن')->placeholder('—')->toggleable(),
                TextColumn::make('type')->label('نوع')->badge()->color('gray')
                    ->formatStateUsing(fn (?string $state): string => AdminLabels::orderType($state)),
                TextColumn::make('amount')->label('مبلغ')->weight('bold')->sortable()
                    ->formatStateUsing(fn ($state) => AdminLabels::toman($state)),
                TextColumn::make('status')->label('وضعیت')->badge()
                    ->formatStateUsing(fn (?string $state): string => AdminLabels::orderStatus($state))
                    ->color(fn (?string $state): string => AdminLabels::orderStatusColor($state)),
                TextColumn::make('created_at')->label('تاریخ')->sortable()
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->description(fn (Order $record) => AdminFormat::ago($record->created_at?->getTimestamp())),
            ])
            ->filters([
                SelectFilter::make('status')->label('وضعیت')->options([
                    'pending' => 'در انتظار', 'paid' => 'پرداخت‌شده', 'provisioning' => 'در حال ساخت',
                    'active' => 'فعال', 'failed' => 'ناموفق', 'canceled' => 'لغو', 'refunded' => 'بازگشت',
                ])->multiple(),
                SelectFilter::make('type')->label('نوع')->options([
                    'new' => 'خرید جدید', 'renew' => 'تمدید', 'topup' => 'شارژ کیف پول', 'migrate' => 'انتقال',
                ])->multiple(),
                // Scoped to THIS shop. `Plan` deliberately carries no BelongsToTenant global scope —
                // a reseller sub-bot has to read its parent's catalogue — so a filter's relationship
                // query is not confined by anything unless it says so, and an unqualified one would
                // list every shop's product names in this seller's dropdown.
                SelectFilter::make('plan')
                    ->label('پلن')
                    ->relationship('plan', 'name', fn (Builder $query) => $query->where('tenant_id', self::shopKey()))
                    ->searchable()
                    ->preload(),

                // The same range filters the admin order page carries. A seller asks the
                // date question far more often than the operator does — «فروش این هفته» is the whole
                // reason they open this page — and without it the only tool was sorting by id.
                Filter::make('created_at')
                    ->label('بازهٔ تاریخ')
                    ->schema([
                        DatePicker::make('from')->label('از تاریخ'),
                        DatePicker::make('until')->label('تا تاریخ'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date)))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['from'] ?? null) {
                            $indicators[] = 'از '.Jalali::date($data['from']);
                        }
                        if ($data['until'] ?? null) {
                            $indicators[] = 'تا '.Jalali::date($data['until']);
                        }

                        return $indicators;
                    }),

                Filter::make('amount')
                    ->label('بازهٔ مبلغ')
                    ->schema([
                        TextInput::make('min')->label('از مبلغ (تومان)')->numeric()->minValue(0),
                        TextInput::make('max')->label('تا مبلغ (تومان)')->numeric()->minValue(0),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(($data['min'] ?? '') !== '', fn (Builder $q) => $q->where('amount', '>=', (int) $data['min']))
                        ->when(($data['max'] ?? '') !== '', fn (Builder $q) => $q->where('amount', '<=', (int) $data['max']))),

                // Zero-amount gift/trial/family fulfilments are real orders and NOT revenue, so the
                // list and the shop's own revenue figures only reconcile with this on.
                Filter::make('sales_only')
                    ->label('فقط فروش واقعی (بدون هدیه و تست)')
                    ->query(fn (Builder $query): Builder => $query->sales())
                    ->toggle(),
            ])
            ->filtersFormColumns(2)
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
        ];
    }

    // The header's search finds this shop's orders by tracking code (the scoped query, see ScopedToShop).
    public static function getGloballySearchableAttributes(): array
    {
        return ['tracking_number'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return 'سفارش '.$record->tracking_number;
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return static::getUrl('index', ['search' => (string) $record->tracking_number]);
    }
}
