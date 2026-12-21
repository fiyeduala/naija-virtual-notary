<?php

namespace App\Notifications;

use App\Models\NotarizationRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The courier price for a hard copy that could not be priced at intake.
 * The pay button lives on the dashboard row, so the link goes there.
 */
class DeliveryQuoteNotification extends Notification
{
    use Queueable;

    public function __construct(public NotarizationRequest $request) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $address = collect($this->request->delivery_address ?? [])->filter()->implode(', ');

        return (new MailMessage)
            ->subject('Delivery fee for your hard copy — ' . $this->request->reference)
            ->greeting('Hello ' . ($notifiable->full_name ?? '') . ',')
            ->line('The courier fee to post the stamped hard copy for request ' . $this->request->reference
                . ' is ' . $this->request->displayDeliveryFee() . '.')
            ->line('It will be posted to: ' . $address)
            ->action('Pay the delivery fee', route('client.dashboard'))
            ->line('We post your copy as soon as the fee is paid, and email you the tracking details.')
            ->salutation('— Naija Virtual Notary');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'request_id' => $this->request->id,
            'reference'  => $this->request->reference,
            'type'       => 'delivery_quote',
            'amount'     => $this->request->delivery_fee_minor,
        ];
    }
}
