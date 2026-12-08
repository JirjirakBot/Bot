<?php

namespace App\Filament\Store\Resources\Panels\Schemas;

use App\Panels\PanelType;
use App\Support\PanelUrlValidator;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class PanelForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('مشخصات سرور')
                    ->description('نوع پنل و آدرسی که ربات با آن صحبت می‌کند.')
                    ->icon('heroicon-o-server-stack')
                    ->schema([
                        Select::make('type')
                            ->label('نوع پنل')
                            ->options(PanelType::LABELS)
                            ->required(),
                        TextInput::make('name')
                            ->label('نام نمایشی سرور')
                            ->placeholder('مثلاً سرور آلمان ۱')
                            ->helperText('همین نام در ربات به مشتری نشان داده می‌شود.')
                            ->maxLength(60)
                            ->required(),
                        TextInput::make('base_url')
                            ->label('آدرس پنل')
                            ->placeholder('https://panel.example.com:2053')
                            ->url()
                            // The same gate the bot's panel wizard applies (PanelUrlValidator): this form
                            // used to accept ANY url, so a shop admin could aim the server at the cloud
                            // metadata service or the app's own mysql/redis from the web console even on
                            // an install that turned private hosts off.
                            ->rules([self::outboundRule()])
                            ->required()
                            ->columnSpanFull(),
                        TextInput::make('sub_url_base')
                            ->label('آدرس پایهٔ اشتراک')
                            ->placeholder('https://sub.example.com')
                            ->helperText('اگر لینک اشتراک از دامنهٔ دیگری سرو می‌شود.')
                            ->url()
                            ->rules([self::outboundRule()])
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('اطلاعات ورود')
                    ->description('فقط موارد موردنیاز همان نوع پنل را پر کنید.')
                    ->icon('heroicon-o-key')
                    ->schema([
                        TextInput::make('username')
                            ->label('نام کاربری')
                            ->helperText('در WGPanel جیرجیرک: شناسهٔ کلید API (Key ID).')
                            ->autocomplete('off'),
                        // Both write-only. The stored value is an encrypted cast, so hydrating it
                        // into a form field would put a live credential in the page source for
                        // anybody looking over the seller's shoulder — and an empty field that means
                        // «unchanged» is what every panel wizard in the bot already implies.
                        TextInput::make('password')
                            ->label('رمز عبور')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->helperText('برای حفظ رمز فعلی خالی بگذارید. در WGPanel جیرجیرک: Secret کلید API.')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn ($state): bool => filled($state)),
                        TextInput::make('token')
                            ->label('توکن API')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->helperText('برای حفظ توکن فعلی خالی بگذارید.')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn ($state): bool => filled($state))
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('در فروشگاه')
                    ->description('چه کسانی از این سرور خرید کنند.')
                    ->icon('heroicon-o-building-storefront')
                    ->schema([
                        Select::make('status')
                            ->label('وضعیت')
                            ->options(['active' => 'فعال', 'disabled' => 'غیرفعال'])
                            ->default('active')
                            ->required(),
                        Select::make('audience')
                            ->label('مخاطب')
                            ->options([
                                'all' => 'همه',
                                'customer' => 'فقط مشتریان',
                                'reseller' => 'فقط نمایندگان',
                            ])
                            ->default('all')
                            ->required(),
                        // The same number the bot's «↕️ ترتیب نمایش» writes (PanelOrder): the buy
                        // menu, the free test, and the mini app list servers by it.
                        TextInput::make('sort_order')
                            ->label('ترتیب نمایش')
                            ->helperText('عدد کوچک‌تر زودتر نشان داده می‌شود؛ در ربات با «↕️ ترتیب نمایش» هم قابل تغییر است.')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(65535)
                            // 0 on a new server means «after the others» (Panel::creating).
                            ->default(0)
                            ->required(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    /** Refuses what the bot's own panel wizard refuses — see PanelUrlValidator. */
    private static function outboundRule(): ValidationRule
    {
        return new class implements ValidationRule
        {
            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                if (is_string($value) && trim($value) !== '' && ($error = PanelUrlValidator::validate($value)) !== null) {
                    $fail($error);
                }
            }
        };
    }
}
