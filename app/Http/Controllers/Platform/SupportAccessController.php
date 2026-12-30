<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\SupportAccessSession;
use App\Services\Security\SupportAccessIssuer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class SupportAccessController extends Controller
{
    public function __construct(
        private readonly SupportAccessIssuer $supportAccessIssuer,
    ) {}

    /**
     * Explicitly initiate a time-limited, audited support access session
     * requiring fresh operation-specific TOTP verification.
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('platform.initiate-support-access');

        $minMinutes = (int) config('hyrly.support_access.min_minutes', 15);
        $maxMinutes = (int) config('hyrly.support_access.max_minutes', 240);

        $validated = $request->validate([
            'organization_id' => [
                'required',
                'integer',
                Rule::exists('organizations', 'id')->whereNull('deleted_at'),
            ],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'duration_minutes' => ['required', 'integer', "min:{$minMinutes}", "max:{$maxMinutes}"],
            'mode' => ['sometimes', 'string', Rule::in([
                SupportAccessSession::MODE_READ_ONLY,
                SupportAccessSession::MODE_READ_WRITE,
            ])],
            'totp_code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $actor = $request->user();
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($validated['organization_id']);
        $mode = (string) ($validated['mode'] ?? SupportAccessSession::MODE_READ_ONLY);

        $this->supportAccessIssuer->issueWithTotp(
            actor: $actor,
            organization: $organization,
            reason: (string) $validated['reason'],
            durationMinutes: (int) $validated['duration_minutes'],
            mode: $mode,
            totpCode: (string) $validated['totp_code'],
            request: $request,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Support access initiated for {$organization->name}.",
        ]);

        return to_route('organizations.show', $organization);
    }

    /**
     * Immediately revoke an active support access session.
     * Any active Platform Super Admin may revoke any session for emergency response;
     * both the initiating actor and revoking actor are recorded in audit logs.
     */
    public function destroy(Request $request, SupportAccessSession $supportAccessSession): RedirectResponse
    {
        Gate::authorize('platform.initiate-support-access');

        $actor = $request->user();

        if ($supportAccessSession->ended_at === null) {
            DB::transaction(function () use ($supportAccessSession, $actor, $request): void {
                $supportAccessSession->forceFill([
                    'ended_at' => now(),
                    'ended_by_user_id' => $actor->id,
                ])->save();

                AuditLog::record(
                    action: 'support_access.revoked',
                    actor: $actor,
                    organization: $supportAccessSession->organization,
                    supportAccessSession: $supportAccessSession,
                    subject: $supportAccessSession,
                    metadata: [
                        'revoked_by' => $actor->username,
                        'initiated_by_user_id' => $supportAccessSession->actor_user_id,
                        'is_self_revocation' => $supportAccessSession->actor_user_id === $actor->id,
                    ],
                    request: $request,
                );
            });
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Support access session revoked.',
        ]);

        return to_route('platform.overview');
    }
}
