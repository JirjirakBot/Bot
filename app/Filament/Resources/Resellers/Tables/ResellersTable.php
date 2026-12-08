<?php

namespace App\Filament\Resources\Resellers\Tables;

use App\Jobs\SendCustomerNoticeJob;
use App\Models\AuditLog;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\AdminFormat;
use App\Support\Jalali;
use App\Support\ResellerBotState;
use App\Support\ResellerProgram;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Password;

class ResellersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست نمایندگی‌ها')
            ->defaultSort('id', 'desc')
            // Who the reseller is and what they run, in one read: no N+1 per row.
            // `$query` by name: Filament injects closure arguments by their name, not their type.
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['botUser:id,first_name,username,telegram_id', 'ownTenant:id,bot_username', 'parentTenant:id,name'])
                ->withCount(['bots as live_bots_count' => fn (Builder $b) => $b->whereNull('removed_at')]))
            ->columns([
                TextColumn::make('id')->label('شناسه')->sortable()->toggleable(isToggledHiddenByDefault: true),
                // The person, not a bare Telegram number: name, then @username · id under it.
                TextColumn::make('reseller')
                    ->label('نماینده')
                    ->state(fn (Reseller $r) => $r->botUser?->first_name ?: ($r->botUser?->username ?: 'بدون نام'))
                    ->formatStateUsing(function (string $state, Reseller $r) {
                        $u = $r->botUser;
                        $sub = trim(($u?->username ? "\u{2066}@{$u->username}\u{2069} · " : '').Jalali::digits((string) ($u?->telegram_id ?? '')), ' ·');

                        return AdminFormat::who($state, $sub);
                    })
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas('botUser', fn (Builder $u) => $u
                        ->where('first_name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%")
                        ->orWhere('telegram_id', 'like', "%{$search}%"))),
                TextColumn::make('parentTenant.name')->label('فروشگاه مادر')->searchable()->sortable()
                    ->formatStateUsing(fn (?string $state) => AdminFormat::who($state)),
                // Their own bots: the primary's handle and how many of the allowed they run.
                TextColumn::make('live_bots_count')
                    ->label('ربات‌ها')
                    ->formatStateUsing(fn ($state, Reseller $r) => ($r->ownTenant?->bot_username ? "\u{2066}@{$r->ownTenant->bot_username}\u{2069}" : 'بدون ربات'))
                    ->description(fn (Reseller $r) => Jalali::digits((string) (int) $r->live_bots_count).' از '.Jalali::digits((string) $r->maxBots()).' ربات مجاز')
                    ->sortable(),
                TextColumn::make('botUser.telegram_id')->label('شناسهٔ تلگرام')->searchable()->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('tier')
                    ->label('سطح')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'advanced' ? 'پیشرفته' : 'عادی')
                    ->toggleable(),
                TextColumn::make('credit')
                    ->label('اعتبار')
                    ->formatStateUsing(fn ($state) => Jalali::digits(number_format((int) $state)).' تومان')
                    ->color(fn ($state) => (int) $state < 0 ? 'danger' : null)
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('discount_percent')->label('تخفیف')->suffix('٪')->toggleable(),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'pending' => 'در انتظار',
                        'active' => 'فعال',
                        'suspended' => 'تعلیق‌شده',
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'active' => 'success',
                        'suspended' => 'danger',
                        default => 'warning',
                    })
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('تاریخ عضویت')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('وضعیت')->options([
                    'pending' => 'در انتظار', 'active' => 'فعال', 'suspended' => 'تعلیق‌شده',
                ]),
                SelectFilter::make('parentTenant')->label('فروشگاه مادر')->relationship('parentTenant', 'name')->searchable()->preload(),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('adjustCredit')
                        ->label('اصلاح اعتبار')
                        ->icon('heroicon-o-currency-dollar')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading('اصلاح اعتبار نماینده')
                        ->schema([
                            TextInput::make('amount')
                                ->label('مبلغ (تومان)')
                                ->numeric()
                                ->required()
                                ->helperText('برای افزایش عدد مثبت و برای کاهش عدد منفی وارد کنید. کاهش هیچ‌وقت از اعتبار فعلی بیشتر نمی‌شود و به نماینده پیام داده می‌شود.'),
                        ])
                        ->action(function (array $data, Reseller $record): void {
                            $amount = (int) $data['amount'];
                            if ($amount === 0) {
                                Notification::make()->title('مبلغ صفر اعمال نشد')->warning()->send();

                                return;
                            }
                            if ($amount < 0) {
                                // The bot's «➖ کسر از اعتبار» rules: never past what the reseller
                                // holds (checked under the row lock — Reseller::deductCredit), and
                                // the reseller is told. adjustCredit() with a minus had neither, so
                                // a typo took a reseller into debt in silence.
                                $take = -$amount;
                                if (! $record->deductCredit($take, 'کسر اعتبار توسط اپراتور پنل')) {
                                    Notification::make()
                                        ->title('چیزی کسر نشد')
                                        ->body('اعتبار نماینده '.number_format((int) $record->credit).' تومان است و این مبلغ را پوشش نمی‌دهد.')
                                        ->danger()->send();

                                    return;
                                }
                                AuditLog::record($record->parent_tenant_id, 'reseller.credit_deducted', null, $record, [
                                    'amount' => $take, 'balance_after' => (int) $record->credit, 'via' => 'panel',
                                ]);
                                if ($record->bot_user_id) {
                                    SendCustomerNoticeJob::dispatch((int) $record->bot_user_id, $record->debitNotice($take));
                                }
                                Notification::make()->title('از اعتبار نماینده کسر شد')->success()->send();

                                return;
                            }
                            $record->adjustCredit($amount, 'تنظیم اعتبار توسط اپراتور پنل');
                            AuditLog::record($record->parent_tenant_id, 'reseller.credit_adjusted', null, $record, ['amount' => $amount]);
                            Notification::make()->title('اعتبار نماینده اصلاح شد')->success()->send();
                        }),

                    Action::make('webLogin')
                        ->label('دسترسی پنل وب')
                        ->icon('heroicon-o-globe-alt')
                        ->color('info')
                        ->modalHeading('تنظیم دسترسی پنل وب')
                        ->modalDescription('ایمیل و رمز ورود نماینده به پنل وب را تعیین کنید.')
                        ->fillForm(fn (Reseller $record) => ['email' => $record->email])
                        ->schema([
                            TextInput::make('email')->label('ایمیل ورود')->email()->required(),
                            TextInput::make('password')
                                ->label('رمز عبور جدید')
                                ->password()
                                ->revealable()
                                ->required()
                                ->rule(Password::default())
                                ->helperText('نماینده با این اطلاعات از مسیر /reseller وارد می‌شود.'),
                        ])
                        ->action(function (array $data, Reseller $record): void {
                            // password cast = 'hashed' → assigning the plaintext hashes it once.
                            $record->forceFill(['email' => $data['email'], 'password' => $data['password']])->save();
                            AuditLog::record($record->parent_tenant_id, 'reseller.web_login_set', null, $record);
                            Notification::make()->title('دسترسی پنل وب تنظیم شد')->success()->send();
                        }),

                    Action::make('apiAccess')
                        ->label(fn (Reseller $record) => $record->api_enabled ? 'خاموش کردن API' : 'روشن کردن API')
                        ->icon('heroicon-o-code-bracket')
                        ->color(fn (Reseller $record) => $record->api_enabled ? 'danger' : 'success')
                        ->requiresConfirmation()
                        ->modalHeading(fn (Reseller $record) => $record->api_enabled ? 'خاموش کردن API نماینده' : 'روشن کردن API نماینده')
                        // The consequence is spelled out because it is not obvious: this is not a
                        // read-only reporting API, it can spend the reseller's credit line over HTTP.
                        ->modalDescription(fn (Reseller $record) => $record->api_enabled
                            ? 'با خاموش کردن، تمام درخواست‌های API این نماینده رد می‌شود (توکن پاک نمی‌شود).'
                            : 'با روشن کردن، این نماینده می‌تواند از سایت خودش سرویس بسازد و تمدید کند و از اعتبارش کسر شود.')
                        ->action(function (Reseller $record): void {
                            $on = ! $record->api_enabled;
                            // No token is minted here: only its hash is kept, so one made now could never be
                            // shown. The reseller's «اتصال API» page makes one, and shows it once, when there is none.
                            $record->update(['api_enabled' => $on]);
                            AuditLog::record($record->parent_tenant_id, $on ? 'reseller.api_enabled' : 'reseller.api_disabled', null, $record);
                            Notification::make()->title($on ? 'API نماینده روشن شد' : 'API نماینده خاموش شد')->success()->send();
                        }),

                    Action::make('toggleStatus')
                        ->label(fn (Reseller $record) => $record->status === 'active' ? 'تعلیق نماینده' : 'فعال‌سازی')
                        ->icon(fn (Reseller $record) => $record->status === 'active' ? 'heroicon-o-pause-circle' : 'heroicon-o-play-circle')
                        ->color(fn (Reseller $record) => $record->status === 'active' ? 'danger' : 'success')
                        ->requiresConfirmation()
                        ->action(function (Reseller $record): void {
                            $new = $record->status === 'active' ? 'suspended' : 'active';
                            $record->update(['status' => $new]);
                            // Keep every white-label bot in step — reactivating restores only the bots
                            // that were running before, never one disabled on its own or paused.
                            $record->syncBotStatuses();
                            AuditLog::record($record->parent_tenant_id, $new === 'suspended' ? 'reseller.suspended' : 'reseller.reactivated', null, $record);
                            Notification::make()->title($new === 'active' ? 'نماینده فعال شد' : 'نماینده تعلیق شد')->success()->send();
                        }),

                    Action::make('maxBots')
                        ->label('سقف ربات')
                        ->icon('heroicon-o-cpu-chip')
                        ->color('gray')
                        ->modalHeading('سقف تعداد ربات نماینده')
                        ->fillForm(fn (Reseller $record) => ['max_bots' => $record->maxBots()])
                        ->schema([
                            TextInput::make('max_bots')
                                ->label('حداکثر ربات')
                                ->numeric()
                                ->minValue(0)
                                ->maxValue(Reseller::MAX_BOTS_CAP)
                                ->required()
                                ->helperText('ربات‌های فعلی حذف نمی‌شوند؛ فقط افزودن ربات تازه محدود می‌شود.'),
                        ])
                        ->action(function (array $data, Reseller $record): void {
                            $max = max(0, min(Reseller::MAX_BOTS_CAP, (int) $data['max_bots']));
                            $record->update(['max_bots' => $max]);
                            // Set on a pending application, approval keeps it.
                            ResellerProgram::markOwnerSet($record, 'max_bots');
                            AuditLog::record($record->parent_tenant_id, 'reseller.max_bots_set', null, $record, ['max_bots' => $max]);
                            Notification::make()->title('سقف ربات ذخیره شد')->success()->send();
                        }),

                    // One bot, not the whole reseller. An admin-disabled bot stays off through a
                    // reseller-wide suspend/reactivate and cannot be resumed by the reseller.
                    Action::make('toggleBot')
                        ->label('ربات‌ها')
                        ->icon('heroicon-o-power')
                        ->color('warning')
                        ->visible(fn (Reseller $record) => $record->liveBots()->exists())
                        ->modalHeading('فعال/غیرفعال‌سازی یک ربات نماینده')
                        ->schema([
                            Select::make('bot_id')
                                ->label('ربات')
                                ->options(fn (Reseller $record) => $record->liveBots()->orderBy('id')->get()
                                    ->mapWithKeys(fn (Tenant $bot) => [$bot->id => ResellerBotState::row($bot, $record).' — '.ResellerBotState::label($bot->resellerBotState($record))])
                                    ->all())
                                ->required(),
                            Select::make('disabled')
                                ->label('وضعیت از طرف مدیر')
                                ->options(['1' => '⛔ غیرفعال', '0' => '✅ فعال'])
                                ->required(),
                        ])
                        ->action(function (array $data, Reseller $record): void {
                            $bot = $record->liveBots()->whereKey((int) $data['bot_id'])->first();
                            if (! $bot) {
                                Notification::make()->title('ربات پیدا نشد')->danger()->send();

                                return;
                            }
                            $disable = (string) $data['disabled'] === '1';
                            $bot->forceFill(['admin_disabled_at' => $disable ? now() : null])->save();
                            $bot->syncResellerBotStatus($record);
                            AuditLog::record($record->parent_tenant_id, $disable ? 'reseller.bot_disabled' : 'reseller.bot_enabled', null, $bot);
                            Notification::make()->title($disable ? 'ربات غیرفعال شد' : 'ربات فعال شد')->success()->send();
                        }),
                ])
                    ->label('عملیات')
                    ->icon('heroicon-m-ellipsis-horizontal')
                    ->color('gray')
                    ->tooltip('عملیات بیشتر'),
            ])
            ->toolbarActions([])
            ->emptyStateHeading('هنوز نمایندگی ثبت نشده است')
            ->emptyStateDescription('نمایندگی‌های تعریف‌شده در ربات، همراه وضعیت اعتبارشان اینجا نمایش داده می‌شوند.')
            ->emptyStateIcon('heroicon-o-user-group');
    }
}
