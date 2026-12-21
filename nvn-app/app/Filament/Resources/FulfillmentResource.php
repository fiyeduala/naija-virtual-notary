<?php

namespace App\Filament\Resources;

use App\Enums\RequestStatus;
use App\Filament\Concerns\AdminOnly;
use App\Filament\Resources\FulfillmentResource\Pages;
use App\Models\NotarizationRequest;
use App\Models\Payment;
use App\Notifications\DeliveryQuoteNotification;
use App\Support\AuditLogger;
use App\Support\Delivery;
use App\Support\SettlementMethod;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Hard-copy fulfillment queue: completed requests that asked for a physical copy.
 * Fulfillment state is tracked in intake_data['fulfillment'] to avoid a new
 * table; statuses: pending → printed → dispatched (for a collected copy,
 * "dispatched" means handed over).
 *
 * A posted copy also has a delivery fee (App\Support\Delivery): priced at
 * intake, or quoted here by hand when the address had no price. Dispatch is
 * refused until it is paid, which is the whole point of quoting before
 * posting rather than chasing a courier fee afterwards.
 */
class FulfillmentResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = NotarizationRequest::class;
    protected static ?string $slug = 'fulfillment';
    protected static ?string $navigationIcon = 'heroicon-o-truck';
    protected static ?string $navigationGroup = 'Operations';
    protected static ?string $navigationLabel = 'Hard-copy fulfillment';
    protected static ?string $modelLabel = 'fulfillment';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('hard_copy_requested', true)
            ->where('status', RequestStatus::Completed->value);
    }

    public static function getNavigationBadge(): ?string
    {
        return static::getEloquentQuery()
            ->where(fn ($q) => $q->whereNull('intake_data->fulfillment->state')
                ->orWhere('intake_data->fulfillment->state', 'pending'))
            ->count() ?: null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('reference')->searchable(),
                Tables\Columns\TextColumn::make('client.full_name')->label('Client'),
                Tables\Columns\TextColumn::make('delivery_method')->label('How')
                    ->formatStateUsing(fn ($state) => match ($state) {
                        Delivery::POST => 'Post', Delivery::COLLECT => 'Collect', default => 'Post (older request)',
                    })
                    ->default('—'),
                Tables\Columns\TextColumn::make('delivery_address')->label('Address')
                    ->formatStateUsing(fn ($state) => $state ? collect($state)->filter()->implode(', ') : '—')
                    ->wrap(),
                Tables\Columns\TextColumn::make('delivery_fee_minor')->label('Delivery fee')
                    ->state(fn (NotarizationRequest $r) => static::feeState($r))
                    ->badge()
                    ->color(fn (NotarizationRequest $r) => match (true) {
                        ! $r->wantsPost()                  => 'gray',
                        $r->deliveryAwaitingQuote()        => 'danger',
                        $r->deliveryBalanceMinor() > 0     => 'warning',
                        default                            => 'success',
                    }),
                Tables\Columns\TextColumn::make('intake_data')->label('Fulfillment')
                    ->formatStateUsing(fn ($state) => ucfirst($state['fulfillment']['state'] ?? 'pending'))
                    ->badge()
                    ->color(fn ($state) => match ($state['fulfillment']['state'] ?? 'pending') {
                        'dispatched' => 'success', 'printed' => 'info', default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('completed_at')->dateTime('j M Y')->sortable(),
            ])
            ->actions([
                Tables\Actions\Action::make('quote')
                    ->label(fn (NotarizationRequest $r) => $r->delivery_fee_minor === null ? 'Set delivery fee' : 'Change delivery fee')
                    ->icon('heroicon-o-banknotes')->color('warning')
                    // Only while nothing has been paid against it: changing a
                    // fee somebody already paid would leave the two disagreeing.
                    ->visible(fn (NotarizationRequest $r) => $r->wantsPost() && $r->deliveryPaidMinor() === 0)
                    ->modalDescription('Get the courier\'s price for this address, then enter it here. The client is emailed the fee and can pay it from their dashboard. Nothing should be posted until it is paid.')
                    ->form(fn (NotarizationRequest $r) => [
                        TextInput::make('fee')
                            ->label('Delivery fee (' . ($r->currency === 'USD' ? '$' : '₦') . ')')
                            ->numeric()->minValue(1)->required()
                            ->default($r->delivery_fee_minor !== null ? $r->delivery_fee_minor / 100 : null),
                    ])
                    ->action(fn (NotarizationRequest $r, array $data) => static::setQuote($r, (float) $data['fee'])),

                Tables\Actions\Action::make('recordDeliveryPayment')
                    ->label('Record delivery payment')
                    ->icon('heroicon-o-check-circle')->color('gray')
                    ->visible(fn (NotarizationRequest $r) => $r->deliveryBalanceMinor() > 0)
                    ->modalDescription('For a delivery fee paid outside Paystack: a bank transfer, cash or POS.')
                    ->form([
                        Select::make('method')->options(SettlementMethod::OPTIONS)->required()->default('bank_transfer'),
                        TextInput::make('reference')->label('Bank or receipt reference')->maxLength(120),
                        Textarea::make('note')->rows(2)->maxLength(500),
                    ])
                    ->action(fn (NotarizationRequest $r, array $data) => static::recordOfflinePayment($r, $data)),

                Tables\Actions\Action::make('markPrinted')
                    ->icon('heroicon-o-printer')->color('info')
                    ->action(fn (NotarizationRequest $r) => static::setState($r, 'printed')),

                Tables\Actions\Action::make('dispatch')
                    ->label(fn (NotarizationRequest $r) => $r->wantsCollect() ? 'Handed over' : 'Dispatch')
                    ->icon('heroicon-o-truck')->color('success')
                    ->form(fn (NotarizationRequest $r) => $r->wantsCollect() ? [] : [
                        TextInput::make('tracking')->label('Courier tracking number'),
                    ])
                    ->action(function (NotarizationRequest $r, array $data) {
                        if (! $r->deliveryCleared()) {
                            Notification::make()->danger()
                                ->title($r->deliveryAwaitingQuote() ? 'Set the delivery fee first' : 'The delivery fee is not paid yet')
                                ->body('A posted copy only leaves once its delivery fee is paid.')
                                ->send();

                            return;
                        }

                        static::setState($r, 'dispatched', $data['tracking'] ?? null);
                    }),
            ])
            ->defaultSort('completed_at', 'asc');
    }

    protected static function feeState(NotarizationRequest $r): string
    {
        if ($r->wantsCollect()) {
            return 'Collecting — free';
        }
        if (! $r->wantsPost()) {
            return '—';
        }
        if ($r->deliveryAwaitingQuote()) {
            return 'Needs a quote';
        }

        return $r->displayDeliveryFee() . ($r->deliveryBalanceMinor() > 0 ? ' — unpaid' : ' — paid');
    }

    protected static function setQuote(NotarizationRequest $r, float $major): void
    {
        $minor = (int) round($major * 100);
        $previous = $r->delivery_fee_minor;

        $r->update([
            'delivery_fee_minor' => $minor,
            'delivery_quoted_at' => now(),
        ]);

        AuditLogger::record('delivery.quoted', 'notarization_request', $r->id, [
            'fee'      => $minor,
            'previous' => $previous,
            'currency' => $r->currency,
        ]);

        $r->client?->notify(new DeliveryQuoteNotification($r));

        Notification::make()->success()->title('Delivery fee set')
            ->body('The client has been emailed ' . $r->displayDeliveryFee() . ' and can pay it from their dashboard.')
            ->send();
    }

    protected static function recordOfflinePayment(NotarizationRequest $r, array $data): void
    {
        $amount = $r->deliveryBalanceMinor();

        $payment = Payment::create([
            'request_id'           => $r->id,
            'user_id'              => $r->client_id,
            'type'                 => 'delivery_fee',
            'amount'               => $amount,
            'currency'             => $r->currency,
            'status'               => 'successful',
            'completed_at'         => now(),
            'settlement_method'    => SettlementMethod::exists($data['method'] ?? null) ? $data['method'] : 'other',
            'settlement_reference' => $data['reference'] ?? null,
            'settlement_note'      => $data['note'] ?? null,
            'recorded_by'          => Auth::id(),
        ]);

        AuditLogger::record('delivery.paid_offline', 'notarization_request', $r->id, [
            'payment_id' => $payment->id,
            'amount'     => $amount,
            'method'     => $payment->settlement_method,
        ]);

        Notification::make()->success()->title('Delivery payment recorded')->send();
    }

    protected static function setState(NotarizationRequest $r, string $state, ?string $tracking = null): void
    {
        $intake = $r->intake_data ?? [];
        $intake['fulfillment'] = array_filter([
            'state'    => $state,
            'tracking' => $tracking ?? ($intake['fulfillment']['tracking'] ?? null),
            'updated'  => now()->toIso8601String(),
        ]);
        $r->update(['intake_data' => $intake]);

        AuditLogger::record('fulfillment.' . $state, 'notarization_request', $r->id, ['tracking' => $tracking]);
        Notification::make()->title('Marked ' . $state)->success()->send();
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListFulfillment::route('/')];
    }
}
