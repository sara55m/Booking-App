<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'secret123',
        ], $overrides);
    }

    private function userWithOtp(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'email_verified_at' => null,
            'otp' => '123456',
            'otp_expires_at' => now()->addMinutes(10),
        ], $overrides));
    }

    private function verify(User $user, string $otp)
    {
        return $this->postJson('/api/verify-otp', ['email' => $user->email, 'otp' => $otp]);
    }

    public function test_user_can_register(): void
    {
        $this->postJson('/api/register', $this->payload())->assertOk();

        $user = User::where('email', 'test@example.com')->firstOrFail();

        $this->assertNotSame('secret123', $user->password);
        $this->assertNotNull($user->otp);
        $this->assertNull($user->email_verified_at);
    }

    public function test_otp_is_not_returned_in_response(): void
    {
        $this->postJson('/api/register', $this->payload())
            ->assertJsonMissingPath('user.otp')
            ->assertJsonMissingPath('user.password');
    }

    public function test_invalid_data_is_rejected(): void
    {
        $this->postJson('/api/register', $this->payload([
            'name' => '', 'email' => 'wrong', 'password' => '123', 'locale' => 'fr',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password', 'locale']);
    }

    public function test_taken_email_is_rejected(): void
    {
        User::factory()->create(['email' => 'test@example.com']);

        $this->postJson('/api/register', $this->payload())
            ->assertJsonValidationErrors(['email']);
    }

    public function test_deleted_users_email_can_register_again(): void
    {
        User::factory()->create(['email' => 'test@example.com'])->delete();

        $this->postJson('/api/register', $this->payload())->assertOk();
    }

    public function test_correct_otp_verifies_user(): void
    {
        $user = $this->userWithOtp();

        $this->verify($user, '123456')
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token', 'token_type']]);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertNull($user->fresh()->otp);
    }

    public function test_wrong_otp_is_rejected(): void
    {
        $user = $this->userWithOtp();

        $this->verify($user, '000000')->assertStatus(400);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_expired_otp_is_rejected(): void
    {
        $user = $this->userWithOtp();

        $this->travel(11)->minutes();

        $this->verify($user, '123456')->assertStatus(400);
    }

    public function test_unknown_email_returns_not_found(): void
    {
        $this->postJson('/api/verify-otp', ['email' => 'no@example.com', 'otp' => '123456'])
            ->assertNotFound();
    }
}
