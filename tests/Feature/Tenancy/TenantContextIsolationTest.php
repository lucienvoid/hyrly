<?php

namespace Tests\Feature\Tenancy;

use App\Enums\OrganizationMembershipStatus;
use App\Enums\OrganizationRole;
use App\Enums\OrganizationStatus;
use App\Enums\PlatformRole;
use App\Http\Middleware\EnsureOrganizationAccess;
use App\Http\Middleware\EnsureTwoFactorEnforced;
use App\Http\Middleware\EnsureUserIsActive;
use App\Jobs\SystemTenantJob;
use App\Jobs\TenantJob;
use App\Models\AuditLog;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Role;
use App\Models\SupportAccessSession;
use App\Models\User;
use App\Services\Security\SupportAccessIssuer;
use App\Services\TenantContext;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use PragmaRX\Google2FA\Google2FA;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class TenantContextIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        // Session-scoped PostgreSQL temp tables (never touch persistent schema).
        DB::statement('DROP TABLE IF EXISTS m21_tenant_items');
        DB::statement(<<<'SQL'
            CREATE TEMP TABLE m21_tenant_items (
                id BIGSERIAL PRIMARY KEY,
                organization_id BIGINT NOT NULL,
                title VARCHAR(255) NOT NULL,
                created_at TIMESTAMP NULL,
                updated_at TIMESTAMP NULL
            )
        SQL);

        DB::statement('DROP TABLE IF EXISTS m21_soft_tenant_items');
        DB::statement(<<<'SQL'
            CREATE TEMP TABLE m21_soft_tenant_items (
                id BIGSERIAL PRIMARY KEY,
                organization_id BIGINT NOT NULL,
                title VARCHAR(255) NOT NULL,
                deleted_at TIMESTAMP NULL,
                created_at TIMESTAMP NULL,
                updated_at TIMESTAMP NULL
            )
        SQL);
    }

    protected function tearDown(): void
    {
        DB::statement('DROP TABLE IF EXISTS m21_soft_tenant_items');
        DB::statement('DROP TABLE IF EXISTS m21_tenant_items');
        app(TenantContext::class)->clear();

        parent::tearDown();
    }

    public function test_missing_tenant_context_throws_logic_exception(): void
    {
        $context = app(TenantContext::class);
        $context->clear();

        $this->assertFalse($context->hasContext());
        $this->assertNull($context->current());
        $this->assertNull($context->id());

        foreach ([
            fn () => $context->require(),
            fn () => $context->requireId(),
            fn () => TenantItemStub::query()->get(),
            fn () => TenantItemStub::query()->create(['title' => 'Orphan record']),
        ] as $probe) {
            try {
                $probe();
                $this->fail('Expected LogicException without active TenantContext');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_valid_tenant_context_scopes_queries_and_auto_assigns_organization_id(): void
    {
        $orgA = Organization::factory()->create(['name' => 'Org Alpha']);
        $orgB = Organization::factory()->create(['name' => 'Org Beta']);
        $context = app(TenantContext::class);

        $itemA = $context->runAs($orgA, fn (): TenantItemStub => TenantItemStub::query()->create([
            'title' => 'Alpha Secret',
        ]));

        $itemB = $context->runAs($orgB, fn (): TenantItemStub => TenantItemStub::query()->create([
            'title' => 'Beta Secret',
        ]));

        $this->assertSame($orgA->id, $itemA->organization_id);
        $this->assertSame($orgB->id, $itemB->organization_id);

        $context->runAs($orgA, function () use ($itemA, $itemB): void {
            $this->assertSame(['Alpha Secret'], TenantItemStub::query()->pluck('title')->all());
            $this->assertNotNull(TenantItemStub::query()->find($itemA->id));
            $this->assertNull(TenantItemStub::query()->find($itemB->id));
        });

        $context->runAs($orgB, function () use ($itemA, $itemB): void {
            $this->assertSame(['Beta Secret'], TenantItemStub::query()->pluck('title')->all());
            $this->assertNotNull(TenantItemStub::query()->find($itemB->id));
            $this->assertNull(TenantItemStub::query()->find($itemA->id));
        });
    }

    public function test_mismatched_organization_id_is_rejected_on_create_and_update(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $context = app(TenantContext::class);

        $context->runAs($orgA, function () use ($orgB): void {
            try {
                TenantItemStub::query()->create([
                    'organization_id' => $orgB->id,
                    'title' => 'Spoofed Org B Row',
                ]);
                $this->fail('Expected LogicException for mismatched organization_id on create');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        });

        $itemB = $context->runAs($orgB, fn (): TenantItemStub => TenantItemStub::query()->create([
            'title' => 'Original Org B',
        ]));

        $context->runAs($orgA, function () use ($itemB): void {
            try {
                $itemB->title = 'Tampered';
                $itemB->save();
                $this->fail('Expected LogicException when updating another org record');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        });

        $context->runAs($orgB, function () use ($orgA, $itemB): void {
            $this->expectException(LogicException::class);
            $itemB->organization_id = $orgA->id;
            $itemB->save();
        });
    }

    public function test_deletion_soft_delete_force_delete_and_restore_enforce_ownership(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $context = app(TenantContext::class);

        $itemB = $context->runAs($orgB, fn (): TenantItemStub => TenantItemStub::query()->create(['title' => 'Org B Hard Row']));
        $softB = $context->runAs($orgB, fn (): SoftTenantItemStub => SoftTenantItemStub::query()->create(['title' => 'Org B Soft Row']));

        // Deleting without context must fail closed.
        try {
            $itemB->delete();
            $this->fail('Expected LogicException deleting without TenantContext');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        // Cross-tenant delete(), soft-delete, and forceDelete() must all throw LogicException.
        $context->runAs($orgA, function () use ($itemB, $softB): void {
            foreach ([
                fn () => $itemB->delete(),
                fn () => $softB->delete(),
                fn () => $softB->forceDelete(),
            ] as $probe) {
                try {
                    $probe();
                    $this->fail('Expected LogicException on cross-tenant delete');
                } catch (LogicException) {
                    $this->addToAssertionCount(1);
                }
            }
        });

        // Rows must remain untouched in PostgreSQL.
        $context->runAs($orgB, function () use ($itemB, $softB): void {
            $this->assertNotNull(TenantItemStub::query()->find($itemB->id));
            $this->assertNotNull(SoftTenantItemStub::query()->find($softB->id));
        });

        // Soft-delete inside owning Org B succeeds, then cross-tenant restore() fails closed.
        // Reload fresh model after the aborted forceDelete() so Laravel's in-memory forceDeleting flag is reset.
        $context->runAs($orgB, function () use (&$softB): void {
            $softB = SoftTenantItemStub::query()->findOrFail($softB->id);
            $softB->delete();
        });

        $context->runAs($orgA, function () use ($softB): void {
            try {
                $softB->restore();
                $this->fail('Expected LogicException restoring another org soft-deleted record');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        });

        // Owning Org B may restore, forceDelete, and hard-delete normally.
        $context->runAs($orgB, function () use ($itemB, $softB): void {
            $softB->restore();
            $this->assertNotNull(SoftTenantItemStub::query()->find($softB->id));
            $softB->forceDelete();
            $this->assertNull(SoftTenantItemStub::withTrashed()->find($softB->id));

            $itemB->delete();
            $this->assertNull(TenantItemStub::query()->find($itemB->id));
        });
    }

    public function test_nested_run_as_and_exceptions_restore_previous_context(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $context = app(TenantContext::class);

        $this->assertFalse($context->hasContext());

        $context->runAs($orgA, function () use ($context, $orgB, $orgA): void {
            $this->assertSame($orgA->id, $context->requireId());

            $context->runAs($orgB, function () use ($context, $orgB): void {
                $this->assertSame($orgB->id, $context->requireId());
            });

            $this->assertSame($orgA->id, $context->requireId());

            try {
                $context->runAs($orgB, function () use ($context, $orgB): void {
                    $this->assertSame($orgB->id, $context->requireId());
                    throw new RuntimeException('Boom inside Org B');
                });
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }

            $this->assertSame($orgA->id, $context->requireId());
        });

        $this->assertFalse($context->hasContext());
    }

    public function test_scoped_container_binding_does_not_leak_across_lifecycles(): void
    {
        $orgA = Organization::factory()->create();

        $first = app(TenantContext::class);
        $this->assertSame($first, app(TenantContext::class));

        $first->set($orgA);
        $this->assertSame($orgA->id, app(TenantContext::class)->requireId());

        $this->app->forgetScopedInstances();

        $nextLifecycle = app(TenantContext::class);
        $this->assertNotSame($first, $nextLifecycle);
        $this->assertFalse($nextLifecycle->hasContext());
    }

    public function test_invalid_non_active_and_unauthorized_support_sessions_cannot_establish_context(): void
    {
        $context = app(TenantContext::class);

        $unsaved = new Organization(['name' => 'Ghost Org', 'slug' => 'ghost-org', 'status' => OrganizationStatus::Active]);
        $suspended = Organization::factory()->create(['status' => OrganizationStatus::Suspended]);
        $archived = Organization::factory()->create(['status' => OrganizationStatus::Archived]);
        $deleted = Organization::factory()->create();
        $deleted->delete();

        foreach ([$unsaved, $suspended, $archived, $deleted] as $invalidOrg) {
            try {
                $context->set($invalidOrg);
                $this->fail('Expected LogicException for invalid/non-active organization');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $google2fa = new Google2FA;
        $secret = $google2fa->generateSecretKey();
        $confirmedAdmin = User::factory()->create([
            'platform_role' => PlatformRole::SuperAdmin,
            'is_active' => true,
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]);

        // Valid matching active support access session issued via fresh TOTP succeeds.
        $validSupport = app(SupportAccessIssuer::class)->issueWithTotp(
            actor: $confirmedAdmin,
            organization: $suspended,
            reason: 'Incident review for suspended tenant.',
            durationMinutes: 30,
            mode: SupportAccessSession::MODE_READ_ONLY,
            totpCode: $google2fa->getCurrentOtp($secret),
        );

        $context->runAs($suspended, function () use ($context, $suspended, $validSupport): void {
            $this->assertSame($suspended->id, $context->requireId());
            $this->assertTrue($context->isSupportAccess());
            $this->assertTrue($context->isReadOnlySupport());
            $this->assertSame($validSupport->id, $context->supportAccessSession()?->id);
        }, $validSupport);

        // Mismatched organization rejected.
        $otherOrg = Organization::factory()->create();
        try {
            $context->set($otherOrg, $validSupport);
            $this->fail('Expected LogicException for mismatched support access session');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        // Expired support session rejected.
        $expired = SupportAccessSession::query()->create([
            'actor_user_id' => $confirmedAdmin->id,
            'organization_id' => $suspended->id,
            'reason' => 'Expired incident support session.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'started_at' => now()->subHours(2),
            'expires_at' => now()->subMinute(),
        ]);

        // Revoked support session rejected.
        $revoked = SupportAccessSession::query()->create([
            'actor_user_id' => $confirmedAdmin->id,
            'organization_id' => $suspended->id,
            'reason' => 'Revoked incident support session.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'started_at' => now()->subMinutes(10),
            'expires_at' => now()->addMinutes(50),
            'ended_at' => now(),
            'ended_by_user_id' => $confirmedAdmin->id,
        ]);

        // In-memory tampered expiry rejected because TenantContext reloads from PostgreSQL.
        $tampered = $expired->replicate();
        $tampered->id = $expired->id;
        $tampered->exists = true;
        $tampered->expires_at = now()->addHours(2);

        // Unconfirmed 2FA actor rejected even on direct TenantContext::set().
        $unconfirmedAdmin = User::factory()->create([
            'platform_role' => PlatformRole::SuperAdmin,
            'is_active' => true,
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => null,
        ]);
        $unconfirmedSupport = SupportAccessSession::query()->create([
            'actor_user_id' => $unconfirmedAdmin->id,
            'organization_id' => $suspended->id,
            'reason' => 'Unconfirmed 2FA attempt must fail.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'started_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);

        // Deactivated actor rejected even with active session row.
        $inactiveAdmin = User::factory()->create([
            'platform_role' => PlatformRole::SuperAdmin,
            'is_active' => false,
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ]);
        $inactiveSupport = SupportAccessSession::query()->create([
            'actor_user_id' => $inactiveAdmin->id,
            'organization_id' => $suspended->id,
            'reason' => 'Inactive admin session must fail.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'started_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);

        // Fabricated unpersisted support session rejected.
        $fabricated = new SupportAccessSession([
            'actor_user_id' => $confirmedAdmin->id,
            'organization_id' => $suspended->id,
            'reason' => 'Fabricated unpersisted session.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'started_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);

        foreach ([$expired, $revoked, $tampered, $unconfirmedSupport, $inactiveSupport, $fabricated] as $badSession) {
            try {
                $context->set($suspended, $badSession);
                $this->fail('Expected LogicException for invalid/unauthorized support session');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_enforceable_tenant_jobs_dispatch_with_di_and_isolate_nested_context(): void
    {
        $this->assertTrue((new ReflectionMethod(TenantJob::class, 'handle'))->isFinal());
        $this->assertTrue((new ReflectionMethod(TenantJob::class, 'isSystemActor'))->isFinal());
        $this->assertTrue((new ReflectionMethod(SystemTenantJob::class, 'handle'))->isFinal());
        $this->assertTrue((new ReflectionMethod(SystemTenantJob::class, 'isSystemActor'))->isFinal());

        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $suspendedOrg = Organization::factory()->create(['status' => OrganizationStatus::Suspended]);
        $member = User::factory()->create(['is_active' => true]);
        $role = Role::query()->where('slug', OrganizationRole::Employee->value)->firstOrFail();

        OrganizationMembership::query()->create([
            'organization_id' => $orgA->id,
            'user_id' => $member->id,
            'role_id' => $role->id,
            'status' => OrganizationMembershipStatus::Active,
        ]);

        TenantProbeService::$recorded = [];
        $context = app(TenantContext::class);

        // Dispatch real SystemTenantJob through Laravel's queue dispatcher with DI.
        SampleSystemTenantJob::dispatchSync($orgA->id, 'System A Item');
        $this->assertFalse($context->hasContext());
        $this->assertSame(["system:{$orgA->id}:System A Item"], TenantProbeService::$recorded);

        // Ensure payload contains only scalar organization ID, never TenantContext or Organization.
        $serialized = serialize(new SampleSystemTenantJob($orgA->id, 'Check'));
        $this->assertStringNotContainsString(TenantContext::class, $serialized);
        $this->assertStringNotContainsString(Organization::class, $serialized);

        // Dispatch Org B job while Org A context is already active — must isolate and restore Org A.
        $context->runAs($orgA, function () use ($orgA, $orgB, $context): void {
            SampleSystemTenantJob::dispatchSync($orgB->id, 'System B Item');
            $this->assertSame($orgA->id, $context->requireId());

            try {
                ThrowingSystemTenantJob::dispatchSync($orgB->id);
                $this->fail('Expected RuntimeException from ThrowingSystemTenantJob');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }

            $this->assertSame($orgA->id, $context->requireId());
        });
        $this->assertFalse($context->hasContext());

        // User-initiated TenantJob succeeds while active, fails once membership is suspended or actor deactivated.
        SampleUserTenantJob::dispatchSync($orgA->id, $member->id, 'User A Item');
        $this->assertFalse($context->hasContext());
        $this->assertContains("user:{$orgA->id}:User A Item", TenantProbeService::$recorded);

        OrganizationMembership::query()
            ->where('organization_id', $orgA->id)
            ->where('user_id', $member->id)
            ->update(['status' => OrganizationMembershipStatus::Suspended->value]);

        try {
            SampleUserTenantJob::dispatchSync($orgA->id, $member->id, 'Should Fail');
            $this->fail('Expected RuntimeException when actor membership is suspended');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // Suspended organization rejected even for SystemTenantJob.
        try {
            SampleSystemTenantJob::dispatchSync($suspendedOrg->id, 'Should Fail');
            $this->fail('Expected RuntimeException for suspended organization');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // Missing handleInTenant method throws LogicException.
        $this->expectException(LogicException::class);
        MissingHandlerSystemJob::dispatchSync($orgA->id);
    }

    public function test_active_organizations_returns_only_eligible_distinct_organizations(): void
    {
        $user = User::factory()->create();
        $orgActiveMultiRole = Organization::factory()->create(['name' => 'Alpha Multi']);
        $orgActiveSingle = Organization::factory()->create(['name' => 'Beta Active']);
        $orgInvited = Organization::factory()->create(['name' => 'Invited Org']);
        $orgSuspendedMember = Organization::factory()->create(['name' => 'Suspended Member Org']);
        $orgPlatformRole = Organization::factory()->create(['name' => 'Platform Mis-scoped']);
        $orgSuspended = Organization::factory()->create(['status' => OrganizationStatus::Suspended]);
        $orgArchived = Organization::factory()->create(['status' => OrganizationStatus::Archived]);
        $orgDeleted = Organization::factory()->create();
        $orgDeleted->delete();

        $ownerRole = Role::query()->where('slug', OrganizationRole::OrganizationOwner->value)->firstOrFail();
        $hrRole = Role::query()->where('slug', OrganizationRole::HrAdmin->value)->firstOrFail();
        $platformRole = Role::query()->where('scope', Role::SCOPE_PLATFORM)->firstOrFail();

        OrganizationMembership::query()->create(['organization_id' => $orgActiveMultiRole->id, 'user_id' => $user->id, 'role_id' => $ownerRole->id, 'status' => OrganizationMembershipStatus::Active]);
        OrganizationMembership::query()->create(['organization_id' => $orgActiveMultiRole->id, 'user_id' => $user->id, 'role_id' => $hrRole->id, 'status' => OrganizationMembershipStatus::Active]);
        OrganizationMembership::query()->create(['organization_id' => $orgActiveSingle->id, 'user_id' => $user->id, 'role_id' => $ownerRole->id, 'status' => OrganizationMembershipStatus::Active]);

        OrganizationMembership::query()->create(['organization_id' => $orgInvited->id, 'user_id' => $user->id, 'role_id' => $ownerRole->id, 'status' => OrganizationMembershipStatus::Invited]);
        OrganizationMembership::query()->create(['organization_id' => $orgSuspendedMember->id, 'user_id' => $user->id, 'role_id' => $ownerRole->id, 'status' => OrganizationMembershipStatus::Suspended]);
        OrganizationMembership::query()->create(['organization_id' => $orgPlatformRole->id, 'user_id' => $user->id, 'role_id' => $platformRole->id, 'status' => OrganizationMembershipStatus::Active]);
        OrganizationMembership::query()->create(['organization_id' => $orgSuspended->id, 'user_id' => $user->id, 'role_id' => $ownerRole->id, 'status' => OrganizationMembershipStatus::Active]);
        OrganizationMembership::query()->create(['organization_id' => $orgArchived->id, 'user_id' => $user->id, 'role_id' => $ownerRole->id, 'status' => OrganizationMembershipStatus::Active]);
        OrganizationMembership::query()->create(['organization_id' => $orgDeleted->id, 'user_id' => $user->id, 'role_id' => $ownerRole->id, 'status' => OrganizationMembershipStatus::Active]);

        $expected = collect([$orgActiveMultiRole->id, $orgActiveSingle->id])->sort()->values()->all();
        $this->assertSame($expected, $user->activeOrganizations()->pluck('organizations.id')->sort()->values()->all());

        $idsWithContext = app(TenantContext::class)->runAs(
            $orgActiveSingle,
            fn (): array => $user->activeOrganizations()->pluck('organizations.id')->sort()->values()->all(),
        );
        $this->assertSame($expected, $idsWithContext);

        $membership = OrganizationMembership::query()
            ->where('organization_id', $orgInvited->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
        $this->assertSame(OrganizationMembershipStatus::Invited, $membership->status);
    }

    public function test_category_1_and_2_models_remain_discoverable_without_tenant_context(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->create(['platform_role' => PlatformRole::SuperAdmin]);
        $role = Role::query()->where('slug', OrganizationRole::OrganizationOwner->value)->firstOrFail();
        OrganizationMembership::query()->create([
            'organization_id' => $org->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => OrganizationMembershipStatus::Active,
        ]);
        SupportAccessSession::query()->create([
            'actor_user_id' => $user->id,
            'organization_id' => $org->id,
            'reason' => 'Control-plane discovery check.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'started_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);
        AuditLog::record('m21.test_event', $user, $org);

        app(TenantContext::class)->clear();

        $this->assertGreaterThanOrEqual(1, User::query()->count());
        $this->assertGreaterThanOrEqual(1, Organization::query()->count());
        $this->assertSame(15, Role::query()->count());
        $this->assertGreaterThanOrEqual(1, OrganizationMembership::query()->count());
        $this->assertGreaterThanOrEqual(1, SupportAccessSession::query()->count());
        $this->assertGreaterThanOrEqual(1, AuditLog::query()->count());
    }

    public function test_middleware_priority_establishes_tenant_context_before_substitute_bindings(): void
    {
        $priority = app(Kernel::class)->getMiddlewarePriority();

        $activeIdx = array_search(EnsureUserIsActive::class, $priority, true);
        $verifiedIdx = array_search(EnsureEmailIsVerified::class, $priority, true);
        $twoFactorIdx = array_search(EnsureTwoFactorEnforced::class, $priority, true);
        $orgAccessIdx = array_search(EnsureOrganizationAccess::class, $priority, true);
        $bindingsIdx = array_search(SubstituteBindings::class, $priority, true);

        $this->assertIsInt($activeIdx);
        $this->assertIsInt($verifiedIdx);
        $this->assertIsInt($twoFactorIdx);
        $this->assertIsInt($orgAccessIdx);
        $this->assertIsInt($bindingsIdx);
        $this->assertLessThan($verifiedIdx, $activeIdx);
        $this->assertLessThan($twoFactorIdx, $verifiedIdx);
        $this->assertLessThan($orgAccessIdx, $twoFactorIdx);
        $this->assertLessThan($bindingsIdx, $orgAccessIdx);
    }

    public function test_nested_tenant_route_binding_auth_isolation_and_exception_cleanup(): void
    {
        $orgA = Organization::factory()->create(['slug' => 'm21-org-a']);
        $orgB = Organization::factory()->create(['slug' => 'm21-org-b']);
        $memberBoth = User::factory()->create(['email_verified_at' => now()]);
        $memberOrgAOnly = User::factory()->create(['email_verified_at' => now()]);
        $role = Role::query()->where('slug', OrganizationRole::OrganizationOwner->value)->firstOrFail();

        OrganizationMembership::query()->create(['organization_id' => $orgA->id, 'user_id' => $memberBoth->id, 'role_id' => $role->id, 'status' => OrganizationMembershipStatus::Active]);
        OrganizationMembership::query()->create(['organization_id' => $orgB->id, 'user_id' => $memberBoth->id, 'role_id' => $role->id, 'status' => OrganizationMembershipStatus::Active]);
        OrganizationMembership::query()->create(['organization_id' => $orgA->id, 'user_id' => $memberOrgAOnly->id, 'role_id' => $role->id, 'status' => OrganizationMembershipStatus::Active]);

        $context = app(TenantContext::class);
        $itemA = $context->runAs($orgA, fn (): TenantItemStub => TenantItemStub::query()->create(['title' => 'Alpha Item']));
        $itemB = $context->runAs($orgB, fn (): TenantItemStub => TenantItemStub::query()->create(['title' => 'Beta Item']));

        Route::middleware(['web', 'auth', 'verified', 'two-factor.enforced', 'org.access'])
            ->prefix('__m21-test/organizations/{organization}')
            ->scopeBindings()
            ->group(function (): void {
                Route::get('/items/{item}', fn (Organization $organization, TenantItemStub $item) => response()->json([
                    'org_id' => $organization->id,
                    'context_org_id' => app(TenantContext::class)->requireId(),
                    'item_title' => $item->title,
                ]));
                Route::get('/boom', function (): void {
                    throw new RuntimeException('Simulated downstream failure');
                });
            });

        Route::bind('item', fn (string $value): TenantItemStub => TenantItemStub::query()->findOrFail((int) $value));

        // Unauthenticated request redirected to login before reaching tenant resolution.
        $this->get("/__m21-test/organizations/{$orgA->slug}/items/{$itemA->id}")
            ->assertRedirect('/login');
        $this->assertFalse(app(TenantContext::class)->hasContext());

        // Unauthorized member of Org A only is blocked from Org B nested URL with 403.
        $this->actingAs($memberOrgAOnly)
            ->get("/__m21-test/organizations/{$orgB->slug}/items/{$itemB->id}")
            ->assertForbidden();
        $this->assertFalse(app(TenantContext::class)->hasContext());

        // Authorized same-tenant nested binding succeeds because EnsureOrganizationAccess ran first.
        $this->actingAs($memberBoth)
            ->get("/__m21-test/organizations/{$orgA->slug}/items/{$itemA->id}")
            ->assertOk()
            ->assertJson([
                'org_id' => $orgA->id,
                'context_org_id' => $orgA->id,
                'item_title' => 'Alpha Item',
            ]);
        $this->assertFalse(app(TenantContext::class)->hasContext());

        // Cross-tenant nested item ID under Org A fails closed with 404.
        $this->actingAs($memberBoth)
            ->get("/__m21-test/organizations/{$orgA->slug}/items/{$itemB->id}")
            ->assertNotFound();
        $this->assertFalse(app(TenantContext::class)->hasContext());

        // Downstream exception clears TenantContext before subsequent request.
        $this->actingAs($memberBoth)
            ->get("/__m21-test/organizations/{$orgA->slug}/boom")
            ->assertStatus(500);
        $this->assertFalse(app(TenantContext::class)->hasContext());

        // Sequential request for Org B sees only Org B context and item.
        $this->actingAs($memberBoth)
            ->get("/__m21-test/organizations/{$orgB->slug}/items/{$itemB->id}")
            ->assertOk()
            ->assertJson([
                'org_id' => $orgB->id,
                'context_org_id' => $orgB->id,
                'item_title' => 'Beta Item',
            ]);
        $this->assertFalse(app(TenantContext::class)->hasContext());

        // Unknown slug returns 404 cleanly.
        $this->actingAs($memberBoth)
            ->get('/organizations/nonexistent-tenant-slug')
            ->assertNotFound();
    }
}

class TenantItemStub extends Model
{
    use BelongsToOrganization;

    protected $table = 'm21_tenant_items';

    protected $fillable = ['organization_id', 'title'];
}

class SoftTenantItemStub extends Model
{
    use BelongsToOrganization, SoftDeletes;

    protected $table = 'm21_soft_tenant_items';

    protected $fillable = ['organization_id', 'title'];
}

class TenantProbeService
{
    /** @var array<int, string> */
    public static array $recorded = [];

    public function record(string $entry): void
    {
        self::$recorded[] = $entry;
    }
}

class SampleSystemTenantJob extends SystemTenantJob
{
    public function __construct(
        int $organizationId,
        public readonly string $title,
    ) {
        parent::__construct($organizationId);
    }

    protected function handleInTenant(Organization $organization, TenantProbeService $probe): void
    {
        TenantItemStub::query()->create(['title' => $this->title]);
        $probe->record("system:{$organization->id}:{$this->title}");
    }
}

class SampleUserTenantJob extends TenantJob
{
    public function __construct(
        int $organizationId,
        int $actorUserId,
        public readonly string $title,
    ) {
        parent::__construct($organizationId, $actorUserId);
    }

    protected function handleInTenant(Organization $organization, TenantProbeService $probe): void
    {
        TenantItemStub::query()->create(['title' => $this->title]);
        $probe->record("user:{$organization->id}:{$this->title}");
    }
}

class ThrowingSystemTenantJob extends SystemTenantJob
{
    protected function handleInTenant(Organization $organization): void
    {
        throw new RuntimeException("Boom inside {$organization->id}");
    }
}

class MissingHandlerSystemJob extends SystemTenantJob {}
