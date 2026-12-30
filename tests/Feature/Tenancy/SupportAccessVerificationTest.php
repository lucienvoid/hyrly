<?php

namespace Tests\Feature\Tenancy;

use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\SupportAccessSession;
use App\Models\User;
use App\Services\Security\SupportAccessIssuer;
use App\Services\TenantContext;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SupportAccessVerificationTest extends TestCase
{
    use RefreshDatabase;

    private Google2FA $google2fa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->google2fa = new Google2FA;
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function createSuperAdminWithRealTotp(bool $active = true): array
    {
        $secret = $this->google2fa->generateSecretKey();
        $user = User::factory()->create([
            'platform_role' => PlatformRole::SuperAdmin,
            'is_active' => $active,
            'email_verified_at' => now(),
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-1'])),
            'two_factor_confirmed_at' => now(),
        ]);

        return [$user, $secret];
    }

    public function test_fresh_totp_controller_flow_issues_verified_session_without_logging_code_and_blocks_replay(): void
    {
        [$superAdmin, $secret] = $this->createSuperAdminWithRealTotp();
        $org = Organization::factory()->create();
        $otp = $this->google2fa->getCurrentOtp($secret);

        $this->actingAs($superAdmin)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $org->id,
                'reason' => 'Ticket #HYR-2044: Reviewing tenant configuration issue.',
                'duration_minutes' => 45,
                'totp_code' => $otp,
                // Attempt to inject caller-controlled verification timestamps/flags.
                'two_factor_verified_at' => now()->subDay()->toIso8601String(),
                'verification_method' => 'spoofed',
            ])
            ->assertRedirect(route('organizations.show', $org));

        $session = SupportAccessSession::query()->firstOrFail();
        $this->assertNotNull($session->two_factor_verified_at);
        $this->assertSame(SupportAccessSession::VERIFICATION_METHOD_TOTP, $session->verification_method);
        $this->assertTrue($session->two_factor_verified_at->equalTo($session->started_at));

        $audit = AuditLog::query()
            ->where('action', 'support_access.initiated')
            ->where('support_access_session_id', $session->id)
            ->firstOrFail();

        $this->assertSame('totp', $audit->metadata['verification_method']);
        $this->assertSame($session->two_factor_verified_at->toIso8601String(), $audit->metadata['two_factor_verified_at']);
        $this->assertStringNotContainsString($otp, json_encode($audit->metadata) ?: '');

        // Legitimate session establishes TenantContext via real HTTP flow.
        $this->actingAs($superAdmin)->get(route('organizations.show', $org))->assertOk();
        app(TenantContext::class)->runAs($org, function () use ($org, $session): void {
            $context = app(TenantContext::class);
            $this->assertSame($org->id, $context->requireId());
            $this->assertSame($session->id, $context->supportAccessSession()?->id);
        }, $session);

        // Replaying the exact same TOTP code within the same timestep must be rejected.
        $this->actingAs($superAdmin)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $org->id,
                'reason' => 'Replay attempt with previously accepted TOTP.',
                'duration_minutes' => 30,
                'totp_code' => $otp,
            ])
            ->assertSessionHasErrors('totp_code');

        $this->assertSame(1, SupportAccessSession::query()->count());
    }

    public function test_missing_or_invalid_totp_is_rejected_and_rate_limited(): void
    {
        [$superAdmin] = $this->createSuperAdminWithRealTotp();
        $org = Organization::factory()->create();

        // Missing TOTP fails validation even with confirmed 2FA enrollment.
        $this->actingAs($superAdmin)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $org->id,
                'reason' => 'Attempting initiation without fresh TOTP.',
                'duration_minutes' => 30,
            ])
            ->assertSessionHasErrors('totp_code');

        // Repeated wrong codes trigger per-actor rate limiter.
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($superAdmin)
                ->post(route('platform.support-access.store'), [
                    'organization_id' => $org->id,
                    'reason' => 'Attempting initiation with wrong TOTP code.',
                    'duration_minutes' => 30,
                    'totp_code' => '000000',
                ])
                ->assertSessionHasErrors('totp_code');
        }

        $response = $this->actingAs($superAdmin)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $org->id,
                'reason' => 'Attempting initiation after rate limit hit.',
                'duration_minutes' => 30,
                'totp_code' => '111111',
            ]);
        $response->assertSessionHasErrors('totp_code');
        $this->assertStringContainsString('Too many', session('errors')->first('totp_code'));
        $this->assertSame(0, SupportAccessSession::query()->count());
    }

    public function test_mass_assignment_cannot_set_verification_evidence(): void
    {
        [$superAdmin] = $this->createSuperAdminWithRealTotp();
        $org = Organization::factory()->create();

        $session = SupportAccessSession::query()->create([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Direct creation attempting mass assignment.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'two_factor_verified_at' => now(),
            'verification_method' => SupportAccessSession::VERIFICATION_METHOD_TOTP,
            'started_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->assertNull($session->fresh()->two_factor_verified_at);
        $this->assertNull($session->fresh()->verification_method);

        // Even a confirmed-2FA Super Admin cannot establish context using it.
        $this->assertNull($superAdmin->activeSupportAccessFor($org));
        $this->expectException(LogicException::class);
        app(TenantContext::class)->set($org, $session->fresh());
    }

    public function test_adversarial_verification_evidence_failures_are_all_rejected(): void
    {
        [$superAdmin, $secret] = $this->createSuperAdminWithRealTotp();
        $org = Organization::factory()->create();
        $context = app(TenantContext::class);

        // 1. Persisted verification timestamp & method, but NO support_access.initiated audit record.
        $noAudit = new SupportAccessSession;
        $noAudit->forceFill([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Direct DB row without initiation audit.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'two_factor_verified_at' => now()->startOfSecond(),
            'verification_method' => SupportAccessSession::VERIFICATION_METHOD_TOTP,
            'started_at' => now()->startOfSecond(),
            'expires_at' => now()->addMinutes(30),
        ])->save();

        // 2. Future verification timestamp (paired with matching audit).
        $futureTime = now()->addMinutes(10)->startOfSecond();
        $futureSession = new SupportAccessSession;
        $futureSession->forceFill([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Future verification timestamp bypass try.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'two_factor_verified_at' => $futureTime,
            'verification_method' => SupportAccessSession::VERIFICATION_METHOD_TOTP,
            'started_at' => $futureTime,
            'expires_at' => $futureTime->copy()->addMinutes(30),
        ])->save();
        AuditLog::record(
            action: 'support_access.initiated',
            actor: $superAdmin,
            organization: $org,
            supportAccessSession: $futureSession,
            subject: $org,
            metadata: [
                'verification_method' => 'totp',
                'two_factor_verified_at' => $futureTime->toIso8601String(),
            ],
        );

        // 3. Stale/expired verification timestamp (outside freshness window before started_at).
        $startedAt = now()->startOfSecond();
        $staleVerifiedAt = $startedAt->copy()->subMinutes(20);
        $staleSession = new SupportAccessSession;
        $staleSession->forceFill([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Stale verification timestamp outside window.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'two_factor_verified_at' => $staleVerifiedAt,
            'verification_method' => SupportAccessSession::VERIFICATION_METHOD_TOTP,
            'started_at' => $startedAt,
            'expires_at' => $startedAt->copy()->addMinutes(30),
        ])->save();
        AuditLog::record(
            action: 'support_access.initiated',
            actor: $superAdmin,
            organization: $org,
            supportAccessSession: $staleSession,
            subject: $org,
            metadata: [
                'verification_method' => 'totp',
                'two_factor_verified_at' => $staleVerifiedAt->toIso8601String(),
            ],
        );

        // 4. Mismatched audit timestamp vs session timestamp.
        $mismatchedAt = now()->startOfSecond();
        $mismatchSession = new SupportAccessSession;
        $mismatchSession->forceFill([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Mismatched audit verification metadata.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'two_factor_verified_at' => $mismatchedAt,
            'verification_method' => SupportAccessSession::VERIFICATION_METHOD_TOTP,
            'started_at' => $mismatchedAt,
            'expires_at' => $mismatchedAt->copy()->addMinutes(30),
        ])->save();
        AuditLog::record(
            action: 'support_access.initiated',
            actor: $superAdmin,
            organization: $org,
            supportAccessSession: $mismatchSession,
            subject: $org,
            metadata: [
                'verification_method' => 'totp',
                'two_factor_verified_at' => $mismatchedAt->copy()->subSeconds(5)->toIso8601String(),
            ],
        );

        // 5. Mismatched audit verification method.
        $methodAt = now()->startOfSecond();
        $methodMismatch = new SupportAccessSession;
        $methodMismatch->forceFill([
            'actor_user_id' => $superAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Mismatched audit verification method row.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'two_factor_verified_at' => $methodAt,
            'verification_method' => SupportAccessSession::VERIFICATION_METHOD_TOTP,
            'started_at' => $methodAt,
            'expires_at' => $methodAt->copy()->addMinutes(30),
        ])->save();
        AuditLog::record(
            action: 'support_access.initiated',
            actor: $superAdmin,
            organization: $org,
            supportAccessSession: $methodMismatch,
            subject: $org,
            metadata: [
                'verification_method' => 'password',
                'two_factor_verified_at' => $methodAt->toIso8601String(),
            ],
        );

        foreach ([$noAudit, $futureSession, $staleSession, $mismatchSession, $methodMismatch] as $badSession) {
            try {
                $context->set($org, $badSession);
                $this->fail("Expected LogicException for bad session [{$badSession->reason}]");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        // Verify valid session ceases to work once actor is deactivated or session revoked.
        $valid = app(SupportAccessIssuer::class)->issueWithTotp(
            actor: $superAdmin,
            organization: $org,
            reason: 'Legitimate session checked after deactivation.',
            durationMinutes: 30,
            mode: SupportAccessSession::MODE_READ_ONLY,
            totpCode: $this->google2fa->getCurrentOtp($secret),
        );

        $superAdmin->forceFill(['is_active' => false])->save();
        $this->assertNull($superAdmin->fresh()->activeSupportAccessFor($org));

        try {
            $context->set($org, $valid);
            $this->fail('Expected LogicException after Super Admin deactivation');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $superAdmin->forceFill(['is_active' => true])->save();
        $valid->forceFill(['ended_at' => now(), 'ended_by_user_id' => $superAdmin->id])->save();

        $this->expectException(LogicException::class);
        $context->set($org, $valid);
    }

    public function test_platform_admin_and_inactive_super_admin_cannot_initiate_or_use_support_access(): void
    {
        $secretPa = $this->google2fa->generateSecretKey();
        $platformAdmin = User::factory()->platformAdmin()->create([
            'two_factor_secret' => encrypt($secretPa),
            'two_factor_confirmed_at' => now(),
        ]);
        [$inactiveSuperAdmin, $secretInactive] = $this->createSuperAdminWithRealTotp(active: false);
        $org = Organization::factory()->create();
        $issuer = app(SupportAccessIssuer::class);

        try {
            $issuer->issueWithTotp($platformAdmin, $org, 'Platform admin attempt.', 30, 'read_only', $this->google2fa->getCurrentOtp($secretPa));
            $this->fail('Expected AuthorizationException for platform_admin');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->actingAs($platformAdmin)
            ->post(route('platform.support-access.store'), [
                'organization_id' => $org->id,
                'reason' => 'Platform admin controller bypass attempt.',
                'duration_minutes' => 30,
                'totp_code' => $this->google2fa->getCurrentOtp($secretPa),
            ])
            ->assertForbidden();

        // Even a forged persisted session owned by platform_admin must fail TenantContext.
        $paSession = new SupportAccessSession;
        $now = now()->startOfSecond();
        $paSession->forceFill([
            'actor_user_id' => $platformAdmin->id,
            'organization_id' => $org->id,
            'reason' => 'Forged platform_admin support session.',
            'mode' => SupportAccessSession::MODE_READ_ONLY,
            'two_factor_verified_at' => $now,
            'verification_method' => SupportAccessSession::VERIFICATION_METHOD_TOTP,
            'started_at' => $now,
            'expires_at' => $now->copy()->addMinutes(30),
        ])->save();
        AuditLog::record(
            action: 'support_access.initiated',
            actor: $platformAdmin,
            organization: $org,
            supportAccessSession: $paSession,
            subject: $org,
            metadata: [
                'verification_method' => 'totp',
                'two_factor_verified_at' => $now->toIso8601String(),
            ],
        );

        $this->assertNull($platformAdmin->activeSupportAccessFor($org));

        try {
            app(TenantContext::class)->set($org, $paSession);
            $this->fail('Expected LogicException for platform_admin support session');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $issuer->issueWithTotp($inactiveSuperAdmin, $org, 'Inactive superadmin attempt.', 30, 'read_only', $this->google2fa->getCurrentOtp($secretInactive));
            $this->fail('Expected AuthorizationException for inactive super admin');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_postgresql_check_constraints_enforce_verification_evidence_integrity(): void
    {
        [$superAdmin] = $this->createSuperAdminWithRealTotp();
        $org = Organization::factory()->create();
        $startedAt = now()->startOfSecond();

        $invalidRows = [
            // Invalid method.
            [
                'two_factor_verified_at' => $startedAt,
                'verification_method' => 'password',
                'started_at' => $startedAt,
            ],
            // Timestamp without method.
            [
                'two_factor_verified_at' => $startedAt,
                'verification_method' => null,
                'started_at' => $startedAt,
            ],
            // Method without timestamp.
            [
                'two_factor_verified_at' => null,
                'verification_method' => 'totp',
                'started_at' => $startedAt,
            ],
            // Verification timestamp after started_at.
            [
                'two_factor_verified_at' => $startedAt->copy()->addMinute(),
                'verification_method' => 'totp',
                'started_at' => $startedAt,
            ],
        ];

        foreach ($invalidRows as $overrides) {
            try {
                DB::transaction(fn () => DB::table('support_access_sessions')->insert(array_merge([
                    'uuid' => (string) Str::uuid(),
                    'actor_user_id' => $superAdmin->id,
                    'organization_id' => $org->id,
                    'reason' => 'DB CHECK constraint test row.',
                    'mode' => 'read_only',
                    'expires_at' => $startedAt->copy()->addMinutes(30),
                    'created_at' => $startedAt,
                    'updated_at' => $startedAt,
                ], $overrides)));
                $this->fail('Expected PostgreSQL CHECK constraint violation');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
