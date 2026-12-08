<?php

namespace App\Filament\Resources\Operators\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;

class OperatorForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('حساب اپراتور')
                    ->description('این افراد به پنل وب مدیریت دسترسی دارند — جدا از ادمین‌های ربات.')
                    ->icon('heroicon-o-user-circle')
                    ->schema([
                        TextInput::make('name')
                            ->label('نام')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->label('ایمیل')
                            ->email()
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->maxLength(255),
                        // Hashed by the model's `password` cast, so this must hand it the PLAIN
                        // value. `dehydrated(fn ($state) => filled($state))` is what keeps an edit
                        // that leaves the field blank from writing an empty password — without it,
                        // opening an operator and saving anything at all locks them out.
                        TextInput::make('password')
                            ->label('گذرواژه')
                            ->password()
                            ->revealable()
                            ->helperText('برای تغییرنکردن گذرواژه، این فیلد را خالی بگذارید.')
                            ->dehydrated(fn ($state) => filled($state))
                            ->required(fn (string $operation) => $operation === 'create')
                            ->minLength(8)
                            ->maxLength(255)
                            ->dehydrateStateUsing(fn (?string $state) => filled($state) ? Hash::make($state) : null),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

            ]);
    }
}
