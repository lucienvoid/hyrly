<?php

namespace App\Jobs;

use App\Contracts\TenantAwareJob;
use App\Jobs\Concerns\RunsInTenantContext;
use App\Models\Organization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Enforceable base class for explicitly trusted internal system jobs inside a tenant.
 *
 * System identity is fixed at the class level (`final isSystemActor(): true`) rather than
 * accepted as a mutable boolean or caller-controlled constructor argument. Subclasses
 * implement `protected function handleInTenant(Organization $organization, ...): void`
 * with full Laravel container dependency injection.
 */
abstract class SystemTenantJob implements ShouldQueue, TenantAwareJob
{
    use Queueable, RunsInTenantContext;

    public function __construct(
        public readonly int $organizationId,
    ) {}

    final public function tenantOrganizationId(): int
    {
        return $this->organizationId;
    }

    final public function tenantActorUserId(): ?int
    {
        return null;
    }

    final public function isSystemActor(): bool
    {
        return true;
    }

    final public function handle(): void
    {
        $this->executeInTenantContext(function (Organization $organization): void {
            $this->dispatchTenantHandler($organization);
        });
    }
}
