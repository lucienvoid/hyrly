<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // Statement-level trigger blocks TRUNCATE even if invoked by the table owner.
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS audit_logs_no_truncate_trigger ON audit_logs;

                CREATE TRIGGER audit_logs_no_truncate_trigger
                BEFORE TRUNCATE ON audit_logs
                FOR EACH STATEMENT
                EXECUTE FUNCTION hyrly_prevent_audit_log_mutation();
            SQL);

            // Apply least-privilege grants when the runtime role exists.
            $runtimeRole = (string) config('hyrly.database.runtime_role', 'hyrly_app');

            if (preg_match('/^[a-z_][a-z0-9_]*$/', $runtimeRole) === 1) {
                $exists = DB::selectOne('SELECT 1 AS ok FROM pg_roles WHERE rolname = ?', [$runtimeRole]);

                if ($exists !== null) {
                    $dbName = DB::getDatabaseName();
                    $grantSql = sprintf(
                        'REVOKE ALL ON DATABASE %1$s FROM PUBLIC; '
                        .'GRANT CONNECT ON DATABASE %1$s TO %2$s; '
                        .'REVOKE CREATE ON SCHEMA public FROM PUBLIC; '
                        .'GRANT USAGE ON SCHEMA public TO %2$s; '
                        .'GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO %2$s; '
                        .'REVOKE TRUNCATE, REFERENCES, TRIGGER ON ALL TABLES IN SCHEMA public FROM %2$s; '
                        .'REVOKE ALL ON TABLE migrations FROM %2$s; '
                        .'REVOKE UPDATE, DELETE, TRUNCATE ON TABLE audit_logs FROM %2$s; '
                        .'GRANT SELECT, INSERT ON TABLE audit_logs TO %2$s; '
                        .'GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO %2$s;',
                        $this->quoteIdent($dbName),
                        $this->quoteIdent($runtimeRole),
                    );
                    DB::getPdo()->exec($grantSql);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_truncate_trigger ON audit_logs;');
        }
    }

    private function quoteIdent(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
};
