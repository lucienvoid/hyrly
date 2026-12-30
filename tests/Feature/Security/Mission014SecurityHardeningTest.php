<?php

namespace Tests\Feature\Security;

use App\Enums\OrganizationRole;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Role;
use App\Models\SupportAccessSession;
use App\Models\User;
use App\Services\Security\SupportAccessIssuer;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class Mission014SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function test_restricted_runtime_role_cannot_mutate_truncate_or_bypass_audit_logs(): void
    {
        $runtimeUser = getenv('DB_RUNTIME_USERNAME') ?: 'hyrly_app';
        $runtimePass = getenv('DB_RUNTIME_PASSWORD') ?: '';

        if ($runtimePass === '') {
            $this->fail('DB_RUNTIME_PASSWORD must be provided. Security runtime-role tests may not be skipped silently.');
        }

        Config::set('database.connections.pgsql_runtime_probe', [
            'driver' => 'pgsql',
            'host' => config('database.connections.pgsql.host'),
            'port' => config('database.connections.pgsql.port'),
            'database' => config('database.connections.pgsql.database'),
            'username' => $runtimeUser,
            'password' => $runtimePass,
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
        DB::purge('pgsql_runtime_probe');

        $runtime = DB::connection('pgsql_runtime_probe');

        // Confirm restricted role attributes (never superuser, owner, bypassrls, etc.).
        $roleInfo = $runtime->selectOne(
            'SELECT rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls FROM pg_roles WHERE rolname = ?',
            [$runtimeUser],
        );

        $this->assertNotNull($roleInfo);
        $this->assertFalse((bool) $roleInfo->rolsuper);
        $this->assertFalse((bool) $roleInfo->rolcreatedb);
        $this->assertFalse((bool) $roleInfo->rolcreaterole);
        $this->assertFalse((bool) $roleInfo->rolreplication);
        $this->assertFalse((bool) $roleInfo->rolbypassrls);

        $owner = $runtime->selectOne("SELECT tableowner FROM pg_tables WHERE schemaname = 'public' AND tablename = 'audit_logs'");
        $this->assertNotSame($runtimeUser, $owner->tableowner);

        // Legitimate runtime operations: SELECT + INSERT on audit_logs and CRUD on users.
        $auditId = $runtime->table('audit_logs')->insertGetId([
            'action' => 'runtime.probe',
            'created_at' => now(),
        ]);
        $this->assertGreaterThan(0, $auditId);
        $this->assertSame('runtime.probe', $runtime->table('audit_logs')->where('id', $auditId)->value('action'));

        $probeEmail = 'runtime-'.Str::lower(Str::random(6)).'@example.com';
        $probeUserId = $runtime->table('users')->insertGetId([
            'name' => 'Runtime Probe',
            'username' => 'rt_'.Str::lower(Str::random(8)),
            'email' => $probeEmail,
            'password' => 'hashed-probe',
            'is_active' => true,
        ]);
        $runtime->table('users')->where('id', $probeUserId)->update(['name' => 'Runtime Updated']);
        $this->assertSame('Runtime Updated', $runtime->table('users')->where('id', $probeUserId)->value('name'));
        $runtime->table('users')->where('id', $probeUserId)->delete();

        // Forbidden operations under runtime role.
        $forbiddenStatements = [
            fn () => $runtime->table('audit_logs')->where('id', $auditId)->update(['action' => 'tampered']),
            fn () => $runtime->table('audit_logs')->where('id', $auditId)->delete(),
            fn () => $runtime->statement('TRUNCATE TABLE audit_logs'),
            fn () => $runtime->statement('ALTER TABLE audit_logs DISABLE TRIGGER audit_logs_immutable_trigger'),
            fn () => $runtime->statement('DROP TRIGGER audit_logs_immutable_trigger ON audit_logs'),
            fn () => $runtime->statement('CREATE TABLE public.should_fail_runtime_ddl (id int)'),
            fn () => $runtime->table('migrations')->count(),
        ];

        foreach ($forbiddenStatements as $attempt) {
            try {
                $runtime->transaction($attempt);
                $this->fail('Expected QueryException under restricted runtime PostgreSQL role.');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }

        // Confirm audit record survived unchanged.
        $this->assertSame('runtime.probe', $runtime->table('audit_logs')->where('id', $auditId)->value('action'));
    }

    public function test_privileged_confirmed_2fa_cannot_be_silently_overwritten_with_force_flag(): void
    {
        $owner = User::factory()->platformSuperAdmin()->withTwoFactor()->create();
        $originalSecret = $owner->two_factor_secret;
        $originalRecovery = $owner->two_factor_recovery_codes;
        $originalConfirmedAt = $owner->two_factor_confirmed_at;

        $csrf = 'valid-test-csrf-token';

        $this->actingAs($owner)
            ->withSession([
                '_token' => $csrf,
                'auth.password_confirmed_at' => time(),
            ])
            ->post('/user/two-factor-authentication', [
                '_token' => $csrf,
                'force' => '1',
            ])
            ->assertRedirect(route('security.edit'));

        $owner->refresh();
        $this->assertSame($originalSecret, $owner->two_factor_secret);
        $this->assertSame($originalRecovery, $owner->two_factor_recovery_codes);
        $this->assertEquals($originalConfirmedAt, $owner->two_factor_confirmed_at);

        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'security.two_factor_replace_blocked',
            'actor_user_id' => $owner->id,
        ]);

        // Also verify JSON API returns 403.
        $this->actingAs($owner)
            ->withSession([
                '_token' => $csrf,
                'auth.password_confirmed_at' => time(),
            ])
            ->postJson('/user/two-factor-authentication', [
                '_token' => $csrf,
                'force' => true,
            ])
            ->assertForbidden();
    }

    public function test_non_privileged_user_can_manage_2fa_but_cannot_force_overwrite_confirmed_secret(): void
    {
        $user = User::factory()->create();
        $csrf = 'non-priv-csrf-token';

        // Initial enable allowed
        $this->actingAs($user)
            ->withSession([
                '_token' => $csrf,
                'auth.password_confirmed_at' => time(),
            ])
            ->post('/user/two-factor-authentication', ['_token' => $csrf])
            ->assertRedirect();

        $this->assertNotNull($user->refresh()->two_factor_secret);

        // Mark confirmed, then verify force=1 overwrite is blocked until disabled
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $secretBefore = $user->two_factor_secret;

        $this->actingAs($user)
            ->withSession([
                '_token' => $csrf,
                'auth.password_confirmed_at' => time(),
            ])
            ->post('/user/two-factor-authentication', ['_token' => $csrf, 'force' => '1'])
            ->assertRedirect(route('security.edit'));

        $this->assertSame($secretBefore, $user->refresh()->two_factor_secret);

        // Legitimate disable workflow remains preserved for non-privileged users
        $this->actingAs($user)
            ->withSession([
                '_token' => $csrf,
                'auth.password_confirmed_at' => time(),
            ])
            ->delete('/user/two-factor-authentication', ['_token' => $csrf])
            ->assertRedirect();

        $this->assertNull($user->refresh()->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
    }

    public function test_privileged_2fa_endpoints_require_fresh_password_confirmation(): void
    {
        $owner = User::factory()->platformSuperAdmin()->withTwoFactor()->create();
        $oldRecovery = $owner->two_factor_recovery_codes;
        $csrf = 'priv-reauth-csrf';

        // Stale password confirmation (20 minutes ago > 15 min window) is rejected
        $this->actingAs($owner)
            ->withSession([
                '_token' => $csrf,
                'auth.password_confirmed_at' => time() - 1200,
            ])
            ->post('/user/two-factor-recovery-codes', ['_token' => $csrf])
            ->assertRedirect(route('password.confirm'));

        $this->actingAs($owner)
            ->withSession([
                '_token' => $csrf,
                'auth.password_confirmed_at' => time() - 1200,
            ])
            ->getJson('/user/two-factor-secret-key')
            ->assertStatus(423);

        $this->assertSame($oldRecovery, $owner->refresh()->two_factor_recovery_codes);

        // Fresh password confirmation succeeds and logs audit event
        $this->actingAs($owner)
            ->withSession([
                '_token' => $csrf,
                'auth.password_confirmed_at' => time(),
            ])
            ->post('/user/two-factor-recovery-codes', ['_token' => $csrf])
            ->assertRedirect();

        $this->assertNotSame($oldRecovery, $owner->refresh()->two_factor_recovery_codes);
        $this->assertDatabaseHas(AuditLog::class, [
            'action' => 'security.two_factor_recovery_codes_regenerated',
            'actor_user_id' => $owner->id,
        ]);
    }

    public function test_privileged_accounts_without_confirmed_2fa_cannot_access_dashboard_or_platform(): void
    {
        $superAdmin = User::factory()->platformSuperAdmin()->create();
        $platformAdmin = User::factory()->platformAdmin()->create();
        $org = Organization::factory()->create();
        $employeeRole = Role::query()->where('slug', OrganizationRole::Employee->value)->firstOrFail();

        OrganizationMembership::query()->create([
            'organization_id' => $org->id,
            'user_id' => $platformAdmin->id,
            'role_id' => $employeeRole->id,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        foreach ([$superAdmin, $platformAdmin] as $user) {
            $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('security.edit'));
            $this->actingAs($user)->getJson(route('dashboard'))->assertForbidden();
            $this->actingAs($user)->get(route('platform.overview'))->assertRedirect(route('security.edit'));
        }

        $this->actingAs($platformAdmin)->get(route('organizations.show', $org))->assertRedirect(route('security.edit'));
    }

    public function test_password_change_regenerates_current_session_id_and_revokes_other_sessions(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-remember']);

        DB::table('sessions')->insert([
            'id' => 'other-device-abc',
            'user_id' => $user->id,
            'ip_address' => '192.168.1.99',
            'user_agent' => 'Other Device',
            'payload' => base64_encode('other'),
            'last_activity' => time(),
        ]);

        $this->actingAs($user)
            ->withSession(['_marker' => 'keep'])
            ->from(route('security.edit'));

        $oldSessionId = session()->getId();

        $this->actingAs($user)
            ->withSession(['_marker' => 'keep'])
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'Str0ng!Rotate#2026',
                'password_confirmation' => 'Str0ng!Rotate#2026',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'));

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($oldSessionId, session()->getId());
        $this->assertSame(0, DB::table('sessions')->where('id', 'other-device-abc')->count());
        $this->assertNotSame('old-remember', $user->refresh()->remember_token);
    }

    public function test_disabled_user_passkey_verified_event_rolls_back_last_used_at(): void
    {
        $disabledUser = User::factory()->inactive()->create();
        $passkey = new Passkey;
        $passkey->forceFill([
            'user_id' => $disabledUser->id,
            'name' => 'Test Passkey',
            'credential_id' => 'cred-'.Str::random(12),
            'credential' => ['id' => 'test'],
            'last_used_at' => null,
        ])->save();

        try {
            DB::transaction(function () use ($disabledUser, $passkey): void {
                $passkey->forceFill(['last_used_at' => now()])->save();
                PasskeyVerified::dispatch($disabledUser, $passkey);
            });
            $this->fail('Expected InvalidPasskeyException for disabled user.');
        } catch (InvalidPasskeyException) {
            $this->assertTrue(true);
        }

        // Because the exception fired inside DB::transaction, last_used_at rolled back.
        $this->assertNull($passkey->fresh()->last_used_at);
    }

    public function test_read_only_support_access_blocks_all_mutating_methods_and_spoofing(): void
    {
        Route::middleware(['web', 'auth', 'two-factor.enforced', 'org.access'])
            ->any('/_test/org-mutation/{organization}', fn (Organization $organization) => response()->json(['ok' => true, 'org' => $organization->slug]));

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
            reason: 'Testing all HTTP mutation verbs.',
            durationMinutes: 60,
            mode: SupportAccessSession::MODE_READ_ONLY,
            totpCode: $google2fa->getCurrentOtp($secret),
        );

        // Safe methods succeed
        foreach (['GET', 'HEAD', 'OPTIONS'] as $safeMethod) {
            $this->actingAs($superAdmin)
                ->call($safeMethod, "/_test/org-mutation/{$org->slug}")
                ->assertOk();
        }

        // Mutating verbs and method spoofing are denied and audited
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->actingAs($superAdmin)
                ->call($method, "/_test/org-mutation/{$org->slug}")
                ->assertForbidden();
        }

        foreach (['PUT', 'PATCH', 'DELETE'] as $spoofedMethod) {
            $this->actingAs($superAdmin)
                ->post("/_test/org-mutation/{$org->slug}", ['_method' => $spoofedMethod])
                ->assertForbidden();
        }

        $deniedCount = AuditLog::query()
            ->where('action', 'support_access.write_denied')
            ->where('support_access_session_id', $session->id)
            ->count();
        $this->assertSame(7, $deniedCount);

        // read_write mode permits mutation (still audited as support_access.used)
        $session->forceFill(['mode' => SupportAccessSession::MODE_READ_WRITE])->save();
        $this->actingAs($superAdmin)
            ->post("/_test/org-mutation/{$org->slug}")
            ->assertOk();
    }

    public function test_remaining_postgresql_check_constraints_and_truncate_trigger(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create();
        $role = Role::query()->where('slug', OrganizationRole::Employee->value)->firstOrFail();

        $invalidAttempts = [
            fn () => DB::table('organization_memberships')->insert([
                'organization_id' => $org->id,
                'user_id' => $user->id,
                'role_id' => $role->id,
                'status' => 'bogus',
            ]),
            fn () => DB::table('support_access_sessions')->insert([
                'uuid' => (string) Str::uuid(),
                'actor_user_id' => $user->id,
                'organization_id' => $org->id,
                'reason' => 'Valid reason string here',
                'mode' => 'admin_override',
                'started_at' => now(),
                'expires_at' => now()->addHour(),
            ]),
            fn () => DB::table('support_access_sessions')->insert([
                'uuid' => (string) Str::uuid(),
                'actor_user_id' => $user->id,
                'organization_id' => $org->id,
                'reason' => 'Valid reason string here',
                'mode' => 'read_only',
                'started_at' => now(),
                'expires_at' => now()->subMinute(),
            ]),
            fn () => DB::table('support_access_sessions')->insert([
                'uuid' => (string) Str::uuid(),
                'actor_user_id' => $user->id,
                'organization_id' => $org->id,
                'reason' => '   tiny   ',
                'mode' => 'read_only',
                'started_at' => now(),
                'expires_at' => now()->addHour(),
            ]),
            fn () => DB::statement('TRUNCATE TABLE audit_logs'),
        ];

        foreach ($invalidAttempts as $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail('Expected QueryException from PostgreSQL constraint/trigger.');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }
}
