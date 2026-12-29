<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class PreventPrivilegedTwoFactorDisable
{
    /**
     * Maximum password confirmation age (seconds) for privileged 2FA and passkey mutations.
     */
    private const PRIVILEGED_CONFIRM_WINDOW_SECONDS = 900;

    /**
     * Protect the two-factor authentication and passkey management lifecycles:
     * - Prevent privileged platform accounts from disabling mandatory 2FA.
     * - Prevent silent replacement (`force=1` or re-enable) of confirmed 2FA credentials,
     *   locking the user row around POST /user/two-factor-authentication to avoid races.
     * - Require fresh password confirmation (<= 15 min) for privileged 2FA & passkey actions.
     * - Rate-limit passkey deletion attempts.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $path = strtolower(trim($request->path(), '/'));

        $twoFactorPaths = [
            'user/two-factor-authentication',
            'user/confirmed-two-factor-authentication',
            'user/two-factor-recovery-codes',
            'user/two-factor-secret-key',
            'user/two-factor-qr-code',
        ];

        $isPasskeyManagement = $path === 'user/passkeys'
            || str_starts_with($path, 'user/passkeys/');

        if (! in_array($path, $twoFactorPaths, true) && ! $isPasskeyManagement) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $isPrivileged = $user->requiresTwoFactorEnforcement();

        // Enforce shorter re-authentication window (15m) for privileged accounts.
        if ($isPrivileged && ! $this->hasRecentPasswordConfirmation($request)) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json([
                    'message' => 'Fresh password confirmation is required for privileged security operations.',
                ], 423);
            }

            return redirect()->route('password.confirm');
        }

        // Throttle passkey deletion attempts.
        if ($isPasskeyManagement && $request->isMethod('delete')) {
            $throttleKey = 'passkey-delete:'.$user->id.'|'.$request->ip();

            if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
                return response()->json([
                    'message' => 'Too many passkey deletion attempts. Please try again later.',
                ], 429);
            }

            RateLimiter::hit($throttleKey, 60);
        }

        // Block disabling mandatory 2FA for privileged platform accounts.
        if ($path === 'user/two-factor-authentication' && $request->isMethod('delete') && $isPrivileged) {
            AuditLog::record(
                action: 'security.two_factor_disable_blocked',
                actor: $user,
                subject: $user,
                request: $request,
            );

            return $this->deny(
                $request,
                'Two-factor authentication is mandatory for privileged platform accounts and cannot be disabled.',
            );
        }

        // Serialize 2FA enablement/replacement checks with a row lock to prevent concurrent races.
        if ($path === 'user/two-factor-authentication' && $request->isMethod('post')) {
            return DB::transaction(function () use ($request, $next, $user, $isPrivileged): Response {
                /** @var User $lockedUser */
                $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                if ($lockedUser->hasEnabledTwoFactorAuthentication() && ($isPrivileged || $request->boolean('force'))) {
                    AuditLog::record(
                        action: 'security.two_factor_replace_blocked',
                        actor: $lockedUser,
                        subject: $lockedUser,
                        metadata: [
                            'forced' => $request->boolean('force'),
                            'privileged' => $isPrivileged,
                        ],
                        request: $request,
                    );

                    return $this->deny(
                        $request,
                        $isPrivileged
                            ? 'Confirmed two-factor credentials for privileged accounts cannot be silently overwritten. Use the administrative recovery process.'
                            : 'Disable two-factor authentication before replacing confirmed credentials.',
                    );
                }

                return $next($request);
            });
        }

        return $next($request);
    }

    private function hasRecentPasswordConfirmation(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $confirmedAt = $request->session()->get('auth.password_confirmed_at');

        if (! is_int($confirmedAt) && ! is_float($confirmedAt)) {
            return false;
        }

        return (time() - (int) $confirmedAt) <= self::PRIVILEGED_CONFIRM_WINDOW_SECONDS;
    }

    private function deny(Request $request, string $message): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message], 403);
        }

        Inertia::flash('toast', [
            'type' => 'error',
            'message' => $message,
        ]);

        return redirect()->route('security.edit');
    }
}
