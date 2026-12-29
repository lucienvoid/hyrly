<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsureTwoFactorEnforced
{
    /**
     * Enforce confirmed two-factor authentication for privileged platform accounts.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->requiresTwoFactorEnforcement()) {
            return $next($request);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => 'Two-factor authentication must be enabled and confirmed before accessing platform resources.',
            ], 403);
        }

        Inertia::flash('toast', [
            'type' => 'warning',
            'message' => 'Enable and confirm two-factor authentication to access platform controls.',
        ]);

        return redirect()->route('security.edit');
    }
}
