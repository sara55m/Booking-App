<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;
class UserRolePermissionTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role): User
    {
        return User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
    }

    private function formData(string $role): array // data typed into the create form
    {
        return [
            'name' => 'New Person',
            'email' => 'new@example.com',
            'role' => $role,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'locale' => 'en', // language, shown for normal users
            'currency' => 'USD', // required for normal users
        ];
    }

    public function test_both_admin_types_see_users_in_the_table(): void
    {
        $users = User::factory()->count(3)->create(); // three users to show

        foreach (['admin', 'super_admin'] as $role) { // try each role
            $this->actingAs($this->makeUser($role)); // log in

            Livewire::test(ListUsers::class) // load the table page
                ->assertOk() // it opens
                ->assertCanSeeTableRecords($users); // the users are listed
        }
    }

    public function test_super_admin_can_create_an_admin(): void
    {
        $this->actingAs($this->makeUser('super_admin')); // log in

        Livewire::test(CreateUser::class) // open the create page
            ->fillForm($this->formData('admin')) // fill the form
            ->call('create') 
            ->assertHasNoFormErrors(); // it's accepted

        $this->assertDatabaseHas('users', ['email' => 'new@example.com', 'role' => 'admin']); // saved
    }

    public function test_admin_can_create_a_normal_user(): void
    {
        $this->actingAs($this->makeUser('admin')); // log in

        Livewire::test(CreateUser::class)
            ->fillForm($this->formData('user')) // normal user
            ->call('create')
            ->assertHasNoFormErrors(); // allowed
    }

    public function test_admin_cannot_create_privileged_users(): void
    {
        $this->actingAs($this->makeUser('admin')); // log in

        foreach (['admin', 'super_admin'] as $role) { // try both forbidden roles
            Livewire::test(CreateUser::class)
                ->fillForm($this->formData($role))
                ->call('create')
                ->assertHasFormErrors(['role']); // the role is rejected
        }

        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']); // nothing saved
    }

    public function test_nobody_can_change_their_own_role(): void
    {
        $me = $this->makeUser('super_admin'); // even a super admin
        $this->actingAs($me); // log in

        Livewire::test(EditUser::class, ['record' => $me->getRouteKey()]) // edit myself
            ->assertFormFieldDisabled('role'); // role is locked
    }
}
