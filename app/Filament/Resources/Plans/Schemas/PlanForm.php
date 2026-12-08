<?php

namespace App\Filament\Resources\Plans\Schemas;

use App\Models\Plan;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class PlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('معرفی پلن')
                    ->description('نام، دسته‌بندی و محل نمایش پلن را تعیین کنید.')
                    ->icon('heroicon-o-cube')
                    ->schema([
                        Select::make('tenant_id')
                            ->label('فروشگاه')
                            ->relationship('tenant', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),
                        Select::make('category_id')
                            ->label('دسته‌بندی')
                            ->relationship('category', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),
                        TextInput::make('name')
                            ->label('نام پلن')
                            ->placeholder('مثلاً یک‌ماهه ۵۰ گیگ')
                            ->required()
                            ->columnSpanFull(),
                        TagsInput::make('badges')
                            ->label('برچسب‌های نمایشی')
                            ->placeholder('مثلاً پرفروش')
                            ->helperText('با Enter هر برچسب را ثبت کنید.')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('محدودیت‌ها و تحویل')
                    ->description('مدت، حجم، دستگاه و پروتکل‌های قابل ارائه را مشخص کنید.')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->schema([
                        // Days, plus up to 23 extra hours below — «۱۲ ساعته» is 0 days + 12 hours. Zero
                        // days is allowed only when the hours make up a length.
                        TextInput::make('duration_days')
                            ->label('مدت اعتبار')
                            ->suffix('روز')
                            ->minValue(0)
                            ->maxValue(Plan::MAX_DAYS)
                            ->required()
                            ->numeric()
                            ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                if ((int) $value * 24 + (int) $get('duration_hours') < 1) {
                                    $fail('مدت پلن باید دست‌کم یک ساعت باشد.');
                                }
                            }),
                        TextInput::make('duration_hours')
                            ->label('ساعت اضافه')
                            ->suffix('ساعت')
                            ->helperText('برای پلن ساعتی؛ روی روزها اضافه می‌شود (۰ تا ۲۳).')
                            ->minValue(0)
                            ->maxValue(23)
                            ->integer(),
                        TextInput::make('data_limit_gb')
                            ->label('حجم')
                            ->suffix('گیگابایت')
                            ->helperText('برای حجم نامحدود خالی بگذارید. کمتر از یک گیگ هم می‌شود، مثلاً 0.5.')
                            ->minValue(0)
                            // Fractions are sellable («0.5 گیگ»); a browser's default integer step
                            // would refuse them before the server ever saw the value.
                            ->step(0.01)
                            ->numeric(),
                        TextInput::make('ip_limit')
                            ->label('تعداد دستگاه')
                            ->helperText('برای بدون محدودیت خالی بگذارید.')
                            ->minValue(0)
                            ->numeric(),
                        TextInput::make('stock')
                            ->label('موجودی قابل فروش')
                            ->helperText('برای فروش نامحدود خالی بگذارید.')
                            ->minValue(0)
                            ->numeric(),
                        TagsInput::make('protocols')
                            ->label('پروتکل‌ها')
                            ->suggestions(['VLESS', 'VMESS', 'TROJAN', 'SHADOWSOCKS'])
                            ->placeholder('VLESS')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('قیمت‌گذاری و انتشار')
                    ->description('قیمت مشتری و نماینده و وضعیت انتشار را کنترل کنید.')
                    ->icon('heroicon-o-banknotes')
                    ->schema([
                        TextInput::make('price_retail')
                            ->label('قیمت مشتری')
                            ->suffix('تومان')
                            ->minValue(0)
                            ->required()
                            ->numeric(),
                        TextInput::make('price_reseller')
                            ->label('قیمت نماینده')
                            ->suffix('تومان')
                            ->helperText('در صورت خالی بودن، قواعد تخفیف نمایندگی اعمال می‌شود. نمایندهٔ بدون تخفیف (۰٪) همیشه قیمت کامل می‌پردازد.')
                            ->minValue(0)
                            ->numeric(),
                        Select::make('visibility')
                            ->label('دسترسی')
                            ->options(['public' => 'عمومی', 'hidden' => 'مخفی', 'reseller_only' => 'فقط نمایندگان'])
                            ->default('public')
                            ->required(),
                        TextInput::make('sort_order')
                            ->label('ترتیب نمایش')
                            ->minValue(0)
                            ->required()
                            ->numeric()
                            ->default(0),
                        Toggle::make('is_active')
                            ->label('پلن فعال باشد')
                            ->default(true)
                            ->required()
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }
}
