<?php

namespace App\Notifications;

use App\Models\NotarizationRequest;
use App\Notifications\Channels\WebPushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent to the client when their notarized document is ready in the dashboard. */
class DocumentReadyNotification extends Notification
{
    use Queueable;

    public function __construct(public NotarizationRequest $request) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database', WebPushChannel::class];
    }

    public function toWebPush(object $notifiable): array
    {
        return [
            'title' => 'Your document is ready',
            'body'  => 'Request ' . $this->request->reference . ' has been notarized. Tap to download.',
            'url'   => route('client.documents.download', $this->request),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Your notarized document is ready — ' . $this->request->reference)
            ->greeting('Hello ' . ($notifiable->full_name ?? '') . ',')
            ->line('Your document for request ' . $this->request->reference . ' has been notarized and is ready in your dashboard.')
            ->action('Download your document', route('client.documents.download', $this->request));

        $r = $this->request;
        if ($r->wantsCollect()) {
            $mail->line('Your stamped hard copy will be ready to collect from: ' . (\App\Support\Delivery::collectionAddress() ?? 'our office')
                . '. We\'ll email you when it is ready. Please bring a photo ID.');
        } elseif ($r->deliveryAwaitingQuote()) {
            $mail->line('You asked for a hard copy by post. We are working out the courier fee and will email you the price; your copy is posted once it is paid.');
        } elseif ($r->wantsPost() && $r->deliveryBalanceMinor() > 0) {
            $mail->line('Your hard copy is ready to post once the delivery fee of ' . $r->displayDeliveryBalance() . ' is paid. You can pay it from your dashboard.');
        } elseif ($r->hard_copy_requested) {
            $mail->line('You requested a hard copy — we\'ll arrange delivery to your address.');
        }

        return $mail->salutation('— Naija Virtual Notary');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'request_id' => $this->request->id,
            'reference'  => $this->request->reference,
            'type'       => 'document_ready',
        ];
    }
}
