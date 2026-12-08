<?php

namespace App\Filament\Store\Resources\Panels\Tables;

use App\Models\Panel;
use App\Panels\PanelType;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PanelsTable
{
    /**
     * List and edit only — there is no delete here, deliberately.
     *
     * `accounts.panel_id` cascades, so removing a panel deletes the bot's record of every live
     * service on it: the customers keep working clients while nothing can renew, top up, migrate or
     * refund them. A panel is deleted only through PanelTeardown, behind a confirmation that names
     * those services and who will be told (the bot's PanelScreen, the admin console's
     * PanelDeletion); a door without that screen in front of it would be a way around it.
     */
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('نام')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label('نوع')
                    ->formatStateUsing(fn (?string $state): string => PanelType::LABELS[$state] ?? (string) $state)
                    ->badge(),
                TextColumn::make('base_url')
                    ->label('آدرس')
                    ->limit(40)
                    ->copyable()
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'active' => 'فعال',
                        'disabled' => 'غیرفعال',
                        default => 'خارج از دسترس',
                    })
                    ->color(fn (?string $state): string => $state === 'active' ? 'success' : 'danger'),
                // «نمایش در فروشگاه» — a panel can be healthy and deliberately not sold from, and a
                // seller looking for «why is nobody buying from this server» needs to see the two
                // apart. Read-only here because it is a switch the bot owns.
                IconColumn::make('shop_hidden')
                    ->label('در فروشگاه')
                    ->state(fn (Panel $record): bool => $record->sellsInShop())
                    ->boolean(),
                TextColumn::make('locations_count')
                    ->label('لوکیشن‌ها')
                    ->counts('locations')
                    ->badge(),
                TextColumn::make('sort_order')
                    ->label('ترتیب')
                    ->sortable()
                    ->toggleable(),
            ])
            // The order customers see (PanelOrder), ties by id — the same list the bot draws.
            ->defaultSort(fn ($query) => $query->orderBy('sort_order')->orderBy('id'))
            ->recordActions([
                EditAction::make(),
            ]);
    }
}
