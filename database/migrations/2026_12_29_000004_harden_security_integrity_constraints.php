<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('support_access_sessions', function (Blueprint $table) {
            $table->string('mode', 20)->default('read_only')->after('reason');
            $table->dropForeign(['organization_id']);
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete();
        });

        // Remove ON DELETE SET NULL foreign keys from audit_logs so deleting a user
        // or soft-deleted reference never attempts to rewrite immutable audit rows.
        // Historical integer IDs remain intact alongside metadata snapshots.
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropForeign(['actor_user_id']);
            $table->dropForeign(['organization_id']);
            $table->dropForeign(['support_access_session_id']);
            $table->index('actor_user_id', 'audit_logs_actor_user_id_idx');
            $table->index('support_access_session_id', 'audit_logs_support_session_id_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            // Remove redundant case-sensitive unique constraints now covered by lower() functional unique indexes.
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_email_unique');
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_username_unique');

            // Domain integrity CHECK constraints.
            DB::statement("ALTER TABLE users ADD CONSTRAINT users_platform_role_check CHECK (platform_role IS NULL OR platform_role IN ('super_admin', 'platform_admin'))");
            DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_status_check CHECK (status IN ('active', 'suspended', 'archived'))");
            DB::statement("ALTER TABLE roles ADD CONSTRAINT roles_scope_check CHECK (scope IN ('platform', 'organization'))");
            DB::statement("ALTER TABLE organization_memberships ADD CONSTRAINT org_memberships_status_check CHECK (status IN ('active', 'invited', 'suspended'))");
            DB::statement("ALTER TABLE support_access_sessions ADD CONSTRAINT support_access_mode_check CHECK (mode IN ('read_only', 'read_write'))");
            DB::statement('ALTER TABLE support_access_sessions ADD CONSTRAINT support_access_expiry_check CHECK (expires_at > started_at)');
            DB::statement('ALTER TABLE support_access_sessions ADD CONSTRAINT support_access_reason_length_check CHECK (length(btrim(reason)) >= 10)');

            // Database-level append-only enforcement on audit_logs.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION hyrly_prevent_audit_log_mutation()
                RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'HYRLY audit_logs are immutable and cannot be modified or deleted.';
                END;
                $$ LANGUAGE plpgsql;

                DROP TRIGGER IF EXISTS audit_logs_immutable_trigger ON audit_logs;

                CREATE TRIGGER audit_logs_immutable_trigger
                BEFORE UPDATE OR DELETE ON audit_logs
                FOR EACH ROW
                EXECUTE FUNCTION hyrly_prevent_audit_log_mutation();
            SQL);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS audit_logs_immutable_trigger ON audit_logs;
                DROP FUNCTION IF EXISTS hyrly_prevent_audit_log_mutation();
            SQL);

            DB::statement('ALTER TABLE support_access_sessions DROP CONSTRAINT IF EXISTS support_access_reason_length_check');
            DB::statement('ALTER TABLE support_access_sessions DROP CONSTRAINT IF EXISTS support_access_expiry_check');
            DB::statement('ALTER TABLE support_access_sessions DROP CONSTRAINT IF EXISTS support_access_mode_check');
            DB::statement('ALTER TABLE organization_memberships DROP CONSTRAINT IF EXISTS org_memberships_status_check');
            DB::statement('ALTER TABLE roles DROP CONSTRAINT IF EXISTS roles_scope_check');
            DB::statement('ALTER TABLE organizations DROP CONSTRAINT IF EXISTS organizations_status_check');
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_platform_role_check');

            DB::statement('ALTER TABLE users ADD CONSTRAINT users_email_unique UNIQUE (email)');
            DB::statement('ALTER TABLE users ADD CONSTRAINT users_username_unique UNIQUE (username)');
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('audit_logs_actor_user_id_idx');
            $table->dropIndex('audit_logs_support_session_id_idx');
            $table->foreign('actor_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('organization_id')->references('id')->on('organizations')->nullOnDelete();
            $table->foreign('support_access_session_id')->references('id')->on('support_access_sessions')->nullOnDelete();
        });

        Schema::table('support_access_sessions', function (Blueprint $table) {
            $table->dropForeign(['organization_id']);
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete();
            $table->dropColumn('mode');
        });
    }
};
