<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class VerifyRuntimeDbSecurityCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hyrly:verify-db-security
        {--database= : Target PostgreSQL database (defaults to DB_DATABASE)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fail-closed verification gate probing PostgreSQL least-privilege enforcement as the restricted runtime role.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $runtimeUser = getenv('DB_RUNTIME_USERNAME') ?: (string) config('hyrly.database.runtime_role', 'hyrly_app');
        $runtimePass = getenv('DB_RUNTIME_PASSWORD');

        if ($runtimePass === false || $runtimePass === '') {
            $this->error('FAIL: DB_RUNTIME_PASSWORD is missing. This security gate refuses to skip or run as a privileged role.');

            return self::FAILURE;
        }

        $targetDb = (string) ($this->option('database') ?: config('database.connections.pgsql.database'));

        Config::set('database.connections.pgsql_security_gate', [
            'driver' => 'pgsql',
            'host' => config('database.connections.pgsql.host'),
            'port' => config('database.connections.pgsql.port'),
            'database' => $targetDb,
            'username' => $runtimeUser,
            'password' => $runtimePass,
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => config('database.connections.pgsql.sslmode', 'prefer'),
        ]);
        DB::purge('pgsql_security_gate');

        $conn = DB::connection('pgsql_security_gate');

        /** @var object{current_user: string, rolsuper: bool, rolcreatedb: bool, rolcreaterole: bool, rolreplication: bool, rolbypassrls: bool}|null $info */
        $info = $conn->selectOne(
            'SELECT current_user, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls FROM pg_roles WHERE rolname = current_user',
        );

        if ($info === null) {
            $this->error('FAIL: Could not inspect current PostgreSQL role.');

            return self::FAILURE;
        }

        foreach (['rolsuper', 'rolcreatedb', 'rolcreaterole', 'rolreplication', 'rolbypassrls'] as $flag) {
            if ((bool) $info->{$flag}) {
                $this->error("FAIL: Runtime role '{$info->current_user}' unexpectedly has {$flag}=true.");

                return self::FAILURE;
            }
        }

        $owner = $conn->selectOne("SELECT tableowner FROM pg_tables WHERE schemaname = 'public' AND tablename = 'audit_logs'");

        if ($owner === null || $owner->tableowner === $info->current_user) {
            $this->error("FAIL: Runtime role '{$info->current_user}' must not own audit_logs.");

            return self::FAILURE;
        }

        $failures = [];

        $conn->beginTransaction();

        try {
            $auditAction = 'security_gate.'.Str::lower(Str::random(8));
            $auditId = $conn->table('audit_logs')->insertGetId([
                'action' => $auditAction,
                'created_at' => now(),
            ]);

            if ($conn->table('audit_logs')->where('id', $auditId)->value('action') !== $auditAction) {
                $failures[] = 'audit_logs SELECT after INSERT failed';
            }

            if ($conn->table('roles')->count() < 1) {
                $failures[] = 'roles SELECT returned empty';
            }

            $forbidden = [
                'SET ROLE hyrly' => fn () => $conn->statement('SET ROLE hyrly'),
                'UPDATE audit_logs' => fn () => $conn->table('audit_logs')->where('id', $auditId)->update(['action' => 'tampered']),
                'DELETE audit_logs' => fn () => $conn->table('audit_logs')->where('id', $auditId)->delete(),
                'TRUNCATE audit_logs' => fn () => $conn->statement('TRUNCATE TABLE audit_logs'),
                'DISABLE TRIGGER' => fn () => $conn->statement('ALTER TABLE audit_logs DISABLE TRIGGER audit_logs_immutable_trigger'),
                'DROP TRIGGER' => fn () => $conn->statement('DROP TRIGGER audit_logs_immutable_trigger ON audit_logs'),
                'CHANGE OWNER' => fn () => $conn->statement('ALTER TABLE audit_logs OWNER TO "'.$info->current_user.'"'),
                'CREATE TABLE' => fn () => $conn->statement('CREATE TABLE public.security_gate_illegal (id int)'),
                'ALTER TABLE users' => fn () => $conn->statement('ALTER TABLE users ADD COLUMN security_gate_col text'),
                'SELECT migrations' => fn () => $conn->table('migrations')->count(),
                'INSERT roles' => fn () => $conn->table('roles')->insert(['slug' => 'illegal_'.Str::random(6), 'name' => 'Illegal', 'scope' => 'organization', 'is_system' => false]),
                'UPDATE roles' => fn () => $conn->table('roles')->update(['name' => 'Tampered']),
                'DELETE roles' => fn () => $conn->table('roles')->delete(),
                'nextval(migrations_id_seq)' => fn () => $conn->select("SELECT nextval('public.migrations_id_seq')"),
                'nextval(roles_id_seq)' => fn () => $conn->select("SELECT nextval('public.roles_id_seq')"),
            ];

            foreach ($forbidden as $label => $probe) {
                try {
                    $conn->transaction($probe);
                    $failures[] = "ALLOWED (should be blocked): {$label}";
                } catch (QueryException) {
                    $this->line("  [BLOCKED] {$label}");
                }
            }
        } finally {
            $conn->rollBack();
        }

        if ($failures !== []) {
            foreach ($failures as $failure) {
                $this->error("FAIL: {$failure}");
            }

            return self::FAILURE;
        }

        $this->info("PASS: Runtime role '{$info->current_user}' on database '{$targetDb}' passed all least-privilege security probes.");

        return self::SUCCESS;
    }
}
