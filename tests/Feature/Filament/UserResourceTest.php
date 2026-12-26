<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire; // tests Livewire components
use Tests\TestCase;

class UserResourceTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        return User::factory()->create([
            'role' => $role, // admin, user,super_admin
            'email_verified_at' => now(),
        ]);
    }

    public function test_normal_user_cannot_open_the_panel(): void
    {
        $this->actingAs($this->userWithRole('user')) // log in as a normal user
            ->get('/admin') // open the dashboard
            ->assertForbidden(); // expect 403
    }
}
