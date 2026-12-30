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
            $table->timestamp('two_factor_verified_at')->nullable()->after('mode');
            $table->string('verification_method', 32)->nullable()->after('two_factor_verified_at');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE support_access_sessions ADD CONSTRAINT support_access_verification_method_check CHECK (verification_method IS NULL OR verification_method IN ('totp'))",
            );
            DB::statement(
                'ALTER TABLE support_access_sessions ADD CONSTRAINT support_access_verification_pair_check CHECK ((two_factor_verified_at IS NULL) = (verification_method IS NULL))',
            );
            DB::statement(
                'ALTER TABLE support_access_sessions ADD CONSTRAINT support_access_verification_not_after_start_check CHECK (two_factor_verified_at IS NULL OR two_factor_verified_at <= started_at)',
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE support_access_sessions DROP CONSTRAINT IF EXISTS support_access_verification_not_after_start_check');
            DB::statement('ALTER TABLE support_access_sessions DROP CONSTRAINT IF EXISTS support_access_verification_pair_check');
            DB::statement('ALTER TABLE support_access_sessions DROP CONSTRAINT IF EXISTS support_access_verification_method_check');
        }

        Schema::table('support_access_sessions', function (Blueprint $table) {
            $table->dropColumn(['verification_method', 'two_factor_verified_at']);
        });
    }
};
