<?php

namespace App\Filament\Store\Resources\Categories;

use App\Filament\Store\Concerns\ScopedToShop;
use App\Filament\Store\Resources\Categories\Pages\ManageCategories;
use App\Models\Category;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The groups the plans hang under — «یک‌ماهه», «سه‌ماهه», «حجمی».
 *
 * Small enough to be one page: a simple resource with the form in a modal, because a shop has four
 * or five of these and a full create/edit route for two fields is three clicks of ceremony.
 */
class CategoryResource extends Resource
{
    use ScopedToShop;

    public static function shopScopes(): array
    {
        return ['catalog'];
    }

    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static string|UnitEnum|null $navigationGroup = 'محصولات و سرورها';

    protected static ?string $navigationLabel = 'دسته‌بندی‌ها';

    protected static ?string $modelLabel = 'دسته';

    protected static ?string $pluralModelLabel = 'دسته‌بندی‌ها';

    protected static ?int $navigationSort = 20;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('نام دسته')
                ->placeholder('مثلاً یک‌ماهه')
                ->maxLength(60)
                ->required(),
            TextInput::make('icon')
                ->label('ایموجی')
                ->placeholder('📦')
                ->maxLength(8),
            TextInput::make('sort_order')
                ->label('ترتیب نمایش')
                ->numeric()
                ->minValue(0)
                ->default(0)
                ->required(),
            Toggle::make('is_visible')
                ->label('در ربات نمایش داده شود')
                ->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('نام')->searchable(),
                TextColumn::make('icon')->label('ایموجی')->placeholder('—'),
                TextColumn::make('plans_count')->label('پلن‌ها')->counts('plans')->badge(),
                IconColumn::make('is_visible')->label('نمایش')->boolean(),
                TextColumn::make('sort_order')->label('ترتیب')->sortable(),
            ])
            ->defaultSort('sort_order')
            ->headerActions([
                CreateAction::make()
                    ->label('افزودن دسته')
                    ->mutateDataUsing(fn (array $data): array => [...$data, 'tenant_id' => self::shopKey()]),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCategories::route('/'),
        ];
    }
}
