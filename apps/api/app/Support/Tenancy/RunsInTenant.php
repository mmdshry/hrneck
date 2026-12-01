<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;
use Stancl\Tenancy\Facades\Tenancy;

trait RunsInTenant
{
    /**
     * Runs the callback against the tenant database and files, switching context only when needed.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inTenant(string $tenantId, callable $callback): mixed
    {
        if (tenancy()->initialized && tenant('id') === $tenantId) {
            return $callback();
        }

        $tenant = Tenant::query()->findOrFail($tenantId);
        $previous = tenancy()->initialized ? tenancy()->tenant : null;

        Tenancy::initialize($tenant);

        try {
            return $callback();
        } finally {
            if ($previous !== null) {
                Tenancy::initialize($previous);
            } else {
                Tenancy::end();
            }
        }
    }
}
