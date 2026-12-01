<?php

namespace App\Console\Commands;

use App\Domains\Tenancy\Actions\DeprovisionLoadTestTenant;
use App\Models\Tenant;
use App\Support\LoadTestMarkers;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Stancl\Tenancy\Facades\Tenancy;

class PurgeLoadTestCommand extends Command
{
    protected $signature = 'hrneck:purge-load-test
        {--force : Actually delete load-test tenants and marked rows}';

    protected $description = 'Dry-run or purge load-test tenants/users (loadtest- markers)';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        /** @var Collection<int, Tenant> $loadTenants */
        $loadTenants = Tenant::query()
            ->where('id', 'like', LoadTestMarkers::TENANT_PREFIX.'%')
            ->orderBy('id')
            ->get();

        $this->info($force ? 'Purging load-test data…' : 'Dry-run (pass --force to delete)…');
        $this->line('Load-test tenants found: '.$loadTenants->count());

        foreach ($loadTenants as $tenant) {
            $db = LoadTestMarkers::databaseName($tenant->id);
            $this->line(($force ? 'DROP ' : 'would drop ').$db.' + tenant '.$tenant->id);
            if ($force) {
                app(DeprovisionLoadTestTenant::class)->handle($tenant);
            }
        }

        /** @var Collection<int, Tenant> $remaining */
        $remaining = Tenant::query()
            ->where('id', 'not like', LoadTestMarkers::TENANT_PREFIX.'%')
            ->orderBy('id')
            ->get();

        foreach ($remaining as $tenant) {
            Tenancy::initialize($tenant);
            $orgUsers = DB::table('org_users')
                ->where(function ($q): void {
                    $q->where('external_id', 'like', LoadTestMarkers::EXTERNAL_ID_PREFIX.'%')
                        ->orWhere('email', 'like', '%@'.LoadTestMarkers::EMAIL_DOMAIN);
                })
                ->count();
            $groups = DB::table('groups')
                ->where(function ($q): void {
                    $q->where('external_id', 'like', LoadTestMarkers::GROUP_PREFIX.'%')
                        ->orWhere('name', 'like', LoadTestMarkers::GROUP_PREFIX.'%')
                        ->orWhere('source', 'loadtest');
                })
                ->count();
            $this->line(($force ? 'clean ' : 'would clean ').$tenant->id.": {$orgUsers} users, {$groups} groups");

            if ($force && ($orgUsers > 0 || $groups > 0)) {
                $orgUserIds = DB::table('org_users')
                    ->where(function ($q): void {
                        $q->where('external_id', 'like', LoadTestMarkers::EXTERNAL_ID_PREFIX.'%')
                            ->orWhere('email', 'like', '%@'.LoadTestMarkers::EMAIL_DOMAIN);
                    })
                    ->pluck('id');
                if ($orgUserIds->isNotEmpty()) {
                    DB::table('group_org_user')->whereIn('org_user_id', $orgUserIds)->delete();
                    DB::table('org_users')->whereIn('id', $orgUserIds)->delete();
                }
                $groupIds = DB::table('groups')
                    ->where(function ($q): void {
                        $q->where('external_id', 'like', LoadTestMarkers::GROUP_PREFIX.'%')
                            ->orWhere('name', 'like', LoadTestMarkers::GROUP_PREFIX.'%')
                            ->orWhere('source', 'loadtest');
                    })
                    ->pluck('id');
                if ($groupIds->isNotEmpty()) {
                    DB::table('group_org_user')->whereIn('group_id', $groupIds)->delete();
                    DB::table('groups')->whereIn('id', $groupIds)->delete();
                }
            }
            Tenancy::end();
        }

        $this->info($force ? 'Purge complete.' : 'Dry-run complete. Re-run with --force to delete.');

        return self::SUCCESS;
    }
}
