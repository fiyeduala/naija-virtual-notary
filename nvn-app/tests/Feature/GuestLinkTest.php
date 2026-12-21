<?php

namespace Tests\Feature;

use App\Enums\RequestStatus;
use App\Models\AuditLog;
use App\Models\NotarizationRequest;
use App\Models\Session;
use App\Models\SessionGuest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * The link that lets a second signatory, a witness or an interpreter into the
 * verification call without an account.
 *
 * What must hold: only people on the booking can make or turn it off; a
 * turned-off, replaced or finished link opens nothing, and says nothing about
 * which; a guest is let into the call and never made its owner; and every
 * arrival is on the record.
 */
class GuestLinkTest extends TestCase
{
    use Fixtures, RefreshDatabase;

    private function booking(string $status = 'scheduled'): array
    {
        $notary = $this->makeNotary();
        $client = $this->makeClient();

        $request = NotarizationRequest::create([
            'reference'  => 'NVN-GST-' . uniqid(),
            'client_id'  => $client->id,
            'notary_id'  => $notary->id,
            'status'     => RequestStatus::Scheduled->value,
            'currency'   => 'NGN',
            'is_offsite' => false,
        ]);

        $session = Session::create(['request_id' => $request->id, 'status' => $status]);

        return compact('notary', 'client', 'request', 'session');
    }

    private function withLink(array $c): string
    {
        $this->actingAs($c['client'])
            ->post(route('session.guest-link', $c['request']))
            ->assertRedirect();

        return $c['session']->fresh()->guest_token;
    }

    public function test_the_client_or_notary_can_make_a_link_and_nobody_else(): void
    {
        $c = $this->booking();

        $token = $this->withLink($c);
        $this->assertSame(48, strlen($token));
        $this->assertTrue(AuditLog::where('action', 'session.guest_link_created')->exists());

        $this->actingAs($c['notary']->user)
            ->post(route('session.guest-link', $c['request']))
            ->assertRedirect();
        $this->assertNotSame($token, $c['session']->fresh()->guest_token, 'a new link replaces the old');

        $this->actingAs($this->makeClient())
            ->post(route('session.guest-link', $c['request']))
            ->assertForbidden();
    }

    public function test_a_guest_types_a_name_and_is_admitted(): void
    {
        // Preview mode, whatever this machine's .env says.
        config(['video.provider' => 'manual']);

        $c = $this->booking();
        $token = $this->withLink($c);
        auth()->logout();

        $this->get(route('session.guest', $token))
            ->assertOk()
            ->assertSee('Who is joining?');

        $this->post(route('session.guest.join', $token), ['name' => "  Ada \t Obi  "])
            ->assertRedirect(route('session.guest', $token));

        $guest = SessionGuest::sole();
        $this->assertSame('Ada Obi', $guest->name);
        $this->assertSame($c['session']->id, $guest->session_id);
        $this->assertTrue(AuditLog::where('action', 'session.guest_joined')->exists());

        // Admitted: the call screen, not the form. The manual provider has no
        // call for a guest to join, and says so.
        $this->get(route('session.guest', $token))
            ->assertOk()
            ->assertSee('Ada Obi')
            ->assertSee('Video is not open to guests')
            ->assertDontSee('Who is joining?');
    }

    public function test_a_name_is_required(): void
    {
        $c = $this->booking();
        $token = $this->withLink($c);

        $this->post(route('session.guest.join', $token), ['name' => ' '])
            ->assertSessionHasErrors('name');

        $this->assertSame(0, SessionGuest::count());
    }

    public function test_a_turned_off_link_opens_nothing(): void
    {
        $c = $this->booking();
        $token = $this->withLink($c);

        $this->post(route('session.guest.join', $token), ['name' => 'Ada Obi']);

        $this->actingAs($c['client'])
            ->delete(route('session.guest-link.revoke', $c['request']))
            ->assertRedirect();

        $this->assertNull($c['session']->fresh()->guest_token);

        // Even for someone already admitted on it: a reload is a fresh token,
        // and the link that let them in is gone.
        $this->get(route('session.guest', $token))->assertStatus(410);
        $this->post(route('session.guest.join', $token), ['name' => 'Eve'])->assertStatus(410);
    }

    public function test_a_replaced_link_opens_nothing(): void
    {
        $c = $this->booking();
        $old = $this->withLink($c);
        $new = $this->withLink($c);

        $this->get(route('session.guest', $old))->assertStatus(410);
        $this->get(route('session.guest', $new))->assertOk();
    }

    public function test_the_link_dies_with_the_request(): void
    {
        $c = $this->booking();
        $token = $this->withLink($c);

        $c['request']->update(['status' => RequestStatus::Completed->value]);
        $this->get(route('session.guest', $token))->assertStatus(410);

        $c['request']->update(['status' => RequestStatus::InVerification->value]);
        $c['session']->update(['status' => 'completed']);
        $this->get(route('session.guest', $token))->assertStatus(410);
    }

    public function test_an_unknown_link_looks_the_same_as_a_dead_one(): void
    {
        $this->get(route('session.guest', str_repeat('a', 48)))
            ->assertStatus(410)
            ->assertSee('This call link no longer works');
    }

    /** With Daily, a guest gets a token of their own for the same room, never an owner's. */
    public function test_a_guest_joins_daily_as_a_non_owner(): void
    {
        config([
            'video.provider'      => 'daily',
            'video.daily.api_key' => 'test-key',
            'video.daily.domain'  => 'nvn-test',
        ]);

        Http::fake([
            'api.daily.co/v1/rooms'          => Http::response(['name' => 'nvn-room', 'config' => []]),
            'api.daily.co/v1/rooms/*'        => Http::response(['name' => 'nvn-room', 'config' => ['exp' => now()->addHours(3)->timestamp]]),
            'api.daily.co/v1/meeting-tokens' => Http::response(['token' => 'guest-token-abc']),
        ]);

        $c = $this->booking();
        $token = $this->withLink($c);

        $this->post(route('session.guest.join', $token), ['name' => 'Ada Obi']);

        $this->get(route('session.guest', $token))
            ->assertOk()
            ->assertSee('guest-token-abc', false);

        $guest = SessionGuest::sole();

        Http::assertSent(function (HttpRequest $r) use ($guest) {
            return str_ends_with($r->url(), '/meeting-tokens')
                && $r['properties']['is_owner'] === false
                && $r['properties']['user_id'] === 'guest-' . $guest->id
                && $r['properties']['user_name'] === 'Ada Obi (guest)';
        });
    }

    public function test_the_call_screen_offers_the_link_to_people_on_the_booking(): void
    {
        $c = $this->booking();

        $this->actingAs($c['client'])
            ->get(route('session.join', $c['request']))
            ->assertOk()
            ->assertSee('Make a guest link');

        $token = $this->withLink($c);

        $this->actingAs($c['notary']->user)
            ->get(route('session.join', $c['request']))
            ->assertOk()
            ->assertSee(route('session.guest', $token));
    }
}
