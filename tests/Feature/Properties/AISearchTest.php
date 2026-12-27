<?php

namespace Tests\Feature\Properties;

use App\Models\Property;
use App\Models\User;
use App\Services\GroqService; // the service we will fake
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AISearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp(); // boot Laravel
        Http::preventStrayRequests(); // fail if a real request is made through Laravel's HTTP client
    }

    private function fakeAi(string $answer): void // decide what the "AI" replies
    {
        $this->mock(GroqService::class, function ($mock) use ($answer) { // replace Groq with a fake
            $mock->shouldReceive('chat') // when chat() is called
                ->once()
                ->andReturn($answer);
        });
    }

    private function search(array $data = ['query' => 'find me a hotel'])
    {
        return $this->actingAs(User::factory()->create(['currency' => 'USD']), 'sanctum') // log in
            ->postJson('/api/properties/ai_search', $data);
    }

    private function property(array $data = [], int $price = 100): Property
    {
        $property = Property::factory()->create($data);

        $property->roomTypes()->create([
            'name' => 'Double',
            'capacity' => 2,
            'base_price' => $price,
        ]);

        return $property;
    }

    public function test_city_from_ai_filters_the_results(): void
    {
        $match = $this->property();
        $this->property(); // in a different city

        $this->fakeAi(json_encode(['city' => $match->city->slug]));

        $this->search()
            ->assertOk() // expect 200
            ->assertJsonCount(1, 'properties') // one result
            ->assertJsonPath('properties.0.id', $match->id); // the right one
    }

    public function test_max_price_from_ai_is_applied(): void
    {
        $cheap = $this->property([], 100); // 100 per night
        $this->property([], 500); // 500 per night

        $this->fakeAi(json_encode(['max_price' => 200]));

        $this->search()
            ->assertJsonCount(1, 'properties') // only the cheap one
            ->assertJsonPath('properties.0.id', $cheap->id);
    }

    public function test_inactive_properties_are_not_returned(): void
    {
        $this->property(['is_active' => false]);

        $this->fakeAi(json_encode(['city' => null]));

        $this->search()->assertJsonCount(0, 'properties'); // nothing is shown
    }

    public function test_query_is_required(): void
    {
        $this->search([]) // send nothing
            ->assertJsonValidationErrors(['query']); // error on "query"
    }

    public function test_guest_cannot_use_ai_search(): void
    {
        $this->postJson('/api/properties/ai_search', ['query' => 'hotel']) // no login
            ->assertUnauthorized(); // expect 401
    }

    public function test_invalid_ai_answer_returns_503(): void
    {
        $this->fakeAi('not json'); // the AI replies with broken text

        $this->search()
            ->assertStatus(503) // a clear error, not 500
            ->assertJsonPath('message', __('messages.ai_search_unavailable'));
    }

    public function test_past_dates_from_ai_are_ignored(): void
    {
        $this->property();

        $this->fakeAi(json_encode([
            'check_in' => now()->subDays(5)->toDateString(), // in the past
            'check_out' => now()->subDays(3)->toDateString(),
        ]));

        $this->search()
            ->assertOk()
            ->assertJsonMissingPath('interpreted_filters.check_in') // date was dropped
            ->assertJsonMissingPath('interpreted_filters.check_out') // date was dropped
            ->assertJsonCount(1, 'properties'); // search still works
    }
}
