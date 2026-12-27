<?php

namespace Tests\Feature\Properties;

use App\Models\AiConversation;
use App\Models\Property;
use App\Models\User;
use App\Services\GroqService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AITripPlannerTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/ai/trip_planner';
    private string $streamUrl = '/api/ai/trip_planner/stream';
    private string $saveUrl = '/api/trip-plans';

    private User $user;

    protected function setUp(): void // runs before every test
    {
        parent::setUp(); // boot Laravel
        $this->user = User::factory()->create(['currency' => 'USD']);
        $this->actingAs($this->user, 'sanctum');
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

    private function trip(Property $property, array $extra = []): string // the fake AI's trip details
    {
        return json_encode(array_merge([
            'city' => $property->city->slug,
            'days' => 3, // 3 days = 2 nights
        ], $extra));
    }

    public function test_it_creates_a_plan_and_a_conversation(): void
    {
        $property = $this->property();

        $this->mock(GroqService::class, function ($mock) use ($property) { // fake the AI
            $mock->shouldReceive('chat')->once()->andReturn($this->trip($property)); // trip details
            $mock->shouldReceive('chatWithHistory')->once()->andReturn('Day 1 plan'); // itinerary
        });

        $this->postJson($this->url, ['query' => '3 days trip']) // send the request
            ->assertOk() // expect 200
            ->assertJsonPath('assistant', 'Day 1 plan') // the plan is returned
            ->assertJsonPath('properties.0.id', $property->id); // with the property

        $this->assertSame(2, AiConversation::first()->nights_count); // nights were saved
        $this->assertDatabaseCount('ai_conversation_messages', 2); // question and answer messages
    }

    public function test_budget_is_split_across_nights(): void
    {
        $property = $this->property(); // 100 per night

        $this->mock(GroqService::class, function ($mock) use ($property) {
            $mock->shouldReceive('chat')->once()
                ->andReturn($this->trip($property, ['budget' => 150])); // only 75 per night
        });

        $this->postJson($this->url, ['query' => 'cheap trip'])
            ->assertOk()
            ->assertJsonCount(0, 'properties'); // too expensive 100>75
    }

    public function test_invalid_ai_answer_returns_503(): void
    {
        $this->mock(GroqService::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn('not json'); // broken answer
        });

        $this->postJson($this->url, ['query' => 'trip'])
            ->assertStatus(503); 
    }

    public function test_user_cannot_use_another_users_conversation(): void
    {
        $other = AiConversation::create([ // someone else's chat
            'user_id' => User::factory()->create()->id,
        ]);

        $this->postJson($this->url, ['query' => 'trip', 'conversation_id' => $other->id])
            ->assertNotFound(); // expect 404
    }

    public function test_stream_sends_chunks_and_properties(): void
    {
        $property = $this->property();

        $this->mock(GroqService::class, function ($mock) use ($property) {
            $mock->shouldReceive('chat')->once()->andReturn($this->trip($property));
            $mock->shouldReceive('streamChat')->once()
                ->andReturnUsing(function ($system, $messages, $onChunk) {
                    $onChunk('Day 1'); // the fake AI sends one piece
                });
        });

        $content = $this->postJson($this->streamUrl, ['query' => 'trip'])
            ->assertOk()
            ->streamedContent(); // collect the whole stream

        $this->assertStringContainsString('Day 1', $content); // the text arrived
        $this->assertStringContainsString('"type":"complete"', $content); // the stream finished
    }

    public function test_failed_stream_is_not_saved_as_a_plan(): void
    {
        $property = $this->property();

        $this->mock(GroqService::class, function ($mock) use ($property) {
            $mock->shouldReceive('chat')->once()->andReturn($this->trip($property));
            $mock->shouldReceive('streamChat')->once()
                ->andThrow(new \RuntimeException('Groq is down')); // the AI fails
        });

        $this->postJson($this->streamUrl, ['query' => 'trip'])->streamedContent(); // run the stream

        $this->assertDatabaseMissing('ai_conversation_messages', ['role' => 'assistant']); // nothing saved
    }

    public function test_a_generated_plan_can_be_saved(): void
    {
        $conversation = AiConversation::create([ // a chat with trip details
            'user_id' => $this->user->id,
            'trip_context' => ['days' => 3],
            'nights_count' => 2,
        ]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'My plan']); // its plan

        $this->postJson($this->saveUrl, ['conversation_id' => $conversation->id, 'title' => 'Rome'])
            ->assertCreated(); // expect 201

        $this->assertDatabaseHas('trip_plans', ['user_id' => $this->user->id, 'plan' => 'My plan']);
    }

    public function test_empty_conversation_cannot_be_saved(): void
    {
        $conversation = AiConversation::create(['user_id' => $this->user->id]); // no trip yet

        $this->postJson($this->saveUrl, ['conversation_id' => $conversation->id, 'title' => 'Rome'])
            ->assertUnprocessable(); // expect 422
    }
}
