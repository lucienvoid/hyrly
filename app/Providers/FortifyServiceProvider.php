<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Auth\IdentifierLoginRateLimiter;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginRateLimiter::class, IdentifierLoginRateLimiter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureAuthentication();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configureEvents();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Authenticate using a single normalized identifier accepting username or email,
     * and ensure passkey logins respect active-account enforcement.
     */
    private function configureAuthentication(): void
    {
        Passkeys::authorizeLoginUsing(function (Request $request, PasskeyUser $user): bool {
            return $user instanceof User && $user->is_active;
        });

        // Runs inside VerifyPasskey's DB transaction: throwing rolls back last_used_at
        // and signature counter updates so rejected disabled users leave no misleading usage record.
        Event::listen(PasskeyVerified::class, function (PasskeyVerified $event): void {
            if (! ($event->user instanceof User && $event->user->is_active)) {
                throw InvalidPasskeyException::make(__('Unable to sign in with this account.'));
            }
        });

        Fortify::authenticateUsing(function (Request $request): ?User {
            $rawIdentifier = $request->input(Fortify::username());
            $rawPassword = $request->input('password');

            if (! is_string($rawIdentifier) || ! is_string($rawPassword) || $rawPassword === '') {
                return null;
            }

            $identifier = Str::lower(trim($rawIdentifier));

            if ($identifier === '') {
                return null;
            }

            $user = IdentifierLoginRateLimiter::findUserByIdentifier($identifier);

            if (! $user || ! $user->is_active || ! Hash::check($rawPassword, $user->password)) {
                return null;
            }

            if (Hash::needsRehash($user->password)) {
                $user->forceFill(['password' => Hash::make($rawPassword)])->saveQuietly();
            }

            return $user;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'canRegister' => Features::enabled(Features::registration()),
            'canPasskeys' => Features::enabled(Features::passkeys()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by(IdentifierLoginRateLimiter::keyForRequest($request));
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }

    /**
     * Record last login timestamp after authentication succeeds (including 2FA)
     * and audit security-sensitive two-factor lifecycle transitions (without secrets).
     */
    private function configureEvents(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            }
        });

        Event::listen(TwoFactorAuthenticationEnabled::class, function (TwoFactorAuthenticationEnabled $event): void {
            AuditLog::record(action: 'security.two_factor_enabled', actor: $event->user, subject: $event->user, request: request());
        });

        Event::listen(TwoFactorAuthenticationConfirmed::class, function (TwoFactorAuthenticationConfirmed $event): void {
            AuditLog::record(action: 'security.two_factor_confirmed', actor: $event->user, subject: $event->user, request: request());
        });

        Event::listen(TwoFactorAuthenticationDisabled::class, function (TwoFactorAuthenticationDisabled $event): void {
            AuditLog::record(action: 'security.two_factor_disabled', actor: $event->user, subject: $event->user, request: request());
        });

        Event::listen(RecoveryCodesGenerated::class, function (RecoveryCodesGenerated $event): void {
            AuditLog::record(action: 'security.two_factor_recovery_codes_regenerated', actor: $event->user, subject: $event->user, request: request());
        });
    }
}
