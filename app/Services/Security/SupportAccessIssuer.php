<?php

namespace App\Services\Security;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\SupportAccessSession;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

/**
 * Narrowly scoped authorization-aware service for issuing support access sessions.
 *
 * Requires an active Platform Super Admin with confirmed 2FA enrollment AND fresh
 * operation-specific TOTP verification against Fortify's TwoFactorAuthenticationProvider
 * (including anti-replay timestep protection). Never accepts pre-verified booleans,
 * caller-supplied timestamps, or logs/persists submitted TOTP codes.
 */
class SupportAccessIssuer
{
    public function __construct(
        private readonly TwoFactorAuthenticationProvider $twoFactorProvider,
    ) {}

    /**
     * Verify a fresh TOTP code server-side and atomically issue an audited
     * support access session with persisted operation-level verification evidence.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function issueWithTotp(
        User $actor,
        Organization $organization,
        string $reason,
        int $durationMinutes,
        string $mode,
        string $totpCode,
        ?Request $request = null,
    ): SupportAccessSession {
        if (! $actor->isPlatformSuperAdmin()) {
            throw new AuthorizationException('Only active Platform Super Admins may initiate support access.');
        }

        if (! $actor->hasEnabledTwoFactorAuthentication() || ! is_string($actor->two_factor_secret)) {
            throw new AuthorizationException('Confirmed two-factor authentication is required to initiate support access.');
        }

        if (! $organization->exists || $organization->trashed()) {
            throw new InvalidArgumentException('Support access requires an existing, non-deleted organization.');
        }

        $minMinutes = (int) config('hyrly.support_access.min_minutes', 15);
        $maxMinutes = (int) config('hyrly.support_access.max_minutes', 240);

        if ($durationMinutes < $minMinutes || $durationMinutes > $maxMinutes) {
            throw ValidationException::withMessages([
                'duration_minutes' => "Duration must be between {$minMinutes} and {$maxMinutes} minutes.",
            ]);
        }

        $trimmedReason = trim($reason);

        if (mb_strlen($trimmedReason) < 10 || mb_strlen($trimmedReason) > 500) {
            throw ValidationException::withMessages([
                'reason' => 'A justification between 10 and 500 characters is required.',
            ]);
        }

        if (! in_array($mode, [SupportAccessSession::MODE_READ_ONLY, SupportAccessSession::MODE_READ_WRITE], true)) {
            throw ValidationException::withMessages([
                'mode' => 'Invalid support access mode.',
            ]);
        }

        $this->verifyFreshTotp($actor, $totpCode);

        return DB::transaction(function () use ($actor, $organization, $trimmedReason, $durationMinutes, $mode, $request): SupportAccessSession {
            $verifiedAt = now()->startOfSecond();
            $expiresAt = $verifiedAt->copy()->addMinutes($durationMinutes);

            $session = new SupportAccessSession;
            $session->fill([
                'actor_user_id' => $actor->id,
                'organization_id' => $organization->id,
                'reason' => $trimmedReason,
                'mode' => $mode,
                'started_at' => $verifiedAt,
                'expires_at' => $expiresAt,
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent(),
            ]);

            // Verification evidence is never mass-assignable; persisted exclusively here after live TOTP check.
            $session->forceFill([
                'two_factor_verified_at' => $verifiedAt,
                'verification_method' => SupportAccessSession::VERIFICATION_METHOD_TOTP,
            ])->save();

            AuditLog::record(
                action: 'support_access.initiated',
                actor: $actor,
                organization: $organization,
                supportAccessSession: $session,
                subject: $organization,
                metadata: [
                    'reason' => $session->reason,
                    'mode' => $mode,
                    'duration_minutes' => $durationMinutes,
                    'expires_at' => $expiresAt->toIso8601String(),
                    'verification_method' => SupportAccessSession::VERIFICATION_METHOD_TOTP,
                    'two_factor_verified_at' => $verifiedAt->toIso8601String(),
                ],
                request: $request,
            );

            return $session;
        });
    }

    /**
     * @throws ValidationException
     */
    private function verifyFreshTotp(User $actor, string $totpCode): void
    {
        $rateKey = "support-access-totp:{$actor->id}";
        $maxAttempts = (int) config('hyrly.support_access.totp_max_attempts', 5);
        $decaySeconds = (int) config('hyrly.support_access.totp_decay_seconds', 60);

        if (RateLimiter::tooManyAttempts($rateKey, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($rateKey);

            throw ValidationException::withMessages([
                'totp_code' => "Too many invalid authenticator attempts. Try again in {$seconds} seconds.",
            ]);
        }

        $normalizedCode = preg_replace('/\s+/', '', $totpCode) ?? '';

        if (preg_match('/^\d{6}$/', $normalizedCode) !== 1) {
            RateLimiter::hit($rateKey, $decaySeconds);

            throw ValidationException::withMessages([
                'totp_code' => 'Enter a valid 6-digit authenticator code.',
            ]);
        }

        try {
            $secret = (string) Fortify::currentEncrypter()->decrypt((string) $actor->two_factor_secret);
        } catch (DecryptException) {
            RateLimiter::hit($rateKey, $decaySeconds);

            throw ValidationException::withMessages([
                'totp_code' => 'Unable to verify authenticator configuration.',
            ]);
        }

        if ($secret === '' || ! $this->twoFactorProvider->verify($secret, $normalizedCode)) {
            RateLimiter::hit($rateKey, $decaySeconds);

            throw ValidationException::withMessages([
                'totp_code' => 'The provided authenticator code is invalid or was already used.',
            ]);
        }

        RateLimiter::clear($rateKey);
    }
}
