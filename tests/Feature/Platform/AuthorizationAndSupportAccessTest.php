<?php

namespace Tests\Feature\Platform;

use App\Enums\OrganizationRole;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Role;
use App\Models\SupportAccessSession;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AuthorizationAndSupportAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function test_all_canonical_roles_are_seeded(): void
    {
        $this->assertSame(1, Role::query()->where('scope', Role::SCOPE_PLATFORM)->count());
        $this->assertSame(14, Role::query()->where('scope', Role::SCOPE_ORGANIZATION)->count());
    }

    public function test_superadmin_without_2fa_is_redirected_to_security_setup(): void
    {
        $superAdmin = User::factory()->platformSuperAdmin()->create();

        $response = $this->actingAs($superAdmin)->get(route('platform.overview'));

        $response->assertRedirect(route('security.edit'));
    }

    public function test_superadmin_with_2fa_can_access_platform_without_org_membership(): void
    {
        $superAdmin = User::factory()->platformSuperAdmin()->withTwoFactor()->create();

        $this->assertSame(0, $superAdmin->organizationMemberships()->count());

        $this->actingAs($superAdmin)
            ->get(route('platform.overview'))
            ->assertOk();
    }

    public function test_organization_users_are_blocked_from_platform_routes(): void
    {
        $org = Organization::factory()->create();
        $ownerRole = Role::query()->where('slug', OrganizationRole::OrganizationOwner->value)->firstOrFail();

        $orgOwner = User::factory()->withTwoFactor()->create();
        OrganizationMembership::query()->create([
            'organization_id' => $org->id,
            'user_id' => $orgOwner->id,
            'role_id' => $ownerRole->id,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->actingAs($orgOwner)
            ->get(route('platform.overview'))
            ->assertForbidden();

        $this->actingAs($orgOwner)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $org->id,
                'reason' => 'Unauthorized escalation attempt',
                'duration_minutes' => 30,
            ])
            ->assertForbidden();
    }

    public function test_cross_tenant_access_is_denied_without_membership_or_support_session(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $employeeRole = Role::query()->where('slug', OrganizationRole::Employee->value)->firstOrFail();

        $userA = User::factory()->create();
        OrganizationMembership::query()->create([
            'organization_id' => $orgA->id,
            'user_id' => $userA->id,
            'role_id' => $employeeRole->id,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->actingAs($userA)->get(route('organizations.show', $orgA))->assertOk();
        $this->actingAs($userA)->get(route('organizations.show', $orgB))->assertForbidden();

        // Even a Platform Super Admin cannot silently access tenant orgs without support access
        $superAdmin = User::factory()->platformSuperAdmin()->withTwoFactor()->create();
        $this->actingAs($superAdmin)->get(route('organizations.show', $orgA))->assertForbidden();
    }

    public function test_user_can_hold_different_roles_across_multiple_organizations(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $ownerRole = Role::query()->where('slug', OrganizationRole::OrganizationOwner->value)->firstOrFail();
        $recruiterRole = Role::query()->where('slug', OrganizationRole::Recruiter->value)->firstOrFail();

        $user = User::factory()->create();
        OrganizationMembership::query()->create([
            'organization_id' => $orgA->id,
            'user_id' => $user->id,
            'role_id' => $ownerRole->id,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
        OrganizationMembership::query()->create([
            'organization_id' => $orgB->id,
            'user_id' => $user->id,
            'role_id' => $recruiterRole->id,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->assertTrue($user->hasOrganizationRole($orgA, OrganizationRole::OrganizationOwner));
        $this->assertFalse($user->hasOrganizationRole($orgB, OrganizationRole::OrganizationOwner));
        $this->assertTrue($user->hasOrganizationRole($orgB, OrganizationRole::Recruiter));
        $this->assertTrue($user->can('manage', $orgA));
        $this->assertFalse($user->can('manage', $orgB));
    }

    public function test_support_access_requires_reason_is_audited_time_limited_and_revocable(): void
    {
        $google2fa = new Google2FA;
        $secret = $google2fa->generateSecretKey();
        $superAdmin = User::factory()->platformSuperAdmin()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();

        // Missing/short reason is rejected
        $this->actingAs($superAdmin)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $orgA->id,
                'reason' => 'short',
                'duration_minutes' => 60,
                'totp_code' => $google2fa->getCurrentOtp($secret),
            ])
            ->assertSessionHasErrors('reason');

        // Valid explicit initiation with real fresh TOTP
        $this->actingAs($superAdmin)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $orgA->id,
                'reason' => 'Ticket #HYR-1042: Investigating login issue with customer owner.',
                'duration_minutes' => 60,
                'totp_code' => $google2fa->getCurrentOtp($secret),
            ])
            ->assertRedirect(route('organizations.show', $orgA));

        $session = SupportAccessSession::query()->firstOrFail();
        $this->assertNotNull($session->two_factor_verified_at);
        $this->assertSame(SupportAccessSession::VERIFICATION_METHOD_TOTP, $session->verification_method);
        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'support_access.initiated',
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $orgA->id,
            'support_access_session_id' => $session->id,
        ]);

        // Allowed for Org A, still denied for Org B
        $this->actingAs($superAdmin)->get(route('organizations.show', $orgA))->assertOk();
        $this->actingAs($superAdmin)->get(route('organizations.show', $orgB))->assertForbidden();

        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'support_access.used',
            'organization_id' => $orgA->id,
            'support_access_session_id' => $session->id,
        ]);

        // Revocation immediately blocks access
        $this->actingAs($superAdmin)
            ->delete(route('platform.support-access.destroy', $session))
            ->assertRedirect(route('platform.overview'));

        $this->actingAs($superAdmin)->get(route('organizations.show', $orgA))->assertForbidden();
        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'support_access.revoked',
            'support_access_session_id' => $session->id,
        ]);
    }

    public function test_expired_support_access_session_is_rejected(): void
    {
        $superAdmin = User::factory()->platformSuperAdmin()->withTwoFactor()->create();
        $org = Organization::factory()->create();

        SupportAccessSession::query()->create([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Expired ticket investigation session.',
            'started_at' => now()->subHours(2),
            'expires_at' => now()->subMinute(),
        ]);

        $this->actingAs($superAdmin)
            ->get(route('organizations.show', $org))
            ->assertForbidden();
    }
}
