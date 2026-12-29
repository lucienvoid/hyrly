<?php

namespace Tests\Feature\Platform;

use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PlatformOwnerProvisioningTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        putenv('HYRLY_PLATFORM_OWNER_PASSWORD');

        parent::tearDown();
    }

    public function test_provisioning_is_blocked_when_disabled(): void
    {
        config(['hyrly.platform.provisioning_enabled' => false]);

        $this->artisan('hyrly:provision-platform-owner')
            ->expectsOutputToContain('disabled')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_provisioning_creates_platform_owner_and_audit_log(): void
    {
        config(['hyrly.platform.provisioning_enabled' => true]);
        $strongPassword = 'Str0ng!Password#2026';

        $this->artisan('hyrly:provision-platform-owner')
            ->expectsQuestion('Enter a strong password for the Platform Super Admin (min 12 chars, mixed case, number, symbol)', $strongPassword)
            ->expectsQuestion('Confirm password', $strongPassword)
            ->expectsOutputToContain('Provisioned Platform Super Admin')
            ->assertExitCode(0);

        $owner = User::query()->where('email', 'webspyretech@gmail.com')->firstOrFail();

        $this->assertSame('webspyretech', $owner->username);
        $this->assertSame(PlatformRole::SuperAdmin, $owner->platform_role);
        $this->assertTrue($owner->isPlatformSuperAdmin());
        $this->assertNotNull($owner->email_verified_at);
        $this->assertTrue(Hash::check($strongPassword, $owner->password));
        $this->assertSame(0, $owner->organizationMemberships()->count());

        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'platform_owner.provisioned',
            'actor_user_id' => $owner->id,
        ]);
    }

    public function test_provisioning_is_idempotent_for_existing_owner(): void
    {
        config(['hyrly.platform.provisioning_enabled' => true]);
        $originalOwner = User::factory()->platformSuperAdmin()->create([
            'email' => 'webspyretech@gmail.com',
            'username' => 'webspyretech',
        ]);
        $originalHash = $originalOwner->password;

        $this->artisan('hyrly:provision-platform-owner')
            ->expectsOutputToContain('already provisioned')
            ->assertExitCode(0);

        $this->assertSame(1, User::query()->where('platform_role', PlatformRole::SuperAdmin)->count());
        $this->assertSame($originalHash, $originalOwner->refresh()->password);
    }

    public function test_provisioning_refuses_to_auto_elevate_existing_non_superadmin(): void
    {
        config(['hyrly.platform.provisioning_enabled' => true]);
        $existing = User::factory()->create([
            'email' => 'webspyretech@gmail.com',
            'username' => 'existing_user',
        ]);

        $this->artisan('hyrly:provision-platform-owner')
            ->expectsOutputToContain('Refusing to automatically elevate')
            ->assertExitCode(1);

        $this->assertNull($existing->refresh()->platform_role);
    }

    public function test_provisioning_refuses_duplicate_superadmin_with_different_account(): void
    {
        config(['hyrly.platform.provisioning_enabled' => true]);
        User::factory()->platformSuperAdmin()->create([
            'email' => 'other-owner@example.com',
            'username' => 'otherowner',
        ]);

        $this->artisan('hyrly:provision-platform-owner')
            ->expectsOutputToContain('already exists with a different account')
            ->assertExitCode(1);

        $this->assertSame(1, User::query()->where('platform_role', PlatformRole::SuperAdmin)->count());
    }

    public function test_provisioning_rejects_weak_password(): void
    {
        config(['hyrly.platform.provisioning_enabled' => true]);

        $this->artisan('hyrly:provision-platform-owner')
            ->expectsQuestion('Enter a strong password for the Platform Super Admin (min 12 chars, mixed case, number, symbol)', 'weakpass')
            ->expectsQuestion('Confirm password', 'weakpass')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }
}
