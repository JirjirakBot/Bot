<?php

namespace App\Filament\Reseller\Resources\Customers\Tables;

use App\Models\Account;
use App\Models\BotUser;
use App\Support\Jalali;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CustomersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('telegram_id')->label('شناسه تلگرام')->searchable()->copyable(),
                TextColumn::make('first_name')->label('نام')->searchable()->placeholder('بدون نام'),
                TextColumn::make('username')->label('نام کاربری')->prefix('@')->searchable()->toggleable(),
                TextColumn::make('wallet_balance')->label('کیف پول')
                    ->formatStateUsing(fn ($s) => Jalali::digits(number_format((int) $s)).' تومان')->alignEnd()->sortable(),
                TextColumn::make('services')->label('سرویس فعال')
                    ->state(fn (BotUser $u) => Account::where('bot_user_id', $u->id)->where('status', 'active')->count())
                    ->alignEnd(),
                TextColumn::make('note')->label('یادداشت')
                    ->state(fn (BotUser $u) => $u->meta['admin_note'] ?? '—')->wrap()->toggleable(),
                TextColumn::make('created_at')
                    ->label('تاریخ عضویت')
                    ->formatStateUsing(fn ($state) => Jalali::date($state))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('note')
                    ->label('یادداشت')
                    ->icon('heroicon-o-pencil-square')
                    ->fillForm(fn (BotUser $u) => ['note' => $u->meta['admin_note'] ?? ''])
                    ->schema([
                        Textarea::make('note')->label('یادداشت درباره این کاربر')->rows(3)->maxLength(500),
                    ])
                    ->action(function (array $data, BotUser $record): void {
                        $record->update(['meta' => array_merge($record->meta ?? [], ['admin_note' => trim((string) $data['note']) ?: null])]);
                        Notification::make()->title('یادداشت ذخیره شد')->success()->send();
                    }),
            ])
            ->emptyStateHeading('هنوز مشتری‌ای ندارید')
            ->emptyStateDescription('مشتریان پس از شروع ربات شما در این فهرست نمایش داده می‌شوند.')
            ->emptyStateIcon('heroicon-o-users');
    }
}
