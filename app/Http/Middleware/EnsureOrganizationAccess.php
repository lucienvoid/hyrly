<?php

namespace App\Http\Middleware;

use App\Enums\OrganizationStatus;
use App\Models\AuditLog;
use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOrganizationAccess
{
    /**
     * Enforce tenant-scoped access via active membership (for active organizations)
     * or an explicit, unexpired, unrevoked support access session for the exact target organization.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $organization = $request->route('organization');

        if (! $user || ! $user->is_active || ! $organization instanceof Organization) {
            abort(403, 'Organization access denied.');
        }

        if ($user->belongsToOrganization($organization)) {
            if ($organization->status !== OrganizationStatus::Active) {
                abort(403, 'This organization is currently unavailable.');
            }

            $request->attributes->set('current_organization', $organization);
            $request->attributes->set('support_access_session', null);

            return $next($request);
        }

        $supportSession = $user->activeSupportAccessFor($organization);

        if ($supportSession !== null) {
            if ($supportSession->isReadOnly() && ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                AuditLog::record(
                    action: 'support_access.write_denied',
                    actor: $user,
                    organization: $organization,
                    supportAccessSession: $supportSession,
                    subject: $organization,
                    metadata: [
                        'path' => $request->path(),
                        'method' => $request->method(),
                        'mode' => $supportSession->mode,
                    ],
                    request: $request,
                );

                abort(403, 'Support access session is read-only.');
            }

            $request->attributes->set('current_organization', $organization);
            $request->attributes->set('support_access_session', $supportSession);

            AuditLog::record(
                action: 'support_access.used',
                actor: $user,
                organization: $organization,
                supportAccessSession: $supportSession,
                subject: $organization,
                metadata: [
                    'path' => $request->path(),
                    'method' => $request->method(),
                    'mode' => $supportSession->mode,
                ],
                request: $request,
            );

            return $next($request);
        }

        abort(403, 'You do not have access to this organization.');
    }
}
