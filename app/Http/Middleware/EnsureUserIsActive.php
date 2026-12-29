<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Security\SessionRevocationService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function __construct(
        private readonly SessionRevocationService $sessions,
    ) {}

    /**
     * Centralized active-account gate for all authenticated web routes.
     * Immediately evicts deactivated users holding stale sessions.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->is_active) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $this->sessions->revokeAllForUser($user);

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => 'This account has been deactivated.',
            ], 403);
        }

        return redirect()
            ->route('login')
            ->withErrors([
                'identifier' => 'This account has been deactivated.',
            ]);
    }
}
