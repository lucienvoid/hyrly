<?php

namespace App\Jobs;

use App\Contracts\TenantAwareJob;
use App\Jobs\Concerns\RunsInTenantContext;
use App\Models\Organization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Enforceable base class for user-initiated queued jobs operating inside a tenant.
 *
 * Subclasses implement `protected function handleInTenant(Organization $organization, ...): void`
 * (with full Laravel container dependency injection). `handle()` is final so concrete jobs
 * cannot forget to establish TenantContext, revalidate organization status and continued
 * actor membership, or restore the prior context on completion or exception.
 */
abstract class TenantJob implements ShouldQueue, TenantAwareJob
{
    use Queueable, RunsInTenantContext;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $actorUserId,
    ) {}

    final public function tenantOrganizationId(): int
    {
        return $this->organizationId;
    }

    final public function tenantActorUserId(): int
    {
        return $this->actorUserId;
    }

    final public function isSystemActor(): bool
    {
        return false;
    }

    final public function handle(): void
    {
        $this->executeInTenantContext(function (Organization $organization): void {
            $this->dispatchTenantHandler($organization);
        });
    }
}
