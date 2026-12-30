<?php

namespace App\Http\Middleware;

use App\Enums\OrganizationStatus;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOrganizationAccess
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * Enforce tenant-scoped access via active membership (for active organizations)
     * or an explicit, unexpired, unrevoked, 2FA-verified support access session.
     *
     * Runs before SubstituteBindings via middleware priority so TenantContext is
     * established before any nested tenant-owned route-model binding executes.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $routeOrganization = $request->route('organization');

        if (! $user || ! $user->is_active) {
            abort(403, 'Organization access denied.');
        }

        // Control-plane lookup runs before SubstituteBindings when route parameter is still a slug string.
        $organization = $routeOrganization instanceof Organization
            ? $routeOrganization
            : (is_string($routeOrganization)
                ? Organization::query()->where('slug', $routeOrganization)->first()
                : null);

        if ($organization === null) {
            abort(404);
        }

        $request->route()?->setParameter('organization', $organization);

        if ($user->belongsToOrganization($organization)) {
            if ($organization->status !== OrganizationStatus::Active) {
                abort(403, 'This organization is currently unavailable.');
            }

            $request->attributes->set('current_organization', $organization);
            $request->attributes->set('support_access_session', null);

            return $this->tenantContext->runAs(
                $organization,
                fn (): Response => $next($request),
            );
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

            return $this->tenantContext->runAs(
                $organization,
                fn (): Response => $next($request),
                $supportSession,
            );
        }

        abort(403, 'You do not have access to this organization.');
    }
}
