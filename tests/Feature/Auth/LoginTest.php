<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'password' => Hash::make('secret123'),
            'email_verified_at' => now(),
        ], $attributes));
    }

    private function login(string $email, string $password)
    {
        return $this->postJson('/api/login', compact('email', 'password'));
    }

    public function test_verified_user_can_login(): void
    {
        $user = $this->createUser();

        $this->login($user->email, 'secret123')
            ->assertOk()  //200 status code
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['access_token']]);

        //checks the user has one token
        $this->assertCount(1, $user->tokens);
    }

    public function test_wrong_password_is_rejected(): void
    {
        $user = $this->createUser();

        $this->login($user->email, 'wrong-password')->assertUnauthorized(); //401

        $this->assertCount(0, $user->tokens);
    }

    public function test_unverified_user_cannot_login(): void
    {
        $user = $this->createUser(['email_verified_at' => null]);

        $this->login($user->email, 'secret123')->assertForbidden();//403

        $this->assertCount(0, $user->tokens);
    }

    public function test_email_and_password_are_required(): void
    {
        $this->postJson('/api/login', [])
            ->assertUnprocessable()//422
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_old_tokens_are_deleted_on_login(): void
    {
        $user = $this->createUser();
        $user->createToken('old_token');

        $this->login($user->email, 'secret123')->assertOk();

        $this->assertCount(1, $user->tokens()->get());
        //check the old token was deleted
        $this->assertDatabaseMissing('personal_access_tokens', ['name' => 'old_token']);
    }
}
