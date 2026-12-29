<?php

namespace App\Policies;

use App\Enums\OrganizationRole;
use App\Enums\OrganizationStatus;
use App\Models\Organization;
use App\Models\User;

class OrganizationPolicy
{
    /**
     * Users may view an active organization via active org-scoped membership,
     * OR any non-deleted organization via an explicit, 2FA-verified support access session.
     */
    public function view(User $user, Organization $organization): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->belongsToOrganization($organization) && $organization->status === OrganizationStatus::Active) {
            return true;
        }

        return $user->activeSupportAccessFor($organization) !== null;
    }

    /**
     * Organization management is restricted to organization owners/admins of an active org.
     * Platform staff must use explicit support access or platform-level tools.
     */
    public function manage(User $user, Organization $organization): bool
    {
        if (! $user->is_active || $organization->status !== OrganizationStatus::Active) {
            return false;
        }

        return $user->hasOrganizationRole($organization, [
            OrganizationRole::OrganizationOwner,
            OrganizationRole::OrganizationAdmin,
        ]);
    }

    /**
     * Membership management within an active organization.
     */
    public function manageMembers(User $user, Organization $organization): bool
    {
        if (! $user->is_active || $organization->status !== OrganizationStatus::Active) {
            return false;
        }

        return $user->hasOrganizationRole($organization, [
            OrganizationRole::OrganizationOwner,
            OrganizationRole::OrganizationAdmin,
            OrganizationRole::HrAdmin,
        ]);
    }
}
