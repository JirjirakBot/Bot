<?php

namespace App\Filament\Store\Resources\Plans\Schemas;

use App\Filament\Store\Resources\Plans\PlanResource;
use App\Models\Category;
use App\Models\Location;
use App\Models\Plan;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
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
                    ->description('نام، دسته و توضیحی که مشتری می‌بیند.')
                    ->icon('heroicon-o-cube')
                    ->schema([
                        // Options, not ->relationship(): a relationship picker queries the whole
                        // table, so it would offer another shop's categories by name. The shop's own
                        // are the only ones that exist as far as this form is concerned.
                        Select::make('category_id')
                            ->label('دسته‌بندی')
                            ->options(fn (): array => Category::where('tenant_id', PlanResource::shopKey())
                                ->orderBy('sort_order')->pluck('name', 'id')->all())
                            ->searchable()
                            ->required(),
                        TextInput::make('name')
                            ->label('نام پلن')
                            ->placeholder('مثلاً یک‌ماهه ۵۰ گیگ')
                            ->maxLength(60)
                            ->required(),
                        Textarea::make('description')
                            ->label('توضیح')
                            ->rows(2)
                            ->maxLength(400)
                            ->columnSpanFull(),
                        TagsInput::make('badges')
                            ->label('برچسب‌های نمایشی')
                            ->placeholder('مثلاً پرفروش')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('محدودیت‌ها')
                    ->description('مدت، حجم و تعداد دستگاه.')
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
                            ->columnSpanFull(),
                        Toggle::make('start_on_first_use')
                            ->label('زمان از اولین اتصال شروع شود')
                            ->helperText('فقط روی پنل‌هایی که این قابلیت را دارند کار می‌کند.')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('کجا فروخته شود')
                    ->description('این پلن روی کدام لوکیشن‌ها ارائه می‌شود.')
                    ->icon('heroicon-o-globe-alt')
                    ->schema([
                        // A plan with no location cannot be sold: the buy flow looks for a sellable
                        // location on the chosen server and finds none, so the plan is invisible with
                        // nothing on the screen to say why.
                        Select::make('locations')
                            ->label('لوکیشن‌ها')
                            ->relationship(
                                'locations',
                                'name',
                                fn ($query) => $query->where('locations.tenant_id', PlanResource::shopKey()),
                            )
                            ->multiple()
                            ->preload()
                            ->helperText('بدون لوکیشن، این پلن در ربات نمایش داده نمی‌شود.')
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),

                Section::make('قیمت و انتشار')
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
                            ->helperText('خالی = قواعد تخفیف نمایندگی اعمال می‌شود. نمایندهٔ بدون تخفیف (۰٪) همیشه قیمت کامل می‌پردازد.')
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
                            ->numeric()
                            ->default(0)
                            ->required(),
                        Toggle::make('is_active')
                            ->label('پلن فعال باشد')
                            ->default(true)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }
}
