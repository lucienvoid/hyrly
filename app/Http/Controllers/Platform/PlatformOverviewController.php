<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\SupportAccessSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class PlatformOverviewController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $dbConnected = false;

        try {
            DB::select('SELECT 1');
            $dbConnected = true;
        } catch (\Throwable) {
            $dbConnected = false;
        }

        $organizations = Organization::query()
            ->select(['id', 'uuid', 'name', 'slug', 'status', 'created_at'])
            ->latest()
            ->limit(25)
            ->get()
            ->map(fn (Organization $org): array => [
                'id' => $org->id,
                'name' => $org->name,
                'slug' => $org->slug,
                'status' => $org->status->value,
                'created_at' => $org->created_at?->toIso8601String(),
            ]);

        $activeSupportSessions = SupportAccessSession::query()
            ->active()
            ->with(['actor:id,name,username', 'organization:id,name,slug'])
            ->latest('started_at')
            ->get()
            ->map(fn (SupportAccessSession $session): array => [
                'uuid' => $session->uuid,
                'reason' => $session->reason,
                'mode' => $session->mode,
                'actor' => $session->actor ? [
                    'name' => $session->actor->name,
                    'username' => $session->actor->username,
                ] : null,
                'organization' => $session->organization ? [
                    'name' => $session->organization->name,
                    'slug' => $session->organization->slug,
                ] : null,
                'started_at' => $session->started_at->toIso8601String(),
                'expires_at' => $session->expires_at->toIso8601String(),
            ]);

        $recentAuditLogs = AuditLog::query()
            ->with(['actor:id,username', 'organization:id,name,slug'])
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->map(fn (AuditLog $log): array => [
                'id' => $log->id,
                'action' => $log->action,
                'actor_username' => $log->actor?->username,
                'organization_name' => $log->organization?->name,
                'created_at' => $log->created_at->toIso8601String(),
            ]);

        $user = $request->user();

        return Inertia::render('platform/overview', [
            'stats' => [
                'organizations_count' => Organization::query()->count(),
                'users_count' => User::query()->count(),
                'platform_admins_count' => User::query()->whereNotNull('platform_role')->count(),
                'active_support_sessions_count' => $activeSupportSessions->count(),
            ],
            'health' => [
                'database_connected' => $dbConnected,
                'queue_driver' => (string) config('queue.default'),
                'environment' => (string) config('app.env'),
            ],
            'supportAccessBounds' => [
                'default_minutes' => (int) config('hyrly.support_access.default_minutes', 60),
                'min_minutes' => (int) config('hyrly.support_access.min_minutes', 15),
                'max_minutes' => (int) config('hyrly.support_access.max_minutes', 240),
            ],
            'canInitiateSupportAccess' => $user?->can('platform.initiate-support-access') ?? false,
            'organizations' => $organizations,
            'activeSupportSessions' => $activeSupportSessions,
            'recentAuditLogs' => $recentAuditLogs,
        ]);
    }
}
