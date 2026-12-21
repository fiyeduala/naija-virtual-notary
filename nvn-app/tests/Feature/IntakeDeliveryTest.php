<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Fixtures;
use Tests\TestCase;

/**
 * The hard-copy address box used to open only on a click. After a failed
 * submit the page came back with "Post it" ticked by the browser and the box
 * still hidden, so the client was told to fill in fields they could not see.
 */
class IntakeDeliveryTest extends TestCase
{
    use RefreshDatabase, Fixtures;

    public function test_a_fresh_form_hides_the_address_and_ticks_no(): void
    {
        $this->actingAs($this->makeClient());

        $html = $this->get(route('client.request.create'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="delivery" value="none"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="delivery" value="post"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/id="addr" style="display:none;/', $html);
    }

    public function test_after_a_failed_submit_the_address_box_is_open_and_post_is_remembered(): void
    {
        $this->actingAs($this->makeClient());

        $this->from(route('client.request.create'))
            ->post(route('client.request.store'), ['delivery' => 'post', 'signing_method' => 'inapp'])
            ->assertSessionHasErrors(['street', 'city', 'state', 'country']);

        $html = $this->get(route('client.request.create'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="delivery" value="post"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="addr" style="display:none;/', $html);
        $this->assertStringContainsString('Street address *', $html);
        // The in-app signature pad stays open too, for the same reason.
        $this->assertMatchesRegularExpression('/name="signing_method" value="inapp"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="inapp-sig" style="display:none;/', $html);
        // And the client is told their files must be chosen again.
        $this->assertStringContainsString('Please choose your document and ID again', $html);
    }
}
