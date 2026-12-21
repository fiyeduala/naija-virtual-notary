<?php

namespace App\Http\Controllers\Client;

use App\Enums\RequestStatus;
use App\Http\Controllers\Controller;
use App\Jobs\ReportEventToMeta;
use App\Models\NotarizationRequest;
use App\Models\Payment;
use App\Services\PaystackService;
use App\Services\RequestFulfillmentService;
use App\Support\MetaAttribution;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class RequestPaymentController extends Controller
{
    public function __construct(
        private PaystackService $paystack,
        private RequestFulfillmentService $fulfillment,
    ) {}

    /** Initialize the request-fee transaction and redirect to hosted checkout. */
    public function pay(NotarizationRequest $request): RedirectResponse
    {
        $this->authorizeOwner($request);

        // Must have a notary, service, and scheduled session before paying.
        $request->loadMissing('service', 'session');
        if (! $request->notary_id || ! $request->service_id || ! $request->session) {
            return redirect()->route('client.marketplace.index', $request)
                ->with('status', 'Choose a notary and a time slot first.');
        }

        // An unanswered category query means the price on this request is the
        // wrong one. Sending them to checkout now would take money against a
        // service the desk has already said does not apply.
        if ($request->hasOpenCategoryQuery()) {
            return redirect()->route('client.request.category.show', $request);
        }

        // What is actually owed, not what the job costs. On a first payment
        // the two are the same figure; they part company when a category query
        // has been answered with a dearer service, and then charging the fee
        // again would take the client's first payment twice.
        //
        // Every document on the request is counted, not just the primary one —
        // see NotarizationRequest::feeMinor(). The client agreed to this same
        // figure on the review screen, which reads it from the same place.
        $amount = $request->balanceMinor();

        // A priced delivery fee is collected in the same checkout, so the
        // client pays once. It is written as its own 'delivery_fee' row under
        // the same reference rather than folded into the request fee: payouts
        // and partner commission are computed from request_fee rows, and a
        // courier fee is nobody's earnings. An unpriced one is quoted later
        // and paid through payDelivery().
        $delivery = $request->deliveryBalanceMinor();

        // Guard against paying twice. Asked of the balance rather than the
        // status, because status alone cannot tell a paid request from one
        // that is paid and owes a difference — and it is the money question
        // either way.
        if ($amount <= 0 && $delivery > 0) {
            return $this->payDelivery($request);
        }

        if ($amount <= 0) {
            return redirect()->route('client.dashboard')
                ->with('status', 'This request is already paid.');
        }

        $reference = $this->paystack->reference('req');

        // A second sighting of the same browser, taken at the last moment it is
        // in front of us. Meta matches partly on IP and user agent, so the
        // closer to the payment these are read the better the event matches —
        // and the click id itself is kept from whichever sighting saw it first.
        $attribution = MetaAttribution::merge(
            $request->attribution,
            MetaAttribution::capture(request()),
        );

        if ($attribution !== []) {
            $request->update(['attribution' => $attribution]);
        }

        $payment = Payment::create([
            'request_id'         => $request->id,
            'user_id'            => Auth::id(),
            'type'               => 'request_fee',
            'amount'             => $amount,
            'currency'           => $request->currency,
            'paystack_reference' => $reference,
            'status'             => 'pending',
            // On the payment as well as on the request, because a client can
            // start checkout on their phone and finish on a laptop; the row
            // that clears should carry the browser that opened it.
            'meta'               => $attribution !== [] ? ['fb' => $attribution] : null,
        ]);

        if ($delivery > 0) {
            Payment::create([
                'request_id'         => $request->id,
                'user_id'            => Auth::id(),
                'type'               => 'delivery_fee',
                'amount'             => $delivery,
                'currency'           => $request->currency,
                'paystack_reference' => $reference,
                'status'             => 'pending',
            ]);
        }

        // Mark the request submitted (intake complete, awaiting payment).
        if ($request->status === RequestStatus::Draft) {
            $request->update(['status' => RequestStatus::Submitted, 'submitted_at' => now()]);
        }

        $init = $this->paystack->initializeTransaction(
            email: Auth::user()->email,
            amountMinor: $amount + $delivery,
            reference: $reference,
            callbackUrl: route('client.request.payment.callback', $request),
            currency: $request->currency,
            metadata: ['purpose' => 'request_fee', 'request_id' => $request->id],
        );

        if (! $init['authorization_url']) {
            return back()->withErrors(['payment' => 'Could not start payment. Please try again.']);
        }

        // Reported as well as the purchase, and for a specific reason: Meta's
        // optimiser needs roughly fifty conversions an ad set a week before it
        // stops guessing, and a notary platform will take a long time to pay
        // out fifty notarizations in seven days. Reaching checkout happens far
        // more often, so it is the signal worth optimising towards; the
        // purchase remains the one to judge the spend on.
        ReportEventToMeta::dispatch($payment->id, 'InitiateCheckout');

        return redirect()->away($init['authorization_url']);
    }

    /** Paystack redirect-back. Verify for instant feedback; webhook is authoritative. */
    public function callback(NotarizationRequest $request): RedirectResponse
    {
        $this->authorizeOwner($request);

        $reference = request('reference') ?? request('trxref');
        if ($reference) {
            try {
                $data = $this->paystack->verifyTransaction($reference);
                if ($this->paystack->isSuccessful($data)) {
                    $this->fulfillment->markPaid($reference);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Paystack callback verification failed', [
                    'reference' => $reference,
                    'error'     => $e->getMessage(),
                ]);
                // Webhook will confirm shortly; fall through to status page.
            }
        }

        return redirect()->route('client.request.payment.status', $request);
    }

    /**
     * Pay a delivery fee on its own: the one quoted by hand after
     * notarization, or a priced one left unpaid. Nothing is posted until it
     * clears — see NotarizationRequest::deliveryCleared().
     */
    public function payDelivery(NotarizationRequest $request): RedirectResponse
    {
        $this->authorizeOwner($request);

        $amount = $request->deliveryBalanceMinor();

        if ($amount <= 0) {
            return redirect()->route('client.dashboard')->with('status', $request->deliveryAwaitingQuote()
                ? 'We are still working out your delivery fee. We will email you the price.'
                : 'Delivery for this request is already paid.');
        }

        $reference = $this->paystack->reference('dlv');

        Payment::create([
            'request_id'         => $request->id,
            'user_id'            => Auth::id(),
            'type'               => 'delivery_fee',
            'amount'             => $amount,
            'currency'           => $request->currency,
            'paystack_reference' => $reference,
            'status'             => 'pending',
        ]);

        $init = $this->paystack->initializeTransaction(
            email: Auth::user()->email,
            amountMinor: $amount,
            reference: $reference,
            callbackUrl: route('client.request.delivery.callback', $request),
            currency: $request->currency,
            metadata: ['purpose' => 'delivery_fee', 'request_id' => $request->id],
        );

        if (! $init['authorization_url']) {
            return back()->withErrors(['payment' => 'Could not start payment. Please try again.']);
        }

        return redirect()->away($init['authorization_url']);
    }

    public function deliveryCallback(NotarizationRequest $request): RedirectResponse
    {
        $this->authorizeOwner($request);

        $reference = request('reference') ?? request('trxref');
        if ($reference) {
            try {
                $data = $this->paystack->verifyTransaction($reference);
                if ($this->paystack->isSuccessful($data)) {
                    $this->fulfillment->markPaid($reference);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Paystack delivery callback verification failed', [
                    'reference' => $reference,
                    'error'     => $e->getMessage(),
                ]);
            }
        }

        $request->refresh();

        return redirect()->route('client.dashboard')->with('status', $request->deliveryBalanceMinor() === 0
            ? 'Thank you — your delivery fee is paid. We will post your hard copy and email you the tracking details.'
            : 'We are confirming your delivery payment. This page will update once it clears.');
    }

    public function status(NotarizationRequest $request): View
    {
        $this->authorizeOwner($request);
        $request->load('notary.user', 'service', 'session');

        return view('client.request.payment-status', ['request' => $request]);
    }

    private function authorizeOwner(NotarizationRequest $request): void
    {
        abort_unless($request->client_id === Auth::id(), 403);
    }
}
