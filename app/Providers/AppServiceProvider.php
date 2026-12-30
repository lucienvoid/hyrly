<?php

namespace App\Providers;

use App\Models\Organization;
use App\Models\User;
use App\Policies\OrganizationPolicy;
use App\Services\TenantContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurePasswordPolicy();
        $this->configureAuthorization();
    }

    /**
     * Enforce a centralized strong password policy across registration,
     * password updates, and password resets.
     */
    private function configurePasswordPolicy(): void
    {
        Password::defaults(function (): Password {
            $rule = Password::min(12)
                ->mixedCase()
                ->numbers()
                ->symbols();

            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });
    }

    /**
     * Configure platform-level gates and organization-scoped policies.
     */
    private function configureAuthorization(): void
    {
        Gate::policy(Organization::class, OrganizationPolicy::class);

        // Platform-level capabilities are strictly separated from organization memberships.
        Gate::define('platform.access', fn (User $user): bool => $user->hasPlatformAccess());
        Gate::define('platform.manage-organizations', fn (User $user): bool => $user->hasPlatformAccess());
        Gate::define('platform.manage-admins', fn (User $user): bool => $user->isPlatformSuperAdmin() && $user->is_active);
        Gate::define('platform.view-billing', fn (User $user): bool => $user->hasPlatformAccess());
        Gate::define('platform.manage-config', fn (User $user): bool => $user->isPlatformSuperAdmin() && $user->is_active);
        Gate::define('platform.view-health', fn (User $user): bool => $user->hasPlatformAccess());
        Gate::define('platform.initiate-support-access', fn (User $user): bool => $user->isPlatformSuperAdmin() && $user->is_active);
        Gate::define('platform.recovery', fn (User $user): bool => $user->isPlatformSuperAdmin() && $user->is_active);
    }
}
