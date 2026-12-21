<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Filament\Resources\FulfillmentResource\Pages\ListFulfillment;
use App\Models\DeliveryCountry;
use App\Models\DeliveryZone;
use App\Models\NotarizationRequest;
use App\Models\Payment;
use App\Models\PlatformSetting;
use App\Models\Session;
use App\Notifications\DeliveryQuoteNotification;
use App\Services\PayoutService;
use App\Services\RequestFulfillmentService;
use App\Support\Delivery;
use App\Support\Settings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * Hard-copy delivery fees: priced by zone where the admin has set a price,
 * quoted by hand after notarization where not, and never posted unpaid.
 */
class DeliveryFeeTest extends TestCase
{
    use RefreshDatabase, Fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Notification::fake();
        Settings::flush();
    }

    private function zone(string $name, ?int $ngnMinor, array $states = [], array $countries = []): DeliveryZone
    {
        $zone = DeliveryZone::create(['name' => $name, 'fee_ngn' => $ngnMinor, 'nigerian_states' => $states]);
        DeliveryCountry::whereIn('name', $countries)->update(['delivery_zone_id' => $zone->id]);

        return $zone;
    }

    private function intake(array $overrides = []): array
    {
        return array_merge([
            'first_name'     => 'Ada',
            'last_name'      => 'Obi',
            'email'          => 'ada@example.test',
            'phone'          => '08030000000',
            'document_use'   => 'Proof of address for a visa application.',
            'document'       => UploadedFile::fake()->create('deed.pdf', 40, 'application/pdf'),
            'identification' => UploadedFile::fake()->create('passport.pdf', 20, 'application/pdf'),
            'currency'       => 'NGN',
            'delivery'       => 'post',
            'street'         => '1 Marina',
            'city'           => 'Lagos',
            'state'          => 'Lagos',
            'country'        => 'Nigeria',
            'consent'        => 1,
        ], $overrides);
    }

    /** A completed request that asked for a posted copy. */
    private function postedJob(?int $feeMinor): NotarizationRequest
    {
        return $this->makeCompletedJob($this->makeNotary(), 4500000, [
            'hard_copy_requested' => true,
            'delivery_method'     => Delivery::POST,
            'delivery_fee_minor'  => $feeMinor,
            'delivery_address'    => ['street' => '1 Marina', 'city' => 'Lagos', 'country' => 'Nigeria'],
        ])->request;
    }

    // ------------------------------------------------------------- pricing

    public function test_a_state_zone_beats_the_country_zone_and_an_unpriced_area_is_quoted_later(): void
    {
        $this->zone('Rest of Nigeria', 500000, [], ['Nigeria']);
        $this->zone('Lagos', 200000, ['Lagos']);
        $this->zone('Europe', null, [], ['United Kingdom']);

        $this->assertSame(['zone' => 'Lagos', 'fee' => 200000], Delivery::quote('Nigeria', 'Lagos', 'NGN'));
        $this->assertSame(['zone' => 'Rest of Nigeria', 'fee' => 500000], Delivery::quote('Nigeria', 'Kano', 'NGN'));
        $this->assertNull(Delivery::quote('United Kingdom', 'London', 'NGN')['fee']);
        $this->assertNull(Delivery::quote('Ghana', 'Accra', 'NGN')['fee']);
    }

    public function test_intake_freezes_the_fee_onto_the_request(): void
    {
        $this->zone('Lagos', 200000, ['Lagos']);
        $this->actingAs($this->makeClient());

        $this->post(route('client.request.store'), $this->intake())->assertSessionHasNoErrors();

        $request = NotarizationRequest::latest('id')->first();
        $this->assertSame(Delivery::POST, $request->delivery_method);
        $this->assertSame(200000, $request->delivery_fee_minor);
        $this->assertSame('Lagos', $request->delivery_zone);

        // A later price change does not move a request already placed.
        DeliveryZone::where('name', 'Lagos')->update(['fee_ngn' => 900000]);
        $this->assertSame(200000, $request->fresh()->delivery_fee_minor);
    }

    public function test_a_country_the_admin_has_not_switched_on_is_refused(): void
    {
        $this->actingAs($this->makeClient());

        $this->post(route('client.request.store'), $this->intake(['country' => 'France', 'state' => 'Paris']))
            ->assertSessionHasErrors('country');

        DeliveryCountry::where('name', 'France')->update(['enabled' => true]);

        $this->post(route('client.request.store'), $this->intake(['country' => 'France', 'state' => 'Paris']))
            ->assertSessionHasNoErrors();
    }

    public function test_a_nigerian_address_needs_a_real_state(): void
    {
        $this->actingAs($this->makeClient());

        $this->post(route('client.request.store'), $this->intake(['state' => 'Lagoss']))
            ->assertSessionHasErrors('state');
    }

    public function test_collection_is_only_offered_once_an_address_is_set(): void
    {
        $this->actingAs($this->makeClient());

        $this->post(route('client.request.store'), $this->intake(['delivery' => 'collect']))
            ->assertSessionHasErrors('delivery');
        $this->assertStringNotContainsString('value="collect"', $this->get(route('client.request.create'))->getContent());

        PlatformSetting::set('delivery_collection_address', '12 Allen Avenue, Ikeja', 'string');
        Settings::flush();

        $this->post(route('client.request.store'), $this->intake(['delivery' => 'collect', 'street' => '', 'city' => '', 'state' => '', 'country' => '']))
            ->assertSessionHasNoErrors();

        $request = NotarizationRequest::latest('id')->first();
        $this->assertSame(Delivery::COLLECT, $request->delivery_method);
        $this->assertNull($request->delivery_address);
        $this->assertTrue($request->deliveryCleared());
    }

    // ------------------------------------------------------------- paying

    public function test_a_priced_fee_rides_in_the_same_checkout_and_both_rows_clear_together(): void
    {
        Http::fake(['*/transaction/initialize' => Http::response(['data' => ['authorization_url' => 'https://checkout.test/x']])]);

        $notary  = $this->makeNotary();
        $service = $this->makeService($notary, 2500000);
        $client  = $this->makeClient();

        $request = NotarizationRequest::create([
            'reference'           => 'NVN-DLV-1',
            'client_id'           => $client->id,
            'notary_id'           => $notary->id,
            'service_id'          => $service->id,
            'status'              => RequestStatus::Draft->value,
            'currency'            => 'NGN',
            'is_offsite'          => false,
            'hard_copy_requested' => true,
            'delivery_method'     => Delivery::POST,
            'delivery_fee_minor'  => 300000,
        ]);
        Session::create(['request_id' => $request->id, 'status' => 'scheduled']);
        $fee = $request->feeMinor();

        $this->actingAs($client)->post(route('client.request.payment.pay', $request))
            ->assertRedirect('https://checkout.test/x');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'initialize') && $r['amount'] === $fee + 300000);

        $rows = Payment::where('request_id', $request->id)->get();
        $this->assertSame(['delivery_fee', 'request_fee'], $rows->pluck('type')->sort()->values()->all());
        $this->assertCount(1, $rows->pluck('paystack_reference')->unique());

        app(RequestFulfillmentService::class)->markPaid($rows->first()->paystack_reference);

        $request->refresh();
        $this->assertSame(0, $request->balanceMinor());
        $this->assertSame(0, $request->deliveryBalanceMinor());
        $this->assertTrue($request->deliveryCleared());
    }

    public function test_delivery_money_is_never_paid_out_to_the_notary(): void
    {
        $request = $this->postedJob(300000);
        Payment::create([
            'request_id' => $request->id, 'user_id' => $request->client_id, 'type' => 'delivery_fee',
            'amount' => 300000, 'currency' => 'NGN', 'status' => 'successful', 'completed_at' => now(),
        ]);

        $owed = app(PayoutService::class)->unpaidPayments($request->notary);

        $this->assertSame(['request_fee'], $owed->pluck('type')->unique()->values()->all());
        $this->assertSame(0, $request->fresh()->deliveryBalanceMinor());
    }

    public function test_a_quoted_fee_is_paid_on_its_own_from_the_dashboard(): void
    {
        Http::fake(['*/transaction/initialize' => Http::response(['data' => ['authorization_url' => 'https://checkout.test/d']])]);

        $request = $this->postedJob(null);
        $this->assertTrue($request->deliveryAwaitingQuote());

        // Nothing to pay before the quote.
        $this->actingAs($request->client)->post(route('client.request.delivery.pay', $request))
            ->assertRedirect(route('client.dashboard'));
        $this->assertSame(0, Payment::where('type', 'delivery_fee')->count());

        $request->update(['delivery_fee_minor' => 750000, 'delivery_quoted_at' => now()]);

        $this->actingAs($request->client)->get(route('client.dashboard'))->assertSee('Pay delivery');

        $this->post(route('client.request.delivery.pay', $request))->assertRedirect('https://checkout.test/d');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'initialize') && $r['amount'] === 750000);

        $payment = Payment::where('type', 'delivery_fee')->sole();
        app(RequestFulfillmentService::class)->markPaid($payment->paystack_reference);

        $this->assertTrue($request->fresh()->deliveryCleared());
    }

    public function test_another_client_cannot_pay_or_see_someone_elses_delivery(): void
    {
        $request = $this->postedJob(300000);

        $this->actingAs($this->makeClient())
            ->post(route('client.request.delivery.pay', $request))
            ->assertForbidden();
    }

    // ------------------------------------------------------------- the desk

    private function actAsAdmin(): void
    {
        $this->actingAs($this->makeClient(['role' => UserRole::Admin->value]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_the_desk_cannot_post_a_copy_until_its_fee_is_paid(): void
    {
        $this->actAsAdmin();
        $request = $this->postedJob(null);

        Livewire::test(ListFulfillment::class)->callTableAction('dispatch', $request, ['tracking' => 'DHL1']);
        $this->assertNotSame('dispatched', $request->fresh()->intake_data['fulfillment']['state'] ?? null);

        Livewire::test(ListFulfillment::class)->callTableAction('quote', $request, ['fee' => 7500]);
        $request->refresh();
        $this->assertSame(750000, $request->delivery_fee_minor);
        Notification::assertSentTo($request->client, DeliveryQuoteNotification::class);

        Livewire::test(ListFulfillment::class)->callTableAction('dispatch', $request, ['tracking' => 'DHL1']);
        $this->assertNotSame('dispatched', $request->fresh()->intake_data['fulfillment']['state'] ?? null);

        Livewire::test(ListFulfillment::class)->callTableAction('recordDeliveryPayment', $request, ['method' => 'bank_transfer', 'reference' => 'TRF-9']);
        $this->assertSame(0, $request->fresh()->deliveryBalanceMinor());

        Livewire::test(ListFulfillment::class)->callTableAction('dispatch', $request, ['tracking' => 'DHL1']);
        $this->assertSame('dispatched', $request->fresh()->intake_data['fulfillment']['state']);
        $this->assertSame('DHL1', $request->fresh()->intake_data['fulfillment']['tracking']);
    }

    public function test_an_older_request_with_no_delivery_method_is_never_blocked(): void
    {
        $this->actAsAdmin();
        $request = $this->makeCompletedJob($this->makeNotary(), 4500000, ['hard_copy_requested' => true])->request;

        Livewire::test(ListFulfillment::class)->callTableAction('dispatch', $request, ['tracking' => 'X']);

        $this->assertSame('dispatched', $request->fresh()->intake_data['fulfillment']['state']);
    }
}
