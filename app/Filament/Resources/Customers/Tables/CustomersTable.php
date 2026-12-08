<?php

namespace App\Filament\Resources\Customers\Tables;

use App\Bot\Screens\UserAdminScreen;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Services\WalletService;
use App\Support\AdminFormat;
use App\Support\Jalali;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class CustomersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست کاربران')
            ->defaultSort('id', 'desc')
            ->columns([
                // The person in one column — name, then @username · Telegram id — and each part still
                // searchable; the bare id and username stay one tap away in the column picker.
                TextColumn::make('first_name')->label('کاربر')
                    ->searchable(['first_name', 'username', 'telegram_id'])
                    // A state for every row, so a user with no first name still gets the formatter.
                    ->state(fn (BotUser $record) => $record->first_name ?: ($record->username ?: (string) $record->telegram_id))
                    ->formatStateUsing(fn ($state, BotUser $record) => AdminFormat::person($record)),
                TextColumn::make('telegram_id')->label('شناسه تلگرام')->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('username')->label('نام کاربری')->placeholder('—')
                    // Isolated left-to-right, so the @ stays in front of a Latin name in an RTL cell.
                    ->formatStateUsing(fn (?string $state) => $state ? "\u{2066}@{$state}\u{2069}" : null)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('tenant.name')->label('فروشگاه')->searchable()->sortable()
                    ->formatStateUsing(fn (?string $state) => AdminFormat::who($state)),
                TextColumn::make('role')
                    ->label('نقش')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'customer' => 'مشتری',
                        'reseller' => 'نماینده',
                        'admin' => 'مدیر',
                        default => $state,
                    })
                    ->toggleable(),
                TextColumn::make('wallet_balance')
                    ->label('موجودی کیف پول')
                    ->formatStateUsing(fn ($state) => Jalali::digits(number_format((int) $state)).' تومان')
                    ->alignEnd()
                    ->sortable(),
                IconColumn::make('is_banned')
                    ->label('دسترسی')
                    ->boolean()
                    ->trueIcon('heroicon-o-no-symbol')
                    ->falseIcon('heroicon-o-check-circle')
                    ->trueColor('danger')
                    ->falseColor('gray'),
                TextColumn::make('created_at')
                    ->label('تاریخ عضویت')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('tenant')->label('فروشگاه')->relationship('tenant', 'name')->searchable()->preload(),
                SelectFilter::make('role')->label('نقش')->options(['customer' => 'مشتری', 'reseller' => 'نماینده', 'admin' => 'مدیر']),
                TernaryFilter::make('is_banned')->label('کاربران مسدود'),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('toggleBan')
                        ->label(fn (BotUser $record) => $record->is_banned ? 'رفع مسدودی' : 'مسدود کردن')
                        ->icon(fn (BotUser $record) => $record->is_banned ? 'heroicon-o-lock-open' : 'heroicon-o-no-symbol')
                        ->color(fn (BotUser $record) => $record->is_banned ? 'success' : 'danger')
                        ->requiresConfirmation()
                        ->action(function (BotUser $record): void {
                            // is_banned is mass-assignment guarded → forceFill.
                            $record->forceFill(['is_banned' => ! $record->is_banned])->save();
                            AuditLog::record($record->tenant_id, $record->is_banned ? 'user.blocked' : 'user.unblocked', null, $record);
                            Notification::make()->title($record->is_banned ? 'دسترسی کاربر مسدود شد' : 'مسدودی کاربر برداشته شد')->success()->send();
                        }),

                    Action::make('adjustWallet')
                        ->label('اصلاح موجودی')
                        ->icon('heroicon-o-wallet')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading('اصلاح موجودی کیف پول')
                        ->schema([
                            TextInput::make('amount')->label('مبلغ (تومان)')->numeric()->required()
                                ->helperText('برای افزایش عدد مثبت و برای کاهش عدد منفی وارد کنید.'),
                        ])
                        ->action(fn (array $data, BotUser $record) => self::adjustWallet($record, (int) $data['amount'])),
                ])
                    ->label('عملیات')
                    ->icon('heroicon-m-ellipsis-horizontal')
                    ->color('gray')
                    ->tooltip('عملیات بیشتر'),
            ])
            ->emptyStateHeading('هنوز کاربری عضو نشده است')
            ->emptyStateDescription('هر کسی ربات یکی از فروشگاه‌ها را شروع کند، اینجا می‌آید.')
            ->emptyStateIcon('heroicon-o-users')
            ->toolbarActions([]);
    }

    /** The largest «اصلاح موجودی» accepted — a typo of extra zeros, not a figure anybody means. */
    public const MAX_ADJUSTMENT = 1_000_000_000_000;

    /** «اصلاح موجودی»: a signed amount — positive credits, negative debits. */
    public static function adjustWallet(BotUser $record, int $amount): void
    {
        if ($amount === 0) {
            Notification::make()->title('مبلغ صفر اعمال نشد')->warning()->send();

            return;
        }
        // An unbounded integer field: «99999999999999999999» credited 9.2×10¹⁸ to an empty wallet.
        if (abs($amount) > self::MAX_ADJUSTMENT) {
            Notification::make()->title('مبلغ نامعتبر است')->body('مبلغ بیش از حد بزرگ است؛ دوباره وارد کنید.')->danger()->send();

            return;
        }
        $wallet = app(WalletService::class);
        try {
            $txn = $amount >= 0
                ? $wallet->credit($record, $amount, 'adjustment', 'Admin adjustment')
                : $wallet->debit($record, abs($amount), 'adjustment', 'Admin adjustment', notify: false);
        } catch (InsufficientWalletBalanceException) {
            Notification::make()->title('اصلاح موجودی انجام نشد')->body('موجودی کاربر برای این کسر کافی نیست.')->danger()->send();

            return;
        } catch (\Throwable $e) {
            // Its message may be SQL; the operator gets a sentence and the log gets the reason.
            report($e);
            Notification::make()->title('اصلاح موجودی انجام نشد')->body('خطای داخلی رخ داد؛ جزئیات در گزارش خطاها ثبت شد.')->danger()->send();

            return;
        }

        // Everything below happens AFTER the money moved, outside the try above: nothing here may
        // turn a completed change into «انجام نشد» — an operator who retries would move it twice.
        AuditLog::record($record->tenant_id, 'wallet.adjusted', null, $record, [
            'amount' => $amount,
            'balance_after' => (int) $txn->balance_after,
            // A panel operator is an admin-panel user, not a Telegram id — named here so «who did it?»
            // has the same answer from the web as from the bot.
            'by' => 'panel',
            'user_id' => auth()->id(),
        ]);
        // Same notices, and the same wording, as the bot's «💰 کیف پول».
        $notice = $amount >= 0
            ? $wallet->notifyCredit($record, $amount, UserAdminScreen::CREDIT_REASON, byAdmin: true)
            : $wallet->notifyDebit($record, abs($amount), (int) $txn->balance_after, 'adjustment', byAdmin: true, reason: UserAdminScreen::DEBIT_REASON);
        Notification::make()->title(number_format(abs($amount)).' تومان '.($amount >= 0 ? 'افزوده شد' : 'کسر شد').' — موجودی جدید: '.number_format((int) $txn->balance_after))
            ->body(UserAdminScreen::adjustmentNotice($notice))
            ->status(in_array($notice, [null, WalletService::QUEUED], true) ? 'success' : 'warning')
            ->send();
    }
}
