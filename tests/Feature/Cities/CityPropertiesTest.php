<?php

namespace Tests\Feature\Cities;

use App\Models\City;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CityPropertiesTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsUser(): void // helper: log in a user
    {
        $user = User::factory()->create(['currency' => 'USD']);
        $this->actingAs($user, 'sanctum');
    }

    private function url(City $city): string // helper: build the endpoint URL
    {
        return "/api/cities/{$city->slug}/properties";
    }

    public function test_guest_cannot_list_properties(): void
    {
        $city = City::factory()->create(['is_active' => true]);

        $this->getJson($this->url($city)) // request without logging in
            ->assertUnauthorized(); // expect 401
    }

    public function test_inactive_city_returns_not_found(): void
    {
        $this->actingAsUser();
        $city = City::factory()->create(['is_active' => false]);

        $this->getJson($this->url($city)) // ask for its properties
            ->assertNotFound(); // expect 404
    }

    public function test_only_active_properties_are_listed(): void
    {
        $this->actingAsUser();
        $city = City::factory()->create(['is_active' => true]);

        $visible = Property::factory()->create(['city_id' => $city->id, 'is_active' => true]);
        Property::factory()->create(['city_id' => $city->id, 'is_active' => false]);

        $this->getJson($this->url($city)) // list the properties
            ->assertOk() // expect 200
            ->assertJsonCount(1, 'data') // only one property
            ->assertJsonPath('data.0.id', $visible->id); // and it's the active one
    }

    public function test_nights_and_price_are_calculated_from_dates(): void
    {
        $this->actingAsUser();
        $city = City::factory()->create(['is_active' => true]);
        $property = Property::factory()->create(['city_id' => $city->id, 'is_active' => true]);

        $roomType=$property->roomTypes()->create([
            'name' => 'Double',
            'capacity' => 2,
            'base_price' => 100,
        ]);

        $roomType->rooms()->create([ // an actual room of that type
            'property_id' => $property->id,
            'description' => 'Test room',
            'number' => '101', 
        ]);

        $checkIn = now()->addDays(10)->toDateString();
        $checkOut = now()->addDays(13)->toDateString();

        $this->getJson($this->url($city) . "?check_in={$checkIn}&check_out={$checkOut}") // search by dates
            ->assertOk() // expect 200
            ->assertJsonCount(1, 'data') // is the property in the list at all?
            ->assertJsonPath('data.0.nights', 3)
            ->assertJsonPath('data.0.original_price', 300); // 100 x 3 nights
    }
}
