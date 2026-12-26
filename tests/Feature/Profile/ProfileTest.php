<?php

namespace Tests\Feature\Profile;

use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\User;
use Tests\TestCase;
use Illuminate\Http\UploadedFile; // creates fake uploaded files
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private string $token;


    protected function setUp():void  // runs before EVERY test
    {
        parent::setUp(); // boot Laravel first
        Storage::fake('public'); // temporary testing disk, so real files are saved
        $this->user = User::factory()->create(['password' => Hash::make('secret123')]); // save a fake user
        $this->token = $this->user->createToken('current')->plainTextToken; // log them in with a token
    }

    public function test_guest_cannot_see_profile(): void
    {
        $this->getJson('/api/profile') // request without a token
            ->assertUnauthorized(); // expect 401
    }

    public function test_user_sees_own_profile(): void
    {
        $this->withToken($this->token)->getJson('/api/profile')
            ->assertOk() // expect 200
            ->assertJsonPath('data.email', $this->user->email) // it's this user's email
            ->assertJsonMissingPath('data.password'); // password is not exposed
    }

    public function test_new_image_replaces_old_one(): void
    {
        Storage::disk('public')->put('profile_images/old.jpg', 'x'); // create a pretend old image
        $this->user->forceFill(['image' => 'profile_images/old.jpg'])->save();

        $this->withToken($this->token)->post('/api/profile', [ // send the update form
            '_method' => 'PUT',
            'name' => 'New Name',
            'email' => $this->user->email,
            'image' => UploadedFile::fake()->create('a.jpg', 100, 'image/jpeg'), //new image
        ], ['Accept' => 'application/json']) // return errors as JSON
            ->assertOk(); // expect 200

        Storage::disk('public')->assertExists($this->user->fresh()->image); // new image was saved
        Storage::disk('public')->assertMissing('profile_images/old.jpg'); // old image was deleted
    }

    public function test_deleting_a_missing_image_returns_404(): void
    {
        $this->withToken($this->token) // user, who has no image
            ->deleteJson('/api/profile/image') // try to delete the image
            ->assertNotFound(); // expect 404
    }

    public function test_preferences_are_updated(): void
    {
        $this->withToken($this->token)
            ->patchJson('/api/profile/preferences', ['locale' => 'ar', 'currency' => 'EGP']) // if the route says PATCH
            ->assertOk(); // expect 200

        $this->assertSame('ar', $this->user->fresh()->locale); // language was saved
        $this->assertSame('EGP', $this->user->fresh()->currency); // currency was saved
    }

    public function test_password_change_logs_out_other_devices(): void
    {
        $this->user->createToken('other'); // pretend a second device is logged in

        $this->withToken($this->token)->putJson('/api/profile/password', [ // change the password
            'current_password' => 'secret123', // old password
            'new_password' => 'newsecret123', // new password
            'new_password_confirmation' => 'newsecret123',
        ])->assertOk(); // expect 200

        $this->assertTrue(Hash::check('newsecret123', $this->user->fresh()->password)); // new password works
        $this->assertSame(['current'], $this->user->tokens()->pluck('name')->all()); // only this device remains
    }

    public function test_account_is_soft_deleted(): void
    {
        $this->withToken($this->token) // as our user
            ->deleteJson('/api/profile', ['password' => 'secret123']) // delete the account
            ->assertOk(); // expect 200

        $this->assertSoftDeleted($this->user); // row remains, with deleted_at filled
        $this->assertDatabaseCount('personal_access_tokens', 0); // all tokens are gone
    }
}
