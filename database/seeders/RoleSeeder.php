<?php

namespace Database\Seeders;

use App\Enums\OrganizationRole;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    /**
     * Seed canonical platform and organization roles idempotently.
     */
    public function run(): void
    {
        Role::query()->updateOrCreate(
            ['slug' => 'platform_super_admin'],
            [
                'name' => 'Platform Super Admin',
                'scope' => Role::SCOPE_PLATFORM,
                'description' => 'Platform-wide authority owned by WebspyreTech. Independent of organization membership.',
                'is_system' => true,
            ],
        );

        foreach (OrganizationRole::cases() as $role) {
            Role::query()->updateOrCreate(
                ['slug' => $role->value],
                [
                    'name' => $role->label(),
                    'scope' => Role::SCOPE_ORGANIZATION,
                    'description' => $role->description(),
                    'is_system' => true,
                ],
            );
        }
    }
}
