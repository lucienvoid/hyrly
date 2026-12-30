<?php

namespace App\Services;

use App\Enums\OrganizationStatus;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\SupportAccessSession;
use Illuminate\Support\Carbon;
use LogicException;
use Throwable;

/**
 * Scoped container service holding the currently authorized tenant context.
 *
 * Registered via `$app->scoped()` (never singleton) so Laravel flushes it
 * automatically across HTTP requests, Octane cycles, and queue worker jobs.
 *
 * No generic public tenant-scope bypass helper is exposed. Cross-tenant
 * operations must use explicit, narrow, audited privileged services.
 */
class TenantContext
{
    private ?Organization $organization = null;

    private ?SupportAccessSession $supportAccessSession = null;

    /**
     * Establish the current authorized organization context.
     *
     * Rejects unsaved, soft-deleted, and non-active organizations unless
     * explicitly paired with a valid, active, matching SupportAccessSession.
     */
    public function set(Organization $organization, ?SupportAccessSession $supportAccessSession = null): void
    {
        $this->assertValidOrganization($organization, $supportAccessSession);

        $verifiedSupportSession = $supportAccessSession !== null
            ? $this->resolveVerifiedSupportAccessSession($organization, $supportAccessSession)
            : null;

        $this->organization = $organization;
        $this->supportAccessSession = $verifiedSupportSession;
    }

    /**
     * Return the current organization, or null if no context is active.
     */
    public function current(): ?Organization
    {
        return $this->organization;
    }

    /**
     * Return the current organization or fail closed with LogicException.
     */
    public function require(): Organization
    {
        if ($this->organization === null) {
            throw new LogicException('No active tenant context has been established.');
        }

        return $this->organization;
    }

    /**
     * Return the current organization ID, or null if no context is active.
     */
    public function id(): ?int
    {
        return $this->organization?->id;
    }

    /**
     * Return the current organization ID or fail closed with LogicException.
     */
    public function requireId(): int
    {
        return $this->require()->id;
    }

    /**
     * Return the active support access session if context was established via support access.
     */
    public function supportAccessSession(): ?SupportAccessSession
    {
        return $this->supportAccessSession;
    }

    public function hasContext(): bool
    {
        return $this->organization !== null;
    }

    public function isSupportAccess(): bool
    {
        return $this->supportAccessSession !== null;
    }

    public function isReadOnlySupport(): bool
    {
        return $this->supportAccessSession !== null && $this->supportAccessSession->isReadOnly();
    }

    /**
     * Clear the current tenant context completely.
     */
    public function clear(): void
    {
        $this->organization = null;
        $this->supportAccessSession = null;
    }

    /**
     * Execute a callback within the given organization context and restore
     * the previous context (including nested execution) even if an exception is thrown.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function runAs(
        Organization $organization,
        callable $callback,
        ?SupportAccessSession $supportAccessSession = null,
    ): mixed {
        $previousOrganization = $this->organization;
        $previousSupportAccess = $this->supportAccessSession;

        $this->set($organization, $supportAccessSession);

        try {
            return $callback();
        } finally {
            $this->organization = $previousOrganization;
            $this->supportAccessSession = $previousSupportAccess;
        }
    }

    private function assertValidOrganization(Organization $organization, ?SupportAccessSession $supportAccessSession): void
    {
        if (! $organization->exists || $organization->id <= 0) {
            throw new LogicException('Cannot establish tenant context for an unpersisted organization.');
        }

        if ($organization->trashed()) {
            throw new LogicException('Cannot establish tenant context for a deleted organization.');
        }

        if ($supportAccessSession === null && $organization->status !== OrganizationStatus::Active) {
            throw new LogicException(
                "Cannot establish tenant context for non-active organization [{$organization->slug}] ({$organization->status->value}).",
            );
        }
    }

    /**
     * Validate a support access session and its persisted initiation evidence
     * without mutating the currently active TenantContext.
     */
    public function verifySupportAccessSession(Organization $organization, SupportAccessSession $session): SupportAccessSession
    {
        return $this->resolveVerifiedSupportAccessSession($organization, $session);
    }

    /**
     * Reload the support access session from PostgreSQL and verify:
     * 1. Persisted session exists and matches target organization.
     * 2. Session is active (neither expired nor revoked).
     * 3. Actor is an active Platform Super Admin with confirmed 2FA enrollment.
     * 4. Operation-specific 2FA verification evidence is present, fresh, and accepted.
     * 5. Matching immutable `support_access.initiated` audit record exists with consistent evidence.
     */
    private function resolveVerifiedSupportAccessSession(Organization $organization, SupportAccessSession $session): SupportAccessSession
    {
        if (! $session->exists || $session->id <= 0 || $session->organization_id !== $organization->id) {
            throw new LogicException('Support access session does not match the target organization.');
        }

        /** @var SupportAccessSession|null $persistedSession */
        $persistedSession = SupportAccessSession::query()
            ->with('actor')
            ->find($session->id);

        if ($persistedSession === null || $persistedSession->organization_id !== $organization->id) {
            throw new LogicException('Support access session is invalid or does not match the target organization.');
        }

        if (! $persistedSession->isActive()) {
            throw new LogicException('Support access session is expired or revoked.');
        }

        $actor = $persistedSession->actor;

        if ($actor === null || ! $actor->isPlatformSuperAdmin()) {
            throw new LogicException('Support access actor must be an active Platform Super Admin.');
        }

        if (! $actor->hasEnabledTwoFactorAuthentication()) {
            throw new LogicException('Support access actor lacks confirmed two-factor authentication.');
        }

        $verifiedAt = $persistedSession->two_factor_verified_at;
        $method = $persistedSession->verification_method;

        if ($verifiedAt === null || $method === null) {
            throw new LogicException('Support access session lacks operation-specific 2FA verification evidence.');
        }

        if (! in_array($method, SupportAccessSession::ACCEPTED_VERIFICATION_METHODS, true)) {
            throw new LogicException("Support access verification method [{$method}] is not accepted.");
        }

        if ($verifiedAt->isFuture()) {
            throw new LogicException('Support access verification timestamp cannot be in the future.');
        }

        if ($verifiedAt->greaterThan($persistedSession->started_at)) {
            throw new LogicException('Support access verification timestamp cannot be later than session start.');
        }

        $maxAgeSeconds = (int) config('hyrly.support_access.verification_max_age_seconds', 300);

        if ($verifiedAt->diffInSeconds($persistedSession->started_at, true) > $maxAgeSeconds) {
            throw new LogicException('Support access 2FA verification timestamp is outside the freshness window.');
        }

        /** @var AuditLog|null $audit */
        $audit = AuditLog::query()
            ->where('action', 'support_access.initiated')
            ->where('support_access_session_id', $persistedSession->id)
            ->where('actor_user_id', $actor->id)
            ->where('organization_id', $organization->id)
            ->first();

        if ($audit === null) {
            throw new LogicException('Support access session lacks matching immutable initiation audit evidence.');
        }

        $metadata = $audit->metadata ?? [];
        $auditMethod = $metadata['verification_method'] ?? null;
        $auditVerifiedAtRaw = $metadata['two_factor_verified_at'] ?? null;

        if ($auditMethod !== $method || ! is_string($auditVerifiedAtRaw)) {
            throw new LogicException('Support access initiation audit metadata is inconsistent with session verification method.');
        }

        try {
            $auditVerifiedAt = Carbon::parse($auditVerifiedAtRaw);
        } catch (Throwable) {
            throw new LogicException('Support access initiation audit verification timestamp is malformed.');
        }

        if (! $auditVerifiedAt->equalTo($verifiedAt)) {
            throw new LogicException('Support access initiation audit verification timestamp does not match the session.');
        }

        return $persistedSession;
    }
}
