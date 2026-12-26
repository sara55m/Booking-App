<?php

namespace Tests\Feature\Profile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface; // the shape a Stripe HTTP client must have
use Tests\TestCase;

class PaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void // runs before every test
    {
        parent::setUp();
        config(['services.stripe.secret' => 'sk_test_dummy']); // fake key, never your real one
    }

    protected function tearDown(): void // runs after every test
    {
        ApiRequestor::setHttpClient(null); // remove the fake Stripe client
        parent::tearDown(); // let Laravel clean up
    }

    private function card(User $user, bool $default = false) // helper that saves a card
    {
        return $user->paymentMethods()->create([
            'stripe_payment_method_id' => 'pm_' . uniqid(), // a unique fake Stripe ID
            'brand' => 'visa',
            'fingerprint' => uniqid('fp_'),
            'last_four' => '4242',
            'exp_month' => 12,
            'exp_year' => now()->year + 2,
            'is_default' => $default,
        ]);
    }

    public function test_user_can_change_default_card(): void
    {
        $user = User::factory()->create(); // a user with no Stripe customer
        $old = $this->card($user, true); // the current default card
        $new = $this->card($user); // a second card

        $this->actingAs($user, 'sanctum') // log in as this user
            ->patchJson("/api/profile/payment-methods/{$new->id}/default") // make the new card default
            ->assertOk(); // expect 200

        $this->assertFalse((bool) $old->fresh()->is_default); // old card is no longer default
        $this->assertTrue((bool) $new->fresh()->is_default); // new card is default
    }

    public function test_user_cannot_delete_another_users_card(): void
    {
        $card = $this->card(User::factory()->create()); // a card owned by user A

        $this->actingAs(User::factory()->create(), 'sanctum') // log in as user B
            ->deleteJson("/api/profile/payment-methods/{$card->id}") // try to delete A's card
            ->assertForbidden(); // expect 403

        $this->assertNotNull($card->fresh()); // the card still exists
    }

    public function test_user_can_delete_own_card(): void
    {
        $user = User::factory()->create();
        $card = $this->card($user); // their card

        $client = Mockery::mock(ClientInterface::class); // a fake Stripe connection
        $client->shouldReceive('request') // when Stripe tries to send a request
            ->once() // expect exactly one
            ->andReturn([ // answer with this fake response
                json_encode([ // the response body
                    'id' => $card->stripe_payment_method_id, // same card ID
                    'object' => 'payment_method', // type of Stripe object
                    'customer' => null, // not attached, so no detach call
                ]),
                200, // status code
                [], // headers
            ]);
        ApiRequestor::setHttpClient($client); // make Stripe use the fake

        $this->actingAs($user, 'sanctum') // log in as the owner
            ->deleteJson("/api/profile/payment-methods/{$card->id}") // delete the card
            ->assertOk(); // expect 200

        $this->assertDatabaseMissing('payment_methods', ['id' => $card->id]); // the row is gone
    }
}
