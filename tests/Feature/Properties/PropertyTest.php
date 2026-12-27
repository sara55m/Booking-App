<?php

namespace Tests\Feature\Properties;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\Property;
use App\Models\User;


class PropertyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp(); // boot Laravel
        $this->user = User::factory()->create(['currency' => 'USD']);
        $this->actingAs($this->user, 'sanctum'); // log in
    }

    private function property(array $data = [], int $price = 100): Property
    {
        $property = Property::factory()->create($data);

        $type = $property->roomTypes()->create([
            'name' => 'Double',
            'capacity' => 2,
            'base_price' => $price,
        ]);

        $type->rooms()->create([
            'property_id' => $property->id,
            'description' => 'Test room',
        ]);

        return $property;
    }

    public function test_only_active_properties_are_listed(): void
    {
        $active = $this->property();
        $this->property(['is_active' => false]); // inactive property

        $this->getJson('/api/properties')
            ->assertOk() // expect 200
            ->assertJsonCount(1, 'data') // only one
            ->assertJsonPath('data.0.id', $active->id); // the active one
    }

    public function test_search_filters_by_name(): void
    {
        $match = $this->property(['name' => 'Nile Palace']);
        $this->property(['name' => 'Desert Inn']);

        $this->getJson('/api/properties?search=Nile')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->id); // the right one
    }

    public function test_properties_can_be_sorted_by_price(): void
    {
        $expensive = $this->property([], 200); // 200 per night
        $cheap = $this->property([], 100); // 100 per night

        $this->getJson('/api/properties?sort=price_asc')
            ->assertJsonPath('data.0.id', $cheap->id)
            ->assertJsonPath('data.1.id', $expensive->id);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->getJson('/api/properties?guests=0&min_price=100&max_price=50&latitude=30') // bad values
            ->assertUnprocessable() // expect 422
            ->assertJsonValidationErrors(['guests', 'max_price', 'longitude']);
    }

    public function test_inactive_property_is_hidden(): void
    {
        $property = $this->property(['is_active' => false]);

        $this->getJson("/api/properties/{$property->id}")->assertNotFound(); // should be 404
    }

    public function test_favorites_can_be_added_and_removed(): void
    {
        $property = $this->property();
        $url = "/api/properties/{$property->id}/favorites";

        $this->postJson($url)->assertOk(); // add
        $this->postJson($url)->assertStatus(409); // adding twice fails
        $this->deleteJson($url)->assertOk(); // remove
        $this->deleteJson($url)->assertNotFound(); // already removed
    }

    public function test_availability_returns_free_rooms(): void
    {
        $property = $this->property();

        $this->postJson("/api/properties/{$property->id}/availability", [
                'check_in' => now()->addDays(10)->toDateString(),
                'check_out' => now()->addDays(13)->toDateString(),
            ])
            ->assertOk() // expect 200
            ->assertJsonPath('pagination.total', 1); // the room is free
    }
}
