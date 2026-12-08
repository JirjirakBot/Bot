<?php

namespace App\Filament\Resources\Categories\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('مشخصات دسته‌بندی')
                    ->description('گروه‌بندی واضح به مشتری کمک می‌کند سریع‌تر پلن مناسب را پیدا کند.')
                    ->icon('heroicon-o-rectangle-stack')
                    ->schema([
                        Select::make('tenant_id')
                            ->label('فروشگاه')
                            ->relationship('tenant', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),
                        TextInput::make('name')
                            ->label('نام دسته‌بندی')
                            ->placeholder('مثلاً سرویس‌های اقتصادی')
                            ->required(),
                        TextInput::make('icon')
                            ->label('آیکن')
                            ->placeholder('🚀')
                            ->helperText('یک ایموجی کوتاه برای نمایش در منو وارد کنید.'),
                        TextInput::make('default_duration_days')
                            ->label('مدت پیش‌فرض')
                            ->suffix('روز')
                            ->minValue(1)
                            ->numeric(),
                        TextInput::make('sort_order')
                            ->label('ترتیب نمایش')
                            ->minValue(0)
                            ->required()
                            ->numeric()
                            ->default(0),
                        Toggle::make('is_visible')
                            ->label('برای مشتریان نمایش داده شود')
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }
}
