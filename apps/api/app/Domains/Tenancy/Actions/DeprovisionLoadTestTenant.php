<?php

namespace App\Domains\Tenancy\Actions;

use App\Models\Tenant;
use App\Support\LoadTestMarkers;

class DeprovisionLoadTestTenant
{
    public function handle(Tenant $tenant): void
    {
        if (! LoadTestMarkers::isLoadTestTenantId($tenant->id)) {
            throw new \InvalidArgumentException('Only load-test tenants can be deleted from Filament.');
        }

        app(DeleteTenant::class)->handle($tenant);
    }
}
