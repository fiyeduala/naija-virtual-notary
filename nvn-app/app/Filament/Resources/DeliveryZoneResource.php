<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\AdminOnly;
use App\Filament\Resources\DeliveryZoneResource\Pages;
use App\Models\DeliveryZone;
use App\Support\Delivery;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * A delivery zone is a price for posting a hard copy to an area: a group of
 * countries (assigned on the Delivery countries screen) and/or Nigerian
 * states (picked here). A state listed here beats Nigeria's own zone, which
 * is how "Lagos" can cost less than "the rest of Nigeria".
 *
 * A fee left empty means "quote it by hand": the client is told the fee
 * comes after notarization, and the admin sets it on the fulfillment screen.
 */
class DeliveryZoneResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = DeliveryZone::class;
    protected static ?string $navigationIcon = 'heroicon-o-map';
    protected static ?string $navigationGroup = 'Operations';
    protected static ?string $navigationLabel = 'Delivery zones';
    protected static ?int $navigationSort = 60;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->schema([
                Forms\Components\TextInput::make('name')
                    ->helperText('For you only, e.g. "Lagos", "Rest of Nigeria", "West Africa", "Europe & North America".')
                    ->required()->maxLength(80),
                Forms\Components\TextInput::make('fee_ngn')
                    ->label('Fee for clients paying in naira')
                    ->prefix('₦')->numeric()->minValue(0)
                    ->helperText('Leave empty to quote each delivery by hand after notarization.')
                    ->formatStateUsing(fn ($state) => $state === null ? null : $state / 100)
                    ->dehydrateStateUsing(fn ($state) => static::toMinor($state)),
                Forms\Components\TextInput::make('fee_usd')
                    ->label('Fee for clients paying in dollars')
                    ->prefix('$')->numeric()->minValue(0)
                    ->helperText('Only used when dollar pricing is on. Leave empty to quote by hand.')
                    ->formatStateUsing(fn ($state) => $state === null ? null : $state / 100)
                    ->dehydrateStateUsing(fn ($state) => static::toMinor($state)),
                Forms\Components\Select::make('nigerian_states')
                    ->label('Nigerian states in this zone')
                    ->helperText('Only for an address in Nigeria. A state picked here uses this zone even if '
                        . 'Nigeria itself is in another one. Countries are assigned on the Delivery countries screen.')
                    ->multiple()
                    ->options(array_combine(Delivery::NIGERIAN_STATES, Delivery::NIGERIAN_STATES)),
            ]),
        ]);
    }

    protected static function toMinor($state): ?int
    {
        return ($state === null || $state === '') ? null : (int) round((float) $state * 100);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable(),
                Tables\Columns\TextColumn::make('fee_ngn')->label('₦ fee')
                    ->formatStateUsing(fn ($state) => '₦' . number_format($state / 100))
                    ->placeholder('Quoted by hand'),
                Tables\Columns\TextColumn::make('fee_usd')->label('$ fee')
                    ->formatStateUsing(fn ($state) => '$' . number_format($state / 100, 2))
                    ->placeholder('Quoted by hand'),
                Tables\Columns\TextColumn::make('countries_count')->counts('countries')->label('Countries'),
                Tables\Columns\TextColumn::make('nigerian_states')->label('Nigerian states')
                    ->formatStateUsing(fn ($state) => is_array($state) ? implode(', ', $state) : $state)
                    ->wrap()->placeholder('—'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()
                    ->modalDescription('Its countries and states go back to being quoted by hand. Requests already placed keep the fee they were given.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListDeliveryZones::route('/'),
            'create' => Pages\CreateDeliveryZone::route('/create'),
            'edit'   => Pages\EditDeliveryZone::route('/{record}/edit'),
        ];
    }
}
