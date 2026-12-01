<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table): void {
            // Null means unlimited upload storage for organizations on this plan.
            $table->unsignedInteger('storage_limit_mb')->nullable()->after('max_users');
        });

        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            // Null inherits the plan limit. Set to override it for this organization only.
            $table->unsignedInteger('storage_limit_mb')->nullable()->after('subscription_plan_id');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('storage_limit_mb');
        });

        Schema::table('subscription_plans', function (Blueprint $table): void {
            $table->dropColumn('storage_limit_mb');
        });
    }
};
