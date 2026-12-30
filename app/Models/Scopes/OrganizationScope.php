<?php

namespace App\Models\Scopes;

use App\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use LogicException;

/**
 * Fail-closed global Eloquent scope for Category 3 tenant-owned business models.
 *
 * IMPORTANT SECURITY LIMITATIONS:
 * Eloquent global scopes are a guardrail against accidental omissions, NOT the
 * sole security boundary. They do NOT protect:
 * - Raw SQL queries (`DB::select`, `DB::statement`, etc.)
 * - Fluent Query Builder queries (`DB::table(...)`)
 * - Manual joins or subqueries targeting other tables directly
 * - Queries where global scopes are explicitly removed (`withoutGlobalScopes()`)
 * - Polymorphic morph lookups (`subject_type` / `subject_id`)
 *
 * Defense in depth requires route scoping (`scopeBindings()`), explicit policy
 * authorization (`Gate::authorize()`), PostgreSQL foreign keys (including
 * composite FKs in M3+), and PostgreSQL Row-Level Security (planned for M3).
 *
 * @implements Scope<Model>
 */
class OrganizationScope implements Scope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $tenantContext = app(TenantContext::class);

        if (! $tenantContext->hasContext()) {
            throw new LogicException(
                'Cannot query tenant-owned model ['.$model::class.'] without an active TenantContext.',
            );
        }

        $builder->where(
            $model->qualifyColumn('organization_id'),
            $tenantContext->requireId(),
        );
    }
}
