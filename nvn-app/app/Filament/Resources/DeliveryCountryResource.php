<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\AdminOnly;
use App\Filament\Resources\DeliveryCountryResource\Pages;
use App\Models\DeliveryCountry;
use App\Models\DeliveryZone;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Every country in the world, each switched on or off for hard-copy posting.
 * Only switched-on countries appear in the client's address form, and the
 * intake validation refuses any other. The zone decides the price; a country
 * with no zone is quoted by hand after notarization.
 *
 * The 195 rows are seeded by the migration, so there is no create or delete.
 */
class DeliveryCountryResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = DeliveryCountry::class;
    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';
    protected static ?string $navigationGroup = 'Operations';
    protected static ?string $navigationLabel = 'Delivery countries';
    protected static ?int $navigationSort = 61;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\ToggleColumn::make('enabled')->label('We post here'),
                Tables\Columns\SelectColumn::make('delivery_zone_id')->label('Zone (sets the price)')
                    ->options(fn () => DeliveryZone::orderBy('name')->pluck('name', 'id')->all())
                    ->placeholder('No zone — quoted by hand'),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('enabled')->label('We post here'),
                Tables\Filters\SelectFilter::make('delivery_zone_id')->label('Zone')
                    ->options(fn () => DeliveryZone::orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('enable')->label('Post to these')->icon('heroicon-o-check')
                    ->action(fn ($records) => $records->each->update(['enabled' => true]))
                    ->deselectRecordsAfterCompletion(),
                Tables\Actions\BulkAction::make('disable')->label('Stop posting to these')->icon('heroicon-o-x-mark')
                    ->action(fn ($records) => $records->each->update(['enabled' => false]))
                    ->deselectRecordsAfterCompletion(),
                Tables\Actions\BulkAction::make('zone')->label('Put in a zone')->icon('heroicon-o-map')
                    ->form([
                        \Filament\Forms\Components\Select::make('zone')->label('Zone')
                            ->options(fn () => DeliveryZone::orderBy('name')->pluck('name', 'id')->all())
                            ->placeholder('No zone — quoted by hand'),
                    ])
                    ->action(fn ($records, array $data) => $records->each->update(['delivery_zone_id' => $data['zone'] ?: null]))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->defaultSort('name')
            ->paginated([25, 50, 100, 'all']);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListDeliveryCountries::route('/')];
    }
}
