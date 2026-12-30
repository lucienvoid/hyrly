<?php

namespace App\Jobs\Concerns;

use App\Enums\OrganizationStatus;
use App\Models\Organization;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Container\Container;
use LogicException;
use RuntimeException;

/**
 * Internal execution trait backing TenantJob and SystemTenantJob.
 *
 * Reloads the organization at execution time, verifies it is active and not
 * soft-deleted, verifies continued membership for user-initiated jobs, and
 * restores the prior TenantContext (even on exception) via TenantContext::runAs().
 */
trait RunsInTenantContext
{
    /**
     * @template TReturn
     *
     * @param  callable(Organization): TReturn  $callback
     * @return TReturn
     */
    protected function executeInTenantContext(callable $callback): mixed
    {
        $organizationId = $this->tenantOrganizationId();
        $organization = Organization::query()->find($organizationId);

        if ($organization === null) {
            throw new RuntimeException("TenantAwareJob aborted: organization [{$organizationId}] was not found or is deleted.");
        }

        if ($organization->status !== OrganizationStatus::Active) {
            throw new RuntimeException(
                "TenantAwareJob aborted: organization [{$organization->slug}] is not active ({$organization->status->value}).",
            );
        }

        if (! $this->isSystemActor()) {
            $actorId = $this->tenantActorUserId();

            if ($actorId === null || $actorId <= 0) {
                throw new RuntimeException('TenantAwareJob aborted: user-initiated job is missing a valid actor user ID.');
            }

            $actor = User::query()->find($actorId);

            if ($actor === null || ! $actor->is_active || ! $actor->belongsToOrganization($organization)) {
                throw new RuntimeException(
                    "TenantAwareJob aborted: actor [{$actorId}] no longer has active access to organization [{$organization->slug}].",
                );
            }
        }

        return app(TenantContext::class)->runAs(
            $organization,
            fn () => $callback($organization),
        );
    }

    /**
     * Invoke the subclass's protected `handleInTenant` method through Laravel's
     * service container so dependency injection continues working transparently.
     */
    protected function dispatchTenantHandler(Organization $organization): void
    {
        if (! method_exists($this, 'handleInTenant')) {
            throw new LogicException(
                'Tenant job ['.static::class.'] must implement protected function handleInTenant(Organization $organization, ...): void.',
            );
        }

        // First-class callable preserves $this visibility while enabling container DI.
        Container::getInstance()->call(
            $this->handleInTenant(...),
            ['organization' => $organization],
        );
    }
}
