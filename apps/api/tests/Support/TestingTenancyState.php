<?php

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;

/**
 * Process-wide state for {@see RefreshTestingTenancy}.
 *
 * Pest creates a distinct test class per file; keep shared flags here.
 *
 * A standard tenant is reset at the start of the next test only after a test wrote to its
 * database (QueryExecuted on the `tenant` connection). Read-only requests leave data untouched.
 * Only the tables named by those writes are truncated. A statement whose table cannot be
 * identified resets every table of that tenant.
 *
 * Laravel builds a fresh application per test, so listeners must be attached
 * to each new event dispatcher; only the state arrays are process-wide.
 */
final class TestingTenancyState
{
    /** @var list<string> */
    private const TENANT_IDS = ['itneck', 'test', 'company'];

    /** Statements that cannot modify tenant data. Any other statement marks the tenant dirty. */
    private const READ_ONLY_STATEMENT = '/^\s*(select|show|describe|desc|explain|set|start|begin|commit|rollback|savepoint|release)\b/i';

    private const WRITE_TABLE = '/\b(?:insert\s+(?:ignore\s+into|into)|replace\s+into|update|delete\s+from)\s+(?:`?[A-Za-z0-9_]+`?\s*\.\s*)?`?([A-Za-z0-9_]+)`?/i';

    public static bool $seeded = false;

    /** Skip tenancy side-effects while TestingTenancySeeder bootstraps. */
    public static bool $bootstrapping = false;

    /**
     * Tenant id => tables to truncate. Null means every base table.
     *
     * @var array<string, list<string>|null>
     */
    public static array $dirtyTablesByTenant = [];

    public static function registerListeners(): void
    {
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query): void {
            if (self::$bootstrapping || $query->connectionName !== 'tenant') {
                return;
            }

            if (preg_match(self::READ_ONLY_STATEMENT, $query->sql) === 1) {
                return;
            }

            $tenantId = tenancy()->initialized ? tenant('id') : null;
            self::recordWrite(is_string($tenantId) ? $tenantId : null, $query->sql);
        });
    }

    public static function recordWrite(?string $tenantId, string $sql): void
    {
        if ($tenantId === null) {
            self::markDirty();

            return;
        }

        if (! in_array($tenantId, self::TENANT_IDS, true)) {
            return;
        }

        if (array_key_exists($tenantId, self::$dirtyTablesByTenant) && self::$dirtyTablesByTenant[$tenantId] === null) {
            return;
        }

        $table = self::tableFromWriteSql($sql);
        if ($table === null) {
            self::$dirtyTablesByTenant[$tenantId] = null;

            return;
        }

        self::$dirtyTablesByTenant[$tenantId] ??= [];

        if (! in_array($table, self::$dirtyTablesByTenant[$tenantId], true)) {
            self::$dirtyTablesByTenant[$tenantId][] = $table;
        }
    }

    public static function tableFromWriteSql(string $sql): ?string
    {
        if (preg_match(self::WRITE_TABLE, $sql, $matches) !== 1) {
            return null;
        }

        $table = $matches[1];

        if ($table === 'migrations') {
            return null;
        }

        return $table;
    }

    public static function markDirty(): void
    {
        foreach (self::TENANT_IDS as $tenantId) {
            self::$dirtyTablesByTenant[$tenantId] = null;
        }
    }
}
