<?php

namespace App\Http\Controllers\Settings;

use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Security\SessionRevocationService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile unless doing so removes the sole active Platform Super Admin.
     */
    public function destroy(ProfileDeleteRequest $request, SessionRevocationService $sessions): RedirectResponse
    {
        $user = $request->user();

        DB::transaction(function () use ($user, $request, $sessions): void {
            if ($user->platform_role === PlatformRole::SuperAdmin && $user->is_active) {
                $lockedSuperAdmins = User::query()
                    ->where('platform_role', PlatformRole::SuperAdmin)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->get(['id']);

                if ($lockedSuperAdmins->isEmpty() || count($lockedSuperAdmins->all()) <= 1) {
                    throw ValidationException::withMessages([
                        'password' => 'Cannot delete the sole active Platform Super Admin account.',
                    ]);
                }
            }

            AuditLog::record(
                action: 'user.deleted',
                actor: $user,
                subject: $user,
                metadata: [
                    'username' => $user->username,
                    'email' => $user->email,
                ],
                request: $request,
            );

            $sessions->revokeAllForUser($user);
            // Log out before deleting so SessionGuard::cycleRememberToken() cannot
            // re-insert the user model via save() after $user->delete().
            Auth::logout();
            $user->delete();
        });

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
