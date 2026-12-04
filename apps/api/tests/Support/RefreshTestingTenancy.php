<?php

namespace Tests\Support;

use Database\Seeders\TestingTenancySeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Stancl\Tenancy\Facades\Tenancy;

/**
 * Migrate + seed standard demo tenancy once per process, then isolate:
 * - central DB via RefreshDatabase transactions
 * - tenant DB via truncate of the tables written in the previous test
 */
trait RefreshTestingTenancy
{
    use RefreshDatabase;

    protected function refreshTestDatabase(): void
    {
        TestingTenancyState::registerListeners();
        $this->applyParallelTenantPrefix();

        if (! RefreshDatabaseState::$migrated) {
            TestingTenancyState::$bootstrapping = true;
            try {
                $this->artisan('migrate:fresh', $this->migrateFreshUsing());

                $this->app[Kernel::class]->setArtisan(null);

                $this->seed(TestingTenancySeeder::class);
                TestingTenancyState::$seeded = true;
            } finally {
                TestingTenancyState::$bootstrapping = false;
            }

            RefreshDatabaseState::$migrated = true;
        } elseif (TestingTenancyState::$seeded && TestingTenancyState::$dirtyTablesByTenant !== []) {
            if (tenancy()->initialized) {
                Tenancy::end();
            }

            $dirtyTablesByTenant = TestingTenancyState::$dirtyTablesByTenant;
            TestingTenancyState::$dirtyTablesByTenant = [];

            TestingTenancyState::$bootstrapping = true;
            try {
                TestingTenancySeeder::resetTenantSampleData($dirtyTablesByTenant);
            } finally {
                TestingTenancyState::$bootstrapping = false;
            }
        }

        $this->endTenancyBeforeCentralRollback();
        $this->beginDatabaseTransaction();
    }

    protected function tearDownRefreshTestingTenancy(): void
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            Tenancy::end();
        }
    }

    /**
     * ParaTest workers boot after tests/Pest.php stamps TENANCY_DATABASE_PREFIX.
     * Copy it onto the config store so Stancl does not keep the unscoped prefix.
     */
    private function applyParallelTenantPrefix(): void
    {
        $prefix = $_SERVER['TENANCY_DATABASE_PREFIX'] ?? $_ENV['TENANCY_DATABASE_PREFIX'] ?? null;

        if (! is_string($prefix) || $prefix === '') {
            return;
        }

        config(['tenancy.database.prefix' => $prefix]);
    }

    /**
     * Laravel's teardown rolls back the central transaction after checking the *default*
     * connection. A test that ends inside a tenant request (X-Tenant middleware never reverts)
     * still has tenancy initialized, so that check runs against the tenant connection, clears
     * RefreshDatabaseState::$migrated and forces a full bootstrap before the next test.
     * Callbacks run in registration order, so ending tenancy here keeps the check on central.
     */
    private function endTenancyBeforeCentralRollback(): void
    {
        $this->beforeApplicationDestroyed(static function (): void {
            if (tenancy()->initialized) {
                Tenancy::end();
            }
        });
    }
}
