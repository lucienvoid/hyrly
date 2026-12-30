<?php

namespace App\Contracts;

/**
 * Minimal contract for queued jobs that operate inside a single tenant boundary.
 *
 * Implementations must carry an explicit scalar organization ID in their payload
 * rather than serializing TenantContext or trusting frontend-supplied IDs.
 */
interface TenantAwareJob
{
    /**
     * The explicit organization primary key this job executes under.
     */
    public function tenantOrganizationId(): int;

    /**
     * The initiating user ID for user-triggered jobs, or null for trusted system jobs.
     */
    public function tenantActorUserId(): ?int;

    /**
     * Explicitly marks trusted internal jobs executed without a user actor.
     */
    public function isSystemActor(): bool;
}
