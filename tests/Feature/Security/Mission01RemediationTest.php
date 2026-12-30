<?php

namespace Tests\Feature\Security;

use App\Enums\OrganizationRole;
use App\Enums\OrganizationStatus;
use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Role;
use App\Models\SupportAccessSession;
use App\Models\User;
use App\Services\Security\SessionRevocationService;
use App\Services\Security\SupportAccessIssuer;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class Mission01RemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function test_passkey_authorization_allows_active_users_and_blocks_disabled_users(): void
    {
        $activeUser = User::factory()->create(['is_active' => true]);
        $disabledUser = User::factory()->inactive()->create();

        $activePasskey = new Passkey;
        $activePasskey->setRelation('user', $activeUser);

        $disabledPasskey = new Passkey;
        $disabledPasskey->setRelation('user', $disabledUser);

        $request = Request::create('/passkeys/login', 'POST');

        $this->assertTrue(Passkeys::allowsLogin($request, $activePasskey));
        $this->assertFalse(Passkeys::allowsLogin($request, $disabledPasskey));
    }

    public function test_deactivated_user_holding_existing_session_is_evicted_from_protected_routes(): void
    {
        $user = User::factory()->withTwoFactor()->platformSuperAdmin()->create();
        $org = Organization::factory()->create();
        $employeeRole = Role::query()->where('slug', OrganizationRole::Employee->value)->firstOrFail();

        OrganizationMembership::query()->create([
            'organization_id' => $org->id,
            'user_id' => $user->id,
            'role_id' => $employeeRole->id,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        // Deactivate after session already exists
        $user->forceFill(['is_active' => false])->save();

        // Browser requests redirect to login
        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('identifier');
        $this->assertGuest();

        $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertRedirect(route('login'));

        $this->actingAs($user)
            ->get(route('platform.overview'))
            ->assertRedirect(route('login'));

        $this->actingAs($user)
            ->get(route('organizations.show', $org))
            ->assertRedirect(route('login'));

        // JSON/API requests receive 403
        $this->actingAs($user)
            ->getJson(route('dashboard'))
            ->assertForbidden()
            ->assertJson(['message' => 'This account has been deactivated.']);

        $this->assertFalse($user->refresh()->isPlatformSuperAdmin());
        $this->assertFalse($user->hasPlatformAccess());
    }

    public function test_deactivation_revokes_all_database_sessions_and_rotates_remember_token(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-remember-token']);

        DB::table('sessions')->insert([
            [
                'id' => 'sess-device-1',
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'Browser 1',
                'payload' => base64_encode('test'),
                'last_activity' => time(),
            ],
            [
                'id' => 'sess-device-2',
                'user_id' => $user->id,
                'ip_address' => '10.0.0.2',
                'user_agent' => 'Browser 2',
                'payload' => base64_encode('test'),
                'last_activity' => time(),
            ],
        ]);

        app(SessionRevocationService::class)->deactivateUser($user, reason: 'Compromised credentials');

        $this->assertFalse($user->refresh()->is_active);
        $this->assertNotSame('old-remember-token', $user->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'user.deactivated',
            'subject_id' => (string) $user->id,
        ]);
    }

    public function test_password_change_revokes_other_database_sessions_and_keeps_current_session(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-token']);
        $currentSessionId = 'current-session-id';

        DB::table('sessions')->insert([
            [
                'id' => $currentSessionId,
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'Current Browser',
                'payload' => base64_encode('test'),
                'last_activity' => time(),
            ],
            [
                'id' => 'other-device-session',
                'user_id' => $user->id,
                'ip_address' => '192.168.1.5',
                'user_agent' => 'Other Browser',
                'payload' => base64_encode('test'),
                'last_activity' => time(),
            ],
        ]);

        $this->actingAs($user)
            ->withSession(['_marker' => 'keep'])
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'Str0ng!Changed#2026',
                'password_confirmation' => 'Str0ng!Changed#2026',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'));

        // Current session stays authenticated; other device session row is revoked.
        $this->assertAuthenticatedAs($user);
        $this->assertSame(0, DB::table('sessions')->where('id', 'other-device-session')->count());
        $this->assertNotSame('old-token', $user->refresh()->remember_token);
        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'auth.password_changed',
            'actor_user_id' => $user->id,
        ]);
    }

    public function test_password_reset_revokes_all_sessions_and_does_not_auto_login(): void
    {
        Notification::fake();

        $user = User::factory()->create(['remember_token' => 'old-reset-token']);

        DB::table('sessions')->insert([
            'id' => 'stale-reset-session',
            'user_id' => $user->id,
            'ip_address' => '10.0.0.8',
            'user_agent' => 'Attacker Browser',
            'payload' => base64_encode('test'),
            'last_activity' => time(),
        ]);

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'Str0ng!Reset#2026',
                'password_confirmation' => 'Str0ng!Reset#2026',
            ])
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            return true;
        });

        $this->assertGuest();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertNotSame('old-reset-token', $user->refresh()->remember_token);
        $this->assertNull($user->platform_role);
        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'auth.password_reset',
            'actor_user_id' => $user->id,
        ]);
    }

    public function test_weak_passwords_are_rejected_by_centralized_policy(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Weak Pass User',
            'username' => 'weakuser',
            'email' => 'weak@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('password');

        $user = User::factory()->create();

        $this->actingAs($user)
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'short1!',
                'password_confirmation' => 'short1!',
            ])
            ->assertSessionHasErrors('password');
    }

    public function test_mass_assignment_cannot_set_platform_role_or_is_active(): void
    {
        $user = new User;
        $user->fill([
            'name' => 'Mass Assign Test',
            'username' => 'massassign',
            'email' => 'mass@example.com',
            'password' => 'Str0ng!Pass#2026',
            'platform_role' => PlatformRole::SuperAdmin->value,
            'is_active' => false,
        ]);
        $user->save();

        $fresh = $user->refresh();
        $this->assertNull($fresh->platform_role);
        $this->assertTrue($fresh->is_active);
    }

    public function test_sole_active_platform_super_admin_cannot_delete_own_account(): void
    {
        $owner = User::factory()->platformSuperAdmin()->withTwoFactor()->create();

        $this->actingAs($owner)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), [
                'password' => 'password',
            ])
            ->assertSessionHasErrors('password');

        $this->assertNotNull($owner->fresh());
    }

    public function test_privileged_user_cannot_disable_mandatory_two_factor_authentication(): void
    {
        $owner = User::factory()->platformSuperAdmin()->withTwoFactor()->create();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('two-factor.disable'))
            ->assertRedirect(route('security.edit'));

        $this->assertTrue($owner->refresh()->hasEnabledTwoFactorAuthentication());

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson(route('two-factor.disable'))
            ->assertForbidden();

        $this->assertTrue($owner->refresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_platform_admin_cannot_initiate_or_revoke_support_access(): void
    {
        $platformAdmin = User::factory()->platformAdmin()->withTwoFactor()->create();
        $superAdmin = User::factory()->platformSuperAdmin()->withTwoFactor()->create();
        $org = Organization::factory()->create();

        $session = SupportAccessSession::query()->create([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Super admin ticket investigation.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'started_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        // Platform admin can view /platform overview, but cannot start or revoke support access.
        $this->actingAs($platformAdmin)->get(route('platform.overview'))->assertOk();
        $this->actingAs($platformAdmin)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $org->id,
                'reason' => 'Unauthorized support session attempt.',
                'duration_minutes' => 30,
            ])
            ->assertForbidden();
        $this->actingAs($platformAdmin)
            ->delete(route('platform.support-access.destroy', $session))
            ->assertForbidden();

        $this->assertTrue($session->refresh()->isActive());
    }

    public function test_unconfirmed_2fa_blocks_support_access_even_via_policy_directly(): void
    {
        $superAdmin = User::factory()->platformSuperAdmin()->create([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
            'two_factor_confirmed_at' => null,
        ]);
        $org = Organization::factory()->create();

        SupportAccessSession::query()->create([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Testing unconfirmed 2FA enforcement.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'started_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        $this->assertNull($superAdmin->activeSupportAccessFor($org));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('view', $org));
        $this->actingAs($superAdmin)->get(route('organizations.show', $org))->assertRedirect(route('security.edit'));
        $this->actingAs($superAdmin)->getJson(route('organizations.show', $org))->assertForbidden();
    }

    public function test_inactive_and_platform_scoped_memberships_cannot_grant_org_access(): void
    {
        $org = Organization::factory()->create();
        $employeeRole = Role::query()->where('slug', OrganizationRole::Employee->value)->firstOrFail();
        $platformRole = Role::query()->where('slug', 'platform_super_admin')->firstOrFail();

        $invitedUser = User::factory()->create();
        OrganizationMembership::query()->create([
            'organization_id' => $org->id,
            'user_id' => $invitedUser->id,
            'role_id' => $employeeRole->id,
            'status' => OrganizationMembership::STATUS_INVITED,
        ]);

        $platformRoleMember = User::factory()->create();
        OrganizationMembership::query()->create([
            'organization_id' => $org->id,
            'user_id' => $platformRoleMember->id,
            'role_id' => $platformRole->id,
            'status' => OrganizationMembership::STATUS_ACTIVE,
        ]);

        $this->assertFalse($invitedUser->belongsToOrganization($org));
        $this->actingAs($invitedUser)->get(route('organizations.show', $org))->assertForbidden();

        $this->assertFalse($platformRoleMember->belongsToOrganization($org));
        $this->actingAs($platformRoleMember)->get(route('organizations.show', $org))->assertForbidden();
    }

    public function test_suspended_and_soft_deleted_organizations_enforce_access_rules(): void
    {
        $suspendedOrg = Organization::factory()->create(['status' => OrganizationStatus::Suspended]);
        $deletedOrg = Organization::factory()->create();
        $deletedOrg->delete();

        $ownerRole = Role::query()->where('slug', OrganizationRole::OrganizationOwner->value)->firstOrFail();
        $member = User::factory()->create();
        OrganizationMembership::query()->create([
            'organization_id' => $suspendedOrg->id,
            'user_id' => $member->id,
            'role_id' => $ownerRole->id,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        // Regular members are blocked from suspended orgs
        $this->assertFalse(Gate::forUser($member)->allows('view', $suspendedOrg));
        $this->assertFalse(Gate::forUser($member)->allows('manage', $suspendedOrg));
        $this->actingAs($member)->get(route('organizations.show', $suspendedOrg))->assertForbidden();

        // Soft-deleted org cannot receive support access
        $superAdmin = User::factory()->platformSuperAdmin()->withTwoFactor()->create();
        $this->actingAs($superAdmin)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $deletedOrg->id,
                'reason' => 'Attempt on soft-deleted tenant org.',
                'duration_minutes' => 30,
            ])
            ->assertSessionHasErrors('organization_id');
    }

    public function test_read_only_support_access_blocks_mutating_requests_and_logs_denial(): void
    {
        Route::middleware(['web', 'auth', 'org.access'])
            ->post('/_test/organizations/{organization}/mutate', fn (Organization $organization) => response()->json(['ok' => true, 'org' => $organization->slug]));

        $google2fa = new Google2FA;
        $secret = $google2fa->generateSecretKey();
        $superAdmin = User::factory()->platformSuperAdmin()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
        $org = Organization::factory()->create();

        $session = app(SupportAccessIssuer::class)->issueWithTotp(
            actor: $superAdmin,
            organization: $org,
            reason: 'Read-only ticket investigation session.',
            durationMinutes: 60,
            mode: SupportAccessSession::MODE_READ_ONLY,
            totpCode: $google2fa->getCurrentOtp($secret),
        );

        $this->actingAs($superAdmin)
            ->post("/_test/organizations/{$org->slug}/mutate")
            ->assertForbidden();

        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'support_access.write_denied',
            'organization_id' => $org->id,
            'support_access_session_id' => $session->id,
        ]);
    }

    public function test_audit_logs_are_immutable_in_eloquent_and_postgresql(): void
    {
        $log = AuditLog::record(action: 'security.test_event');

        // Eloquent guard
        try {
            $log->update(['action' => 'tampered']);
            $this->fail('Expected LogicException on AuditLog update.');
        } catch (\LogicException) {
            $this->assertTrue(true);
        }

        try {
            $log->delete();
            $this->fail('Expected LogicException on AuditLog delete.');
        } catch (\LogicException) {
            $this->assertTrue(true);
        }

        // PostgreSQL trigger guard (even bypassing Eloquent)
        try {
            DB::transaction(fn () => DB::table('audit_logs')->where('id', $log->id)->update(['action' => 'tampered']));
            $this->fail('Expected QueryException from PostgreSQL immutability trigger on UPDATE.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        try {
            DB::transaction(fn () => DB::table('audit_logs')->where('id', $log->id)->delete());
            $this->fail('Expected QueryException from PostgreSQL immutability trigger on DELETE.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        $this->assertSame('security.test_event', $log->fresh()->action);
    }

    public function test_hard_deleting_organization_with_support_sessions_is_restricted(): void
    {
        $superAdmin = User::factory()->platformSuperAdmin()->withTwoFactor()->create();
        $org = Organization::factory()->create();

        SupportAccessSession::query()->create([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Evidence preservation verification.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'started_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        try {
            DB::transaction(fn () => $org->forceDelete());
            $this->fail('Expected QueryException due to RESTRICT FK on support_access_sessions.organization_id.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        $this->assertDatabaseHas('support_access_sessions', ['organization_id' => $org->id]);
    }

    public function test_postgresql_check_constraints_reject_invalid_domain_values(): void
    {
        $constraints = [
            fn () => DB::table('roles')->insert([
                'slug' => 'bad_scope_'.Str::random(4),
                'name' => 'Bad Scope',
                'scope' => 'invalid_scope',
                'is_system' => false,
            ]),
            fn () => DB::table('organizations')->insert([
                'uuid' => (string) Str::uuid(),
                'name' => 'Bad Org',
                'slug' => 'bad-org-'.Str::random(4),
                'status' => 'deleted_by_hacker',
            ]),
            fn () => DB::table('users')->insert([
                'name' => 'Bad Role User',
                'username' => 'badrole_'.Str::lower(Str::random(6)),
                'email' => Str::lower(Str::random(6)).'@example.com',
                'password' => 'hashed',
                'platform_role' => 'god_mode',
                'is_active' => true,
            ]),
        ];

        foreach ($constraints as $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail('Expected QueryException from PostgreSQL CHECK constraint.');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }
}
