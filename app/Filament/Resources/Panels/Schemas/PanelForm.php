<?php

namespace App\Filament\Resources\Panels\Schemas;

use App\Panels\PanelType;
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
                    ->description('نوع پنل، فروشگاه مالک و آدرس اتصال را مشخص کنید.')
                    ->icon('heroicon-o-server-stack')
                    ->schema([
                        Select::make('tenant_id')
                            ->label('فروشگاه')
                            ->relationship('tenant', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),
                        Select::make('type')
                            ->label('نوع پنل')
                            // The one registry every bot picker reads, so this list cannot fall behind it.
                            ->options(PanelType::LABELS)
                            ->required(),
                        TextInput::make('name')
                            ->label('نام نمایشی سرور')
                            ->placeholder('مثلاً سرور آلمان ۱')
                            ->required(),
                        Select::make('status')
                            ->label('وضعیت')
                            ->options(['active' => 'فعال', 'disabled' => 'غیرفعال', 'unreachable' => 'خارج از دسترس'])
                            ->default('active')
                            ->required(),
                        // Where the server sits in the shop's lists (PanelOrder); smaller first.
                        TextInput::make('sort_order')
                            ->label('ترتیب نمایش')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(65535)
                            // 0 on a new server means «after the others» (Panel::creating).
                            ->default(0)
                            ->required(),
                        TextInput::make('base_url')
                            ->label('آدرس پنل')
                            ->placeholder('https://panel.example.com')
                            ->url()
                            ->required()
                            ->columnSpanFull(),
                        TextInput::make('sub_url_base')
                            ->label('آدرس پایه اشتراک')
                            ->placeholder('https://sub.example.com')
                            ->url()
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make('اطلاعات ورود')
                    ->description('فقط اطلاعات موردنیاز پنل انتخاب‌شده را وارد کنید.')
                    ->icon('heroicon-o-key')
                    ->schema([
                        TextInput::make('username')
                            ->label('نام کاربری')
                            ->helperText('در WGPanel جیرجیرک: شناسهٔ کلید API (Key ID).')
                            ->autocomplete('off'),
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
            ]);
    }
}
