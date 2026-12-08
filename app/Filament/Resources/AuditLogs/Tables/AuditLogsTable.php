<?php

namespace App\Filament\Resources\AuditLogs\Tables;

use App\Models\AuditLog;
use App\Services\AdminDashboard;
use App\Support\AdminFormat;
use App\Support\Jalali;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AuditLogsTable
{
    /** Older action codes the dashboard map does not carry. */
    private const LEGACY = [
        'order.refunded' => 'وجه سفارش برگشت خورد',
        'user.blocked' => 'کاربر مسدود شد',
        'user.unblocked' => 'کاربر رفع مسدودی شد',
        'reseller.approved' => 'نمایندگی تأیید شد',
        'reseller.rejected' => 'درخواست نمایندگی رد شد',
        'reseller.suspended' => 'نماینده تعلیق شد',
        'reseller.reactivated' => 'نماینده فعال شد',
        'service.deleted_by_admin' => 'سرویس توسط مدیر حذف شد',
    ];

    /** What the event touched, in the panel's words. */
    private const SUBJECTS = [
        'Tenant' => 'فروشگاه', 'Account' => 'سرویس', 'Payment' => 'پرداخت', 'Order' => 'سفارش',
        'BotUser' => 'کاربر', 'Reseller' => 'نماینده', 'Plan' => 'پلن', 'Panel' => 'سرور',
        'Category' => 'دسته‌بندی', 'Location' => 'لوکیشن',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست رخدادها')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('زمان رخداد')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->sortable(),
                TextColumn::make('action')
                    ->label('رخداد')
                    ->badge()
                    // The dashboard's wording (AdminDashboard::ACTIONS) first, so the two screens name
                    // an event the same way; the code itself stays one hover away.
                    ->formatStateUsing(fn (string $state) => isset(AdminDashboard::ACTIONS[$state]) ? AdminDashboard::ACTIONS[$state][0] : (self::LEGACY[$state] ?? AdminDashboard::describe($state)[0]))
                    ->color(fn (string $state) => match (AdminDashboard::describe($state)[1]) {
                        'green' => 'success',
                        'rose' => 'danger',
                        'amber' => 'warning',
                        'sky' => 'info',
                        'primary', 'pink' => 'primary',
                        default => 'gray',
                    })
                    ->tooltip(fn (string $state) => $state)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('tenant.name')->label('فروشگاه')->searchable()->placeholder('سراسری')
                    ->formatStateUsing(fn (?string $state) => AdminFormat::who($state)),
                // Who did it: a Telegram admin, a panel operator (their e-mail rides in `changes.by`),
                // or the system's own jobs — never a bare «سامانه» for an operator's click.
                TextColumn::make('actor')
                    ->label('انجام‌دهنده')
                    ->state(fn (AuditLog $record) => self::actor($record))
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('actor_id', 'like', "%{$search}%")),
                TextColumn::make('subject_type')
                    ->label('موضوع')
                    ->formatStateUsing(fn (?string $state, AuditLog $record) => $state
                        ? (self::SUBJECTS[class_basename($state)] ?? class_basename($state)).($record->subject_id ? ' #'.Jalali::digits((string) $record->subject_id) : '')
                        : '—')
                    ->placeholder('—'),
                TextColumn::make('changes')
                    ->label('جزئیات')
                    ->state(fn (AuditLog $record) => self::details($record->changes))
                    ->placeholder('—')
                    ->limit(70)
                    ->tooltip(fn (AuditLog $record) => $record->changes ? json_encode($record->changes, JSON_UNESCAPED_UNICODE) : null)
                    ->wrap(),
            ])
            ->filters([
                // An admin opening a report is recorded for accountability, but it is not a change:
                // on by default, the list shows what changed; one tap shows the views too.
                Filter::make('changes_only')
                    ->label('فقط تغییرات (بدون مشاهده‌ها)')
                    ->default()
                    ->query(fn (Builder $query) => $query->where('action', 'not like', '%.viewed')),
                SelectFilter::make('tenant')->label('فروشگاه')->relationship('tenant', 'name')->searchable()->preload(),
            ])
            ->recordActions([])
            ->toolbarActions([])
            ->emptyStateHeading('هنوز رخدادی ثبت نشده است')
            ->emptyStateDescription('کارهای مدیریتی و تغییرات مهم اینجا ثبت می‌شوند.')
            ->emptyStateIcon('heroicon-o-clipboard-document-list');
    }

    /** The words for the keys an audit entry carries most often; anything else keeps its key. */
    private const KEYS = [
        'amount' => 'مبلغ', 'price' => 'قیمت', 'rail' => 'روش', 'via' => 'از راه', 'username' => 'نام کاربری',
        'order' => 'سفارش', 'order_id' => 'سفارش', 'data_gb' => 'حجم', 'max_users' => 'کاربر', 'period' => 'دوره',
        'reason' => 'دلیل', 'status' => 'وضعیت', 'days' => 'روز', 'count' => 'تعداد', 'telegram_id' => 'تلگرام',
    ];

    /** «ادمین تلگرام ۲۱۲…», an operator's e-mail, or the system (and which of its jobs). */
    private static function actor(AuditLog $log): string
    {
        if ($log->actor_id) {
            return 'تلگرام '.Jalali::digits((string) $log->actor_id);
        }
        $by = is_array($log->changes) ? (string) ($log->changes['by'] ?? '') : '';
        if (str_starts_with($by, 'system:')) {
            return 'سامانه · '.substr($by, 7);
        }

        return $by !== '' ? $by : 'سامانه';
    }

    /** The entry's details as «مبلغ: ۱۵۲٬۰۰۰ · روش: card», the actor left out (it has its column). */
    private static function details(mixed $changes): ?string
    {
        if (! is_array($changes) || $changes === []) {
            return null;
        }
        $out = [];
        foreach ($changes as $key => $value) {
            if ($key === 'by' || $value === null || is_array($value)) {
                continue;
            }
            $label = self::KEYS[$key] ?? $key;
            $text = in_array($key, ['amount', 'price'], true) && is_numeric($value)
                ? AdminFormat::money((int) $value)
                : (is_bool($value) ? ($value ? 'بله' : 'خیر') : (string) $value);
            $out[] = "{$label}: {$text}";
        }

        return $out === [] ? null : implode(' · ', array_slice($out, 0, 5));
    }
}
