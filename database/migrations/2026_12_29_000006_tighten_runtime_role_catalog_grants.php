<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Tighten runtime role grants on seeded catalog tables and internal sequences.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $runtimeRole = (string) config('hyrly.database.runtime_role', 'hyrly_app');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $runtimeRole) !== 1) {
            return;
        }

        $exists = DB::selectOne('SELECT 1 AS ok FROM pg_roles WHERE rolname = ?', [$runtimeRole]);

        if ($exists === null) {
            return;
        }

        $role = $this->quoteIdent($runtimeRole);
        $sql = implode(' ', [
            "REVOKE INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER ON TABLE public.roles FROM {$role};",
            "GRANT SELECT ON TABLE public.roles TO {$role};",
            "REVOKE ALL ON SEQUENCE public.roles_id_seq FROM {$role};",
            "REVOKE ALL ON SEQUENCE public.migrations_id_seq FROM {$role};",
        ]);

        DB::getPdo()->exec($sql);
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $runtimeRole = (string) config('hyrly.database.runtime_role', 'hyrly_app');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $runtimeRole) !== 1) {
            return;
        }

        $exists = DB::selectOne('SELECT 1 AS ok FROM pg_roles WHERE rolname = ?', [$runtimeRole]);

        if ($exists === null) {
            return;
        }

        $role = $this->quoteIdent($runtimeRole);
        $sql = implode(' ', [
            "GRANT INSERT, UPDATE, DELETE ON TABLE public.roles TO {$role};",
            "GRANT USAGE, SELECT ON SEQUENCE public.roles_id_seq TO {$role};",
            "GRANT USAGE, SELECT ON SEQUENCE public.migrations_id_seq TO {$role};",
        ]);

        DB::getPdo()->exec($sql);
    }

    private function quoteIdent(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
};
