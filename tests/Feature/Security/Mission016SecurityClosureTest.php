<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Passkeys\Passkey;
use Tests\TestCase;

class Mission016SecurityClosureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function test_recovery_code_is_consumed_and_cannot_be_replayed(): void
    {
        $originalCodes = ['RECOVERY-11111', 'RECOVERY-22222'];
        $user = User::factory()->platformSuperAdmin()->create([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => encrypt(json_encode($originalCodes)),
            'two_factor_confirmed_at' => now(),
        ]);

        // Step 1: Primary credentials redirect to 2FA challenge
        $this->post(route('login.store'), [
            'identifier' => $user->username,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));

        $this->assertGuest();

        // Step 2: Valid recovery code authenticates and consumes that code
        $this->post(route('two-factor.login.store'), [
            'recovery_code' => 'RECOVERY-11111',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);

        $remainingCodes = json_decode(decrypt($user->refresh()->two_factor_recovery_codes), true);
        $this->assertNotContains('RECOVERY-11111', $remainingCodes);
        $this->assertContains('RECOVERY-22222', $remainingCodes);

        // Step 3: Logout and attempt replay of consumed recovery code
        $this->post(route('logout'));
        $this->assertGuest();

        $this->post(route('login.store'), [
            'identifier' => $user->username,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));

        $this->post(route('two-factor.login.store'), [
            'recovery_code' => 'RECOVERY-11111',
        ])->assertSessionHasErrors('recovery_code');

        $this->assertGuest();
    }

    public function test_passkey_deletion_requires_fresh_confirmation_and_is_rate_limited_for_privileged_users(): void
    {
        $owner = User::factory()->platformSuperAdmin()->withTwoFactor()->create();
        $passkey = new Passkey;
        $passkey->forceFill([
            'user_id' => $owner->id,
            'name' => 'Owner YubiKey',
            'credential_id' => 'cred-'.Str::random(16),
            'credential' => ['id' => 'test'],
        ])->save();

        // Stale password confirmation (> 15 min) rejected
        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time() - 1200])
            ->deleteJson("/user/passkeys/{$passkey->id}")
            ->assertStatus(423);

        $this->assertDatabaseHas('passkeys', ['id' => $passkey->id]);

        // Rate limit enforced after 5 real passkey deletion attempts per minute
        for ($i = 0; $i < 5; $i++) {
            $tempPasskey = new Passkey;
            $tempPasskey->forceFill([
                'user_id' => $owner->id,
                'name' => "Temp Key {$i}",
                'credential_id' => 'cred-'.Str::random(16),
                'credential' => ['id' => 'test'],
            ])->save();

            $this->actingAs($owner)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->deleteJson("/user/passkeys/{$tempPasskey->id}");
        }

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->deleteJson("/user/passkeys/{$passkey->id}")
            ->assertTooManyRequests();

        $this->assertDatabaseHas('passkeys', ['id' => $passkey->id]);
    }

    public function test_security_gate_command_fails_when_runtime_password_missing(): void
    {
        $previous = getenv('DB_RUNTIME_PASSWORD');
        putenv('DB_RUNTIME_PASSWORD');

        try {
            $exitCode = Artisan::call('hyrly:verify-db-security');
            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('refuses to skip', Artisan::output());
        } finally {
            if ($previous !== false) {
                putenv("DB_RUNTIME_PASSWORD={$previous}");
            }
        }
    }
}
