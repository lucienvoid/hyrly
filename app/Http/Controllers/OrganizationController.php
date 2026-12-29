<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\SupportAccessSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    /**
     * Display the tenant-scoped organization overview.
     */
    public function show(Request $request, Organization $organization): Response
    {
        Gate::authorize('view', $organization);

        $user = $request->user();
        $supportSession = $request->attributes->get('support_access_session');

        $memberships = $user->organizationMemberships()
            ->with('role:id,slug,name')
            ->where('organization_id', $organization->id)
            ->where('status', 'active')
            ->get()
            ->map(fn ($membership): array => [
                'role_slug' => $membership->role?->slug,
                'role_name' => $membership->role?->name,
            ]);

        return Inertia::render('organizations/show', [
            'organization' => [
                'name' => $organization->name,
                'slug' => $organization->slug,
                'status' => $organization->status->value,
            ],
            'roles' => $memberships,
            'supportAccess' => $supportSession instanceof SupportAccessSession ? [
                'uuid' => $supportSession->uuid,
                'reason' => $supportSession->reason,
                'mode' => $supportSession->mode,
                'expires_at' => $supportSession->expires_at->toIso8601String(),
            ] : null,
        ]);
    }
}
