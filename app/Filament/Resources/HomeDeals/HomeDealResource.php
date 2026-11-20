<?php

namespace App\Filament\Resources\HomeDeals;

use App\Filament\Resources\HomeDeals\Pages\CreateHomeDeal;
use App\Filament\Resources\HomeDeals\Pages\EditHomeDeal;
use App\Filament\Resources\HomeDeals\Pages\ListHomeDeals;
use App\Models\HomeDeal;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

/**
 * The Deals cards on the home page. Any member of staff can add, change,
 * reorder or hide them; changes show on the website straight away.
 */
class HomeDealResource extends Resource
{
    protected static ?string $model = HomeDeal::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFire;

    protected static string|\UnitEnum|null $navigationGroup = 'Website';

    protected static ?string $navigationLabel = 'Home page deals';

    protected static ?string $modelLabel = 'deal';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            FileUpload::make('image')
                ->label('Image')
                ->image()
                ->imageEditor()
                ->disk('fleet_assets')
                ->directory('deals')
                ->visibility('public')
                ->maxSize(4096)
                ->helperText('A wide photo works best: it is shown 210 pixels tall and cropped to fit. JPG, PNG or WebP, up to 4 MB.')
                ->required()
                ->columnSpanFull(),
            Select::make('kind')
                ->label('Type')
                ->options(array_combine(HomeDeal::KINDS, HomeDeal::KINDS))
                ->default('Flight')
                ->required(),
            TextInput::make('title')
                ->placeholder('Lagos - Heathrow')
                ->required()
                ->maxLength(120),
            TextInput::make('price')
                ->label('Price from')
                ->numeric()
                ->minValue(0)
                ->prefix('₦')
                ->helperText('Leave empty to show the deal without a price.'),
            TextInput::make('note')
                ->label('Note beside the price')
                ->placeholder('United Airways, or /Night')
                ->maxLength(60),
            TextInput::make('link')
                ->label('Opens when clicked')
                ->placeholder('/air or https://…')
                ->helperText('Optional. A page on this website (starting with /) or a full web address.')
                ->rule('regex:#^(/|https?://)#i')
                ->validationMessages(['regex' => 'Start with / for a page on this website, or with https://.'])
                ->maxLength(255),
            DatePicker::make('ends_on')
                ->label('Show until')
                ->helperText('Optional. The deal leaves the home page after this day. The admins and whoever added it are alerted 7, 3 and 1 days before.')
                ->native(false)
                ->minDate(fn (?HomeDeal $record) => $record?->ends_on?->isPast() ? null : today()),
            Toggle::make('is_active')
                ->label('Show on the home page')
                ->default(true)
                ->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                ImageColumn::make('image')->label('')->disk('fleet_assets')->imageHeight(48),
                TextColumn::make('title')->searchable()->description(fn (HomeDeal $record): string => $record->kind),
                TextColumn::make('price')->label('From')->money('NGN')->placeholder('No price'),
                TextColumn::make('note')->placeholder('—'),
                TextColumn::make('ends_on')
                    ->label('Show until')
                    ->date('j M Y')
                    ->placeholder('No end date')
                    ->color(fn (HomeDeal $record): ?string => match (true) {
                        $record->hasEnded() => 'danger',
                        ($record->daysLeft() ?? 99) <= 7 => 'warning',
                        default => null,
                    })
                    ->description(fn (HomeDeal $record): ?string => match (true) {
                        $record->hasEnded() => 'Ended, not shown',
                        ($record->daysLeft() ?? 99) <= 7 => ucfirst($record->endsInWords()),
                        default => null,
                    }),
                TextColumn::make('creator.name')->label('Added by')->placeholder('—')->toggleable(),
                ToggleColumn::make('is_active')->label('Showing'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->emptyStateHeading('No deals yet')
            ->emptyStateDescription('The Deals section is hidden on the home page until one is added.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListHomeDeals::route('/'),
            'create' => CreateHomeDeal::route('/create'),
            'edit' => EditHomeDeal::route('/{record}/edit'),
        ];
    }
}
