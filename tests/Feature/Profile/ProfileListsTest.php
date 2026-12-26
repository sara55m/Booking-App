<?php

namespace Tests\Feature\Profile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileListsTest extends TestCase
{
    use RefreshDatabase;

    private array $endpoints = [
        '/api/profile/reviews',
        '/api/profile/favorites',
        '/api/profile/payment-methods',
        '/api/profile/transactions',
        '/api/profile/trip-plans',
    ];

    public function test_guest_cannot_see_any_list(): void
    {
        foreach ($this->endpoints as $url) { // go through each URL
            $this->getJson($url)->assertUnauthorized(); // no login, so expect 401
        }
    }

    public function test_new_user_gets_empty_lists(): void
    {
        $user = User::factory()->create(); // a user with no data

        foreach ($this->endpoints as $url) {
            $this->actingAs($user, 'sanctum') // log in as this user
                ->getJson($url) // request the list
                ->assertOk() // expect 200
                ->assertJsonCount(0, 'data') // the list is empty
                ->assertJsonPath('pagination.total', 0); // total is zero
        }
    }

    public function test_invalid_transaction_filters_are_rejected(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum') // log in
            ->getJson('/api/profile/transactions?status=wrong&booking=999&from=2026-05-10&to=2026-05-01') // bad filters
            ->assertUnprocessable() // expect 422
            ->assertJsonValidationErrors(['status', 'booking', 'to']); // these three are wrong
    }

    public function test_unknown_property_type_is_rejected(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum') // log in
            ->getJson('/api/profile/favorites?type=unknown') // a type that doesn't exist
            ->assertJsonValidationErrors(['type']); // expect an error on type
    }

    public function test_user_sees_only_own_cards(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        foreach ([$user, $other] as $owner) { // give each of them one card
            $owner->paymentMethods()->create([
                'stripe_payment_method_id' => 'pm_' . uniqid(), // fake Stripe ID
                'brand' => 'visa',
                'fingerprint' => uniqid('fp_'),
                'last_four' => '4242',
                'exp_month' => 12,
                'exp_year' => now()->year + 2, 
            ]);
        }

        $this->actingAs($user, 'sanctum') // log in as me
            ->getJson('/api/profile/payment-methods') // list cards
            ->assertOk() // expect 200
            ->assertJsonCount(1, 'data'); // only my card, not two
    }
}
