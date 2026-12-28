<?php

namespace Tests\Feature\Home;

use App\Models\City;
use App\Models\Offer;
use App\Models\Property;
use App\Models\PropertyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp(); // boot Laravel
        $this->actingAs(User::factory()->create(['currency' => 'USD']), 'sanctum'); // log in
    }

    private function property(array $data = []): Property
    {
        $property = Property::factory()->create($data);

        $property->roomTypes()->create([
            'name' => 'Double',
            'capacity' => 2,
            'base_price' => 100,
        ]);

        return $property;
    }

    private function offer(array $data = []): Offer // helper: an active offer
    {
        return Offer::forceCreate(array_merge([
            'title' => 'Sale',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'is_active' => true,
            'starts_at' => now()->subDay(), // started yesterday
            'ends_at' => now()->addWeek(), // still running
        ], $data));
    }

    public function test_popular_cities_shows_only_featured_cities_with_properties(): void
    {
        $city = City::factory()->create(['is_featured' => true]); // should appear featured city
        $this->property(['city_id' => $city->id]); //with properties

        City::factory()->create(['is_featured' => true]); // no properties: hidden
        $this->property();

        $this->getJson('/api/home/popular-cities')
            ->assertOk() // expect 200
            ->assertJsonCount(1, 'data') // only one city
            ->assertJsonPath('data.0.id', $city->id);
    }

    public function test_property_types_without_properties_are_hidden(): void
    {
        $used = PropertyType::forceCreate(['name' => 'Hotel', 'slug' => 'hotel']); // has a property
        PropertyType::forceCreate(['name' => 'Villa', 'slug' => 'villa']); // has none
        $this->property(['property_type_id' => $used->id]);

        $this->getJson('/api/home/property-types')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $used->id);
    }

    public function test_featured_properties_hides_unavailable_ones(): void
    {
        $visible = $this->property(['is_featured' => true]); // should appear

        $this->property(['is_featured' => false]); // not featured
        $this->property(['is_featured' => true, 'is_active' => false]); // inactive
        $this->property([ // its city is inactive
            'is_featured' => true,
            'city_id' => City::factory()->create(['is_active' => false])->id,
        ]);
        Property::factory()->create(['is_featured' => true]); // no room type

        $this->getJson('/api/home/featured-properties')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $visible->id);
    }

    public function test_top_rated_needs_five_reviews_and_sorts_by_rating(): void
    {
        $second = $this->property(['reviews_count' => 5, 'average_rating' => 4]);
        $first = $this->property(['reviews_count' => 8, 'average_rating' => 5]);
        $this->property(['reviews_count' => 4, 'average_rating' => 5]); // too few reviews

        $this->getJson('/api/home/top-rated-properties')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id) // highest rating first
            ->assertJsonPath('data.1.id', $second->id);
    }

    public function test_general_offers_excludes_expired_and_property_offers(): void
    {
        $general = $this->offer(); // should appear
        $this->offer(['ends_at' => now()->subHour()]); // expired
        $this->offer(['property_id' => $this->property()->id]); // for a specific property

        $this->getJson('/api/home/general_offers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $general->id);
    }

    public function test_deals_shows_only_properties_with_active_offers(): void
    {
        $deal = $this->property(); // has a running offer
        $this->offer(['property_id' => $deal->id]);

        $expired = $this->property(); // offer has ended
        $this->offer(['property_id' => $expired->id, 'ends_at' => now()->subHour()]);

        $this->property(); // no offer

        $this->getJson('/api/home/deals-and-offers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $deal->id);
    }
}
