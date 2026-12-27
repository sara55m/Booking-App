<?php

namespace Tests\Feature\Properties;

use App\Models\Property;
use App\Models\User;
use App\Services\GroqService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AITravelAssistantTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/ai/travel_assistant';

    private function login(): void // log in a user
    {
        $this->actingAs(User::factory()->create(['currency' => 'USD']), 'sanctum');
    }

    private function property(): Property
    {
        $property = Property::factory()->create();

        $property->roomTypes()->create([
            'name' => 'Double',
            'capacity' => 2,
            'base_price' => 100,
        ]);

        return $property;
    }

    public function test_it_returns_the_recommendation_and_properties(): void
    {
        $this->login();
        $property = $this->property();

        $this->mock(GroqService::class, function ($mock) {
            $mock->shouldReceive('chat')
                ->twice() // 1: filters, 2: recommendation
                ->andReturn('{}', 'Try this hotel.'); // one answer per call
        });

        $this->postJson($this->url, ['query' => 'find me a hotel'])
            ->assertOk() //200 expected
            ->assertJsonPath('assistant', 'Try this hotel.') // catches bug 1
            ->assertJsonPath('properties.0.id', $property->id); //return the added property
    }

    public function test_no_matches_gives_a_message(): void
    {
        $this->login(); // no properties are created

        $this->mock(GroqService::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn('{}'); // no second call
        });

        $this->postJson($this->url, ['query' => 'find me a hotel'])
            ->assertOk()
            ->assertJsonPath('assistant', __('messages.ai.no_matching_properties'))
            ->assertJsonCount(0, 'properties');
    }

    public function test_default_text_is_used_if_recommendation_fails(): void
    {
        $this->login();
        $this->property();

        $this->mock(GroqService::class, function ($mock) {
            $calls = 0; // counts the calls

            $mock->shouldReceive('chat')->twice()->andReturnUsing(function () use (&$calls) {
                if (++$calls === 1) {
                    return '{}'; // filters work
                }

                throw new \RuntimeException('Groq is down'); // recommendation fails
            });
        });

        $this->postJson($this->url, ['query' => 'find me a hotel'])
            ->assertOk() // still succeeds
            ->assertJsonPath('assistant', __('messages.ai.default_recommendation'))
            ->assertJsonCount(1, 'properties');
    }

    public function test_broken_filters_return_503(): void
    {
        $this->login();

        $this->mock(GroqService::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn('not json');
        });

        $this->postJson($this->url, ['query' => 'hotel'])->assertStatus(503);
    }

    public function test_guest_is_rejected(): void
    {
        $this->postJson($this->url, ['query' => 'hotel'])->assertUnauthorized();
    }
}
