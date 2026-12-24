<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordAndSessionTest extends TestCase
{
    use RefreshDatabase;

    private function userWithOtp(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'otp' => '123456',
            'otp_expires_at' => now()->addMinutes(10),
        ], $overrides));
    }

    private function reset(User $user, string $otp = '123456')
    {
        return $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'otp' => $otp,
            'new_password' => 'newsecret123',
            'new_password_confirmation' => 'newsecret123',
        ]);
    }

    public function test_resend_has_a_one_minute_cooldown(): void
    {
        $user = $this->userWithOtp(['email_verified_at' => null]);
        $data = ['email' => $user->email];

        $this->postJson('/api/resend-otp', $data)->assertStatus(429);

        $this->travel(2)->minutes();

        $this->postJson('/api/resend-otp', $data)->assertOk();
        $this->assertNotEquals('123456', $user->fresh()->otp);
    }

    public function test_verified_user_gets_no_new_otp(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->postJson('/api/resend-otp', ['email' => $user->email])->assertOk();

        $this->assertNull($user->fresh()->otp);
    }

    public function test_forgot_password_creates_an_otp(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        $this->assertNotNull($user->fresh()->otp);
    }

    public function test_deleted_user_cannot_request_a_reset(): void
    {
        $user = User::factory()->create();
        $user->delete();

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertUnprocessable();
    }

    public function test_correct_otp_resets_password_and_removes_tokens(): void
    {
        $user = $this->userWithOtp();
        $user->createToken('old_token');

        $this->reset($user)->assertOk();

        $this->assertTrue(Hash::check('newsecret123', $user->fresh()->password));
        $this->assertNull($user->fresh()->otp);
        $this->assertCount(0, $user->tokens()->get());
    }

    public function test_wrong_otp_cannot_reset_password(): void
    {
        $user = $this->userWithOtp();

        $this->reset($user, '000000')->assertStatus(400);

        $this->assertFalse(Hash::check('newsecret123', $user->fresh()->password));
    }

    public function test_expired_otp_cannot_reset_password(): void
    {
        $user = $this->userWithOtp();

        $this->travel(11)->minutes();

        $this->reset($user)->assertStatus(400);
    }

    public function test_logout_deletes_only_the_current_token(): void
    {
        $user = User::factory()->create();
        $current = $user->createToken('current')->plainTextToken;
        $user->createToken('other');

        $this->withToken($current)->postJson('/api/logout')->assertOk();

        $this->assertSame(['other'], $user->tokens()->pluck('name')->all());
    }

    public function test_guest_cannot_logout(): void
    {
        $this->postJson('/api/logout')->assertUnauthorized();
    }
}
