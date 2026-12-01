<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Forward-only renames of the central employee terms to their user names.
 *
 * The migrations that created these columns already ran on production, so they are not edited.
 * The plan user limit (max_users) is the only plan limit the application reads, so a value that was
 * only set on max_employees is moved there before the column is dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tenants', 'employee_band') && ! Schema::hasColumn('tenants', 'headcount_band')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->renameColumn('employee_band', 'headcount_band');
            });
        }

        if (Schema::hasColumn('subscription_plans', 'max_employees')) {
            DB::table('subscription_plans')
                ->whereNull('max_users')
                ->whereNotNull('max_employees')
                ->update(['max_users' => DB::raw('max_employees')]);

            Schema::table('subscription_plans', function (Blueprint $table): void {
                $table->dropColumn('max_employees');
            });
        }

        if (Schema::hasTable('employee_invite_tokens') && ! Schema::hasTable('user_invite_tokens')) {
            Schema::rename('employee_invite_tokens', 'user_invite_tokens');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('user_invite_tokens') && ! Schema::hasTable('employee_invite_tokens')) {
            Schema::rename('user_invite_tokens', 'employee_invite_tokens');
        }

        if (Schema::hasColumn('subscription_plans', 'max_users') && ! Schema::hasColumn('subscription_plans', 'max_employees')) {
            Schema::table('subscription_plans', function (Blueprint $table): void {
                $table->unsignedInteger('max_employees')->nullable()->after('sort_order');
            });
        }

        if (Schema::hasColumn('tenants', 'headcount_band') && ! Schema::hasColumn('tenants', 'employee_band')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->renameColumn('headcount_band', 'employee_band');
            });
        }
    }
};
