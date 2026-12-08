<?php

namespace App\Filament\Resources\Orders\Tables;

use App\Models\Order;
use App\Support\AdminFormat;
use App\Support\CsvExporter;
use App\Support\Jalali;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست سفارش‌ها')
            ->defaultSort('id', 'desc')
            ->headerActions([
                Action::make('export')
                    ->label('دریافت خروجی CSV')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    /*
                     * Exports what is ON SCREEN, filters and all.
                     *
                     * It used to export `Order::query()` — every order on the install — regardless of
                     * what the operator had filtered to. That was survivable while the only filters
                     * were three dropdowns nobody used; with a date range on the page it is a trap:
                     * you filter to one week, tap export, and silently get five thousand rows of
                     * everything, which is worse than no export because the file looks right.
                     *
                     * `getFilteredTableQuery()` is the same query the table itself paginates, so the
                     * two can never disagree. The null fallback is for the case where the action runs
                     * before the table has resolved one.
                     */
                    ->action(fn (HasTable $livewire) => CsvExporter::stream(
                        'orders.csv',
                        ['ID', 'Date', 'Tracking', 'Tenant', 'Customer (TG)', 'Type', 'Status', 'Amount', 'Plan', 'Discount'],
                        ($livewire->getFilteredTableQuery() ?? Order::query())
                            ->with(['tenant', 'botUser', 'plan'])->latest('id')->limit(5000)->get()
                            ->map(fn (Order $o) => [
                                $o->id, $o->created_at, $o->tracking_number, $o->tenant?->name,
                                $o->botUser?->telegram_id, $o->type, $o->status, (int) $o->amount,
                                $o->plan?->name, $o->discount_code,
                            ]),
                    )),
            ])
            // The customer and the shop drawn as people, read in the same query as the page.
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['botUser:id,first_name,username,telegram_id', 'tenant:id,name', 'plan:id,name']))
            ->columns([
                TextColumn::make('tracking_number')->label('کد پیگیری')->searchable()->copyable()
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
                TextColumn::make('tenant.name')->label('فروشگاه')->searchable()->sortable()
                    ->formatStateUsing(fn (?string $state) => AdminFormat::who($state)),
                TextColumn::make('type')
                    ->label('نوع سفارش')
                    ->visibleFrom('2xl')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'new' => 'خرید جدید',
                        'renew' => 'تمدید',
                        'topup' => 'شارژ کیف پول',
                        'migrate' => 'انتقال سرویس',
                        default => $state,
                    })
                    ->sortable(),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'pending' => 'در انتظار',
                        'paid' => 'پرداخت‌شده',
                        'provisioning' => 'در حال ساخت',
                        'active' => 'فعال',
                        'failed' => 'ناموفق',
                        'canceled' => 'لغوشده',
                        'refunded' => 'بازگشت وجه',
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'active', 'paid' => 'success',
                        'failed', 'canceled' => 'danger',
                        'refunded' => 'warning',
                        'provisioning' => 'info',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('amount')
                    ->label('مبلغ')
                    ->formatStateUsing(fn ($state) => Jalali::digits(number_format((int) $state)).' تومان')
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('plan.name')->label('پلن')->placeholder('—')->toggleable()
                    // On a laptop the grid fits without it; from 1536px it has the room.
                    ->visibleFrom('2xl'),
                TextColumn::make('discount_code')->label('کد تخفیف')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('تاریخ ثبت')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->description(fn (Order $record) => AdminFormat::ago($record->created_at?->getTimestamp()))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('وضعیت')->options([
                    'pending' => 'در انتظار', 'paid' => 'پرداخت‌شده', 'provisioning' => 'در حال ساخت',
                    'active' => 'فعال', 'failed' => 'ناموفق', 'canceled' => 'لغوشده', 'refunded' => 'بازگشت وجه',
                ])->multiple(),
                SelectFilter::make('type')->label('نوع سفارش')->options([
                    'new' => 'خرید جدید', 'renew' => 'تمدید', 'topup' => 'شارژ کیف پول', 'migrate' => 'انتقال سرویس',
                ])->multiple(),
                SelectFilter::make('tenant')->label('فروشگاه')->relationship('tenant', 'name')->searchable()->preload(),
                // Searchable but NOT preloaded, unlike the tenant filter beside it: this is the
                // install-wide list, and plans are per-shop — so preloading is one row per plan per
                // tenant, fetched on every render of the page.
                SelectFilter::make('plan')->label('پلن')->relationship('plan', 'name')->searchable(),

                /*
                 * A date RANGE, not a single date. Every question an operator brings to this page is
                 * bounded by one — «what did we sell last week», «show me the day the gateway broke»,
                 * «reconcile this month» — and without it the only way to answer any of them was to
                 * sort by id and scroll.
                 *
                 * whereDate, so «from 2026-08-01 to 2026-08-01» means that whole day rather than the
                 * single instant midnight, which is what a plain >= / <= on a timestamp column gives.
                 */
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

                /*
                 * An amount range, which is how a refund investigation and a fraud check both start.
                 * Cast to int rather than passed through: these arrive as strings from the form, and
                 * `>= '50000'` compares as text on some drivers.
                 */
                Filter::make('amount')
                    ->label('بازهٔ مبلغ')
                    ->schema([
                        TextInput::make('min')->label('از مبلغ (تومان)')->numeric()->minValue(0),
                        TextInput::make('max')->label('تا مبلغ (تومان)')->numeric()->minValue(0),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(($data['min'] ?? null) !== null && $data['min'] !== '', fn (Builder $q) => $q->where('amount', '>=', (int) $data['min']))
                        ->when(($data['max'] ?? null) !== null && $data['max'] !== '', fn (Builder $q) => $q->where('amount', '<=', (int) $data['max'])))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if (($data['min'] ?? '') !== '') {
                            $indicators[] = 'از '.number_format((int) $data['min']).' تومان';
                        }
                        if (($data['max'] ?? '') !== '') {
                            $indicators[] = 'تا '.number_format((int) $data['max']).' تومان';
                        }

                        return $indicators;
                    }),

                // «Real sales only» — the shortcut for the question the numbers on the dashboard
                // answer, so the list and the revenue figures can be reconciled without hand-filtering
                // out the zero-amount gift/trial fulfilments the system mints.
                Filter::make('sales_only')
                    ->label('فقط فروش واقعی (بدون هدیه و تست)')
                    ->query(fn (Builder $query): Builder => $query->sales())
                    ->toggle(),

                Filter::make('has_discount')
                    ->label('فقط سفارش‌های دارای کد تخفیف')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('discount_code'))
                    ->toggle(),
            ])
            ->filtersFormColumns(2)
            ->emptyStateHeading('هنوز سفارشی ثبت نشده است')
            ->emptyStateDescription('سفارش‌های جدید مشتریان در این بخش نمایش داده می‌شوند.')
            ->emptyStateIcon('heroicon-o-shopping-cart')
            ->recordActions([])
            ->toolbarActions([]);
    }
}
