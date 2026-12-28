<?php

namespace Tests\Feature\TravelCategories;

use App\Models\City;
use App\Models\TravelCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TravelCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp(); // boot Laravel
        $this->actingAs(User::factory()->create(), 'sanctum'); // log in
    }

    private function category(string $name, int $order = 0, bool $active = true): TravelCategory
    {
        return TravelCategory::forceCreate([
            'name' => $name,
            'slug' => strtolower($name),
            'sort_order' => $order,
            'is_active' => $active,
        ]);
    }

    public function test_only_active_categories_are_listed_in_order(): void
    {
        $second = $this->category('Beach', 2);
        $first = $this->category('History', 1);
        $this->category('Hidden', 0, false); // inactive

        $this->getJson('/api/travel-categories')
            ->assertOk()
            ->assertJsonCount(2, 'data') // the inactive one is missing
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id);
    }

    public function test_category_lists_only_its_active_cities(): void
    {
        $category = $this->category('Beach');
        $active = City::factory()->create();
        $inactive = City::factory()->create(['is_active' => false]);
        City::factory()->create(); // not in this category

        $category->cities()->attach([$active->id, $inactive->id]); // link two cities to the category

        $this->getJson("/api/travel-categories/{$category->slug}/cities")
            ->assertOk()
            ->assertJsonCount(1, 'data') // only one city(active)
            ->assertJsonPath('data.0.id', $active->id);
    }

    public function test_inactive_category_returns_not_found(): void
    {
        $category = $this->category('Hidden', 0, false);

        $this->getJson("/api/travel-categories/{$category->getRouteKey()}/cities")
            ->assertNotFound(); // expect 404
    }
}
