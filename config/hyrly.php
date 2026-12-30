<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform Owner Provisioning
    |--------------------------------------------------------------------------
    |
    | Guardrail controlling whether the initial platform super admin command
    | (`php artisan hyrly:provision-platform-owner`) is permitted to run.
    | Keep disabled outside explicit bootstrap operations.
    |
    */

    'platform' => [
        'owner_email' => 'webspyretech@gmail.com',
        'owner_username' => 'webspyretech',
        'provisioning_enabled' => (bool) env('HYRLY_ENABLE_PLATFORM_PROVISIONING', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Customer Support Access Bounds
    |--------------------------------------------------------------------------
    |
    | Enforces time-limited, audited support access sessions for platform
    | administrators accessing tenant-scoped resources.
    |
    */

    'support_access' => [
        'default_minutes' => (int) env('HYRLY_SUPPORT_ACCESS_DEFAULT_MINUTES', 60),
        'min_minutes' => 15,
        'max_minutes' => (int) env('HYRLY_SUPPORT_ACCESS_MAX_MINUTES', 240),
        'verification_max_age_seconds' => (int) env('HYRLY_SUPPORT_ACCESS_VERIFICATION_MAX_AGE_SECONDS', 300),
        'totp_max_attempts' => 5,
        'totp_decay_seconds' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Database Runtime Role
    |--------------------------------------------------------------------------
    |
    | Restricted non-superuser PostgreSQL role granted least-privilege runtime
    | access during migrations.
    |
    */

    'database' => [
        'runtime_role' => (string) env('DB_RUNTIME_USERNAME', 'hyrly_app'),
    ],

];
