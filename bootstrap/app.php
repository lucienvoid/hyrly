<?php

use App\Http\Middleware\EnsureOrganizationAccess;
use App\Http\Middleware\EnsurePlatformAccess;
use App\Http\Middleware\EnsureTwoFactorEnforced;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\NormalizeLoginIdentifier;
use App\Http\Middleware\PreventPrivilegedTwoFactorDisable;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(prepend: [
            NormalizeLoginIdentifier::class,
        ]);

        $middleware->web(append: [
            EnsureUserIsActive::class,
            PreventPrivilegedTwoFactorDisable::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'platform.access' => EnsurePlatformAccess::class,
            'two-factor.enforced' => EnsureTwoFactorEnforced::class,
            'org.access' => EnsureOrganizationAccess::class,
        ]);

        // Guarantee active-status, email verification, 2FA, and tenant context
        // resolution all execute BEFORE SubstituteBindings resolves nested tenant models.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureOrganizationAccess::class);
        $middleware->prependToPriorityList(EnsureOrganizationAccess::class, EnsureTwoFactorEnforced::class);
        $middleware->prependToPriorityList(EnsureTwoFactorEnforced::class, EnsureEmailIsVerified::class);
        $middleware->prependToPriorityList(EnsureEmailIsVerified::class, EnsureUserIsActive::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
