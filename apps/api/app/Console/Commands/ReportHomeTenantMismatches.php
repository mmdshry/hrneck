<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Lists logins whose home organization (users.tenant_id) is not the organization of their oldest membership.
 * Password sign-in at an organization address matches users.tenant_id, so these logins can be unable to sign in
 * at their own address. The command only reports; it never writes.
 */
class ReportHomeTenantMismatches extends Command
{
    protected $signature = 'users:report-home-tenant-mismatches';

    protected $description = 'Report logins whose home organization differs from their oldest membership (dry run, writes nothing).';

    public function handle(): int
    {
        $users = User::query()
            ->whereNotNull('tenant_id')
            ->has('memberships')
            ->with('memberships')
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($users as $user) {
            $oldest = $user->memberships->sortBy('id')->first();
            if ($oldest === null || $oldest->tenant_id === $user->tenant_id) {
                continue;
            }

            $rows[] = [$user->id, $user->email, $user->tenant_id, $oldest->tenant_id];
        }

        if ($rows === []) {
            $this->info('No logins with a mismatched home organization were found.');

            return self::SUCCESS;
        }

        $this->table(['User', 'Email', 'Current tenant_id', 'Proposed tenant_id (oldest membership)'], $rows);
        $this->line('Dry run: nothing was changed. Review these rows before restoring any tenant_id.');

        return self::SUCCESS;
    }
}
