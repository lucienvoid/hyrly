<?php

namespace App\Models\Concerns;

use App\Models\Organization;
use App\Models\Scopes\OrganizationScope;
use App\Services\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Marks a Category 3 tenant-owned business model as strictly scoped to TenantContext.
 *
 * Do NOT apply this trait to Category 1 global identity models (User, Passkey)
 * or Category 2 platform/control-plane models (Organization, Role,
 * OrganizationMembership, SupportAccessSession, AuditLog).
 *
 * Deliberately exposes no generic public tenant-scope bypass helper.
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope(new OrganizationScope);

        static::creating(function (Model $model): void {
            $tenantId = app(TenantContext::class)->requireId();
            $providedId = $model->getAttribute('organization_id');

            if ($providedId === null) {
                $model->setAttribute('organization_id', $tenantId);

                return;
            }

            if ((int) $providedId !== $tenantId) {
                throw new LogicException(
                    'Cannot create tenant-owned model ['.$model::class.'] for organization ['.$providedId.'] while active TenantContext is ['.$tenantId.'].',
                );
            }
        });

        static::updating(function (Model $model): void {
            $tenantId = app(TenantContext::class)->requireId();

            if ($model->isDirty('organization_id')) {
                throw new LogicException(
                    'Cannot reassign tenant-owned model ['.$model::class.'] to a different organization.',
                );
            }

            $originalId = $model->getOriginal('organization_id');

            if ((int) $originalId !== $tenantId) {
                throw new LogicException(
                    'Cannot update tenant-owned model ['.$model::class.'] belonging to organization ['.$originalId.'] while active TenantContext is ['.$tenantId.'].',
                );
            }
        });

        // Fires for delete(), soft-delete, and forceDelete() alike, failing closed
        // on stale cross-tenant instances rather than silently deleting 0 rows.
        static::deleting(function (Model $model): void {
            $tenantId = app(TenantContext::class)->requireId();
            $originalId = $model->getOriginal('organization_id');
            $currentId = $model->getAttribute('organization_id');

            if ((int) $originalId !== $tenantId || (int) $currentId !== $tenantId) {
                throw new LogicException(
                    'Cannot delete tenant-owned model ['.$model::class.'] belonging to organization ['.$originalId.'] while active TenantContext is ['.$tenantId.'].',
                );
            }
        });

        // Prevent restoring a soft-deleted model belonging to another organization.
        if (method_exists(static::class, 'restoring')) {
            static::restoring(function (Model $model): void {
                $tenantId = app(TenantContext::class)->requireId();
                $originalId = $model->getOriginal('organization_id');

                if ((int) $originalId !== $tenantId) {
                    throw new LogicException(
                        'Cannot restore tenant-owned model ['.$model::class.'] belonging to organization ['.$originalId.'] while active TenantContext is ['.$tenantId.'].',
                    );
                }
            });
        }
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
