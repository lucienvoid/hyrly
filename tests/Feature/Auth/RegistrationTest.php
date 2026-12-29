<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::registration());
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get(route('register'));

        $response->assertOk();
    }

    public function test_new_users_can_register_with_normalized_username_and_email(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'Test User',
            'username' => '  Test.User_01  ',
            'email' => '  Test@Example.com  ',
            'password' => 'Str0ng!Pass#2026',
            'password_confirmation' => 'Str0ng!Pass#2026',
        ]);

        $this->assertAuthenticated();
        $user = User::query()->where('email', 'test@example.com')->firstOrFail();
        $this->assertSame('test.user_01', $user->username);
        $this->assertNull($user->platform_role);
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_registering_with_platform_owner_email_never_grants_superadmin(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Attempted Owner',
            'username' => 'impostor',
            'email' => 'webspyretech@gmail.com',
            'password' => 'Str0ng!Pass#2026',
            'password_confirmation' => 'Str0ng!Pass#2026',
            'platform_role' => 'super_admin',
        ]);

        $user = User::query()->where('email', 'webspyretech@gmail.com')->firstOrFail();
        $this->assertNull($user->platform_role);
        $this->assertFalse($user->isPlatformSuperAdmin());
        $this->assertFalse($user->hasPlatformAccess());
    }

    public function test_username_must_be_unique_and_cannot_contain_at_symbol(): void
    {
        User::factory()->create(['username' => 'taken.user']);

        $this->post(route('register.store'), [
            'name' => 'Dup User',
            'username' => 'Taken.User',
            'email' => 'dup@example.com',
            'password' => 'Str0ng!Pass#2026',
            'password_confirmation' => 'Str0ng!Pass#2026',
        ])->assertSessionHasErrors('username');

        $this->post(route('register.store'), [
            'name' => 'Bad User',
            'username' => 'bad@handle',
            'email' => 'bad@example.com',
            'password' => 'Str0ng!Pass#2026',
            'password_confirmation' => 'Str0ng!Pass#2026',
        ])->assertSessionHasErrors('username');
    }
}
