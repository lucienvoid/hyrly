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
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 50)->unique()->after('name');
            $table->string('platform_role', 40)->nullable()->index()->after('email_verified_at');
            $table->boolean('is_active')->default(true)->index()->after('platform_role');
            $table->timestamp('last_login_at')->nullable()->after('is_active');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (LOWER(email))');
            DB::statement('CREATE UNIQUE INDEX users_username_lower_unique ON users (LOWER(username))');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS users_email_lower_unique');
            DB::statement('DROP INDEX IF EXISTS users_username_lower_unique');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['username', 'platform_role', 'is_active', 'last_login_at']);
        });
    }
};
