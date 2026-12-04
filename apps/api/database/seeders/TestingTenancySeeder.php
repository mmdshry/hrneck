<?php

namespace Database\Seeders;

use App\Domains\IdentityAccess\Actions\ProvisionOrgUserPair;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\Concerns\SeedsStandardDemoTenants;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Lightweight tenancy fixture for Pest Feature tests.
 *
 * Seeds itneck/test/company + TenantSampleSeeder, and skips the local mmdshry org.
 */
class TestingTenancySeeder extends Seeder
{
    use SeedsStandardDemoTenants;

    /** Base table names shared by every tenant; cleared whenever tenant schemas are rebuilt. */
    private static ?array $tableNames = null;

    public function run(): void
    {
        self::$tableNames = null;
        $this->seedPlatformAdmin();
        $tenantIds = $this->seedStandardDemoTenants();
        $this->migrateAndSeedTenantSamples($tenantIds, fresh: true);
        $this->seedStandardDemoOrgAdmins();
    }

    /**
     * Wipe tenant tables touched by the previous test and, when that includes
     * fixture rows, re-apply the light fixture without audience provisioning.
     *
     * Callers that wrap tenancy in test transactions should disable that wrapping
     * around this method (truncate implies commit on MySQL).
     *
     * @param  array<string, list<string>|null>|null  $dirtyTablesByTenant
     *                                                                      Null resets itneck, test, and company completely. A null table
     *                                                                      list for one tenant truncates every base table in that schema.
     */
    public static function resetTenantSampleData(?array $dirtyTablesByTenant = null): void
    {
        $dirtyTablesByTenant ??= [
            'itneck' => null,
            'test' => null,
            'company' => null,
        ];

        foreach ($dirtyTablesByTenant as $tenantId => $dirtyTables) {
            if (! is_string($tenantId)) {
                continue;
            }

            $tenant = Tenant::query()->find($tenantId);
            if ($tenant === null) {
                continue;
            }

            $reseedFixture = $dirtyTables === null
                || array_intersect($dirtyTables, TestingTenantFixtureSeeder::FIXTURE_TABLES) !== [];

            // Sign-in accounts live in the central DB, so read them before the tenant schema is swapped in.
            $accounts = $reseedFixture
                ? User::query()->where('tenant_id', $tenantId)->get()
                : null;

            tenancy()->initialize($tenant);

            $plan = self::resetPlan($dirtyTables, self::$tableNames ??= self::baseTableNames());

            if ($plan['tables'] !== []) {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
                foreach ($plan['tables'] as $table) {
                    DB::table($table)->truncate();
                }
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }

            if ($plan['reseedFixture']) {
                (new TestingTenantFixtureSeeder)->run();

                // Truncating org_users removed each account's user record; restore it.
                $provision = app(ProvisionOrgUserPair::class);
                foreach ($accounts ?? [] as $account) {
                    $provision->ensureOrgUserForAccount($account, $tenantId);
                }
            }

            tenancy()->end();
        }
    }

    /**
     * @param  list<string>|null  $dirtyTables
     * @param  list<string>  $existingTables
     * @return array{tables: list<string>, reseedFixture: bool}
     */
    public static function resetPlan(?array $dirtyTables, array $existingTables): array
    {
        $existing = array_flip($existingTables);
        $reseedFixture = $dirtyTables === null
            || array_intersect($dirtyTables, TestingTenantFixtureSeeder::FIXTURE_TABLES) !== [];

        $tables = $dirtyTables ?? $existingTables;
        if ($reseedFixture && $dirtyTables !== null) {
            $tables = [...$tables, ...TestingTenantFixtureSeeder::FIXTURE_TABLES];
        }

        $tables = array_values(array_unique(array_filter(
            $tables,
            static fn (string $table): bool => $table !== 'migrations' && isset($existing[$table]),
        )));

        return [
            'tables' => $tables,
            'reseedFixture' => $reseedFixture,
        ];
    }

    /** @return list<string> */
    private static function baseTableNames(): array
    {
        return collect(DB::select('SHOW FULL TABLES WHERE Table_type = ?', ['BASE TABLE']))
            ->map(static fn (object $row): string => (string) array_values((array) $row)[0])
            ->reject(static fn (string $table): bool => $table === 'migrations')
            ->values()
            ->all();
    }
}
