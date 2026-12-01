<?php

/**
 * Upgrade-path check for the org_users rename.
 *
 * CI migrates two databases with origin/main, `seed` adds rows that use the old names, the branch migrations
 * run, and `verify` asserts that the data moved to the new names. `dump` prints a normalized schema so an
 * upgraded database can be compared with a fresh one. Index and constraint names are ignored on purpose.
 *
 *   php scripts/ci/upgrade-path-check.php seed   <central_db> <tenant_db>
 *   php scripts/ci/upgrade-path-check.php verify <central_db> <tenant_db>
 *   php scripts/ci/upgrade-path-check.php dump   <database>
 *
 * Connection comes from DB_HOST (127.0.0.1), DB_PORT (3306), DB_USERNAME (root) and DB_PASSWORD (empty).
 */

const SEED_EMAILS = [
    'ada' => 'ada@example.test',
    'ben' => 'ben@example.test',
    'cy' => 'cy@example.test',
];

const SEED_TENANT = 'acme';
const SEED_INVITE_TOKEN = 'seed-token-1';
const SEED_PLAN_SLUG = 'seed-plan';
const SEED_PLAN_USERS = 42;
const SEED_BAND = '11-50';
const SEED_USER_NUMBER = 'E-100';

$mode = $argv[1] ?? null;

if (in_array($mode, ['seed', 'verify'], true)) {
    $centralDb = $argv[2] ?? null;
    $tenantDb = $argv[3] ?? null;
    if ($centralDb === null || $tenantDb === null) {
        usage();
    }

    $central = connect($centralDb);
    $tenant = connect($tenantDb);

    if ($mode === 'seed') {
        seed($central, $tenant);
    } else {
        verify($central, $tenant);
    }
    exit(0);
}

if ($mode === 'dump') {
    $database = $argv[2] ?? null;
    if ($database === null) {
        usage();
    }

    echo json_encode(dumpSchema(connect($database)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
}

usage();

function usage(): never
{
    fwrite(STDERR, "usage: php scripts/ci/upgrade-path-check.php seed|verify <central_db> <tenant_db>\n");
    fwrite(STDERR, "       php scripts/ci/upgrade-path-check.php dump <database>\n");
    exit(2);
}

function connect(string $database): PDO
{
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '3306';
    $user = getenv('DB_USERNAME') ?: 'root';
    $password = getenv('DB_PASSWORD') ?: '';

    return new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function fail(string $message): never
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        fail($message);
    }
    echo "ok   {$message}\n";
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * @param  array<string, mixed>  $row
 */
function insert(PDO $pdo, string $table, array $row): int
{
    $columns = array_keys($row);
    $sql = sprintf(
        'INSERT INTO `%s` (%s) VALUES (%s)',
        $table,
        implode(', ', array_map(fn (string $column): string => "`{$column}`", $columns)),
        implode(', ', array_fill(0, count($columns), '?')),
    );
    $pdo->prepare($sql)->execute(array_values($row));

    return (int) $pdo->lastInsertId();
}

/**
 * @param  array<int, mixed>  $params
 */
function scalar(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

function hasTable(PDO $pdo, string $table): bool
{
    return (int) scalar(
        $pdo,
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table],
    ) > 0;
}

function hasColumn(PDO $pdo, string $table, string $column): bool
{
    return (int) scalar(
        $pdo,
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column],
    ) > 0;
}

function permissionId(PDO $pdo, string $name): int
{
    $id = scalar($pdo, "SELECT id FROM permissions WHERE name = ? AND guard_name = 'web'", [$name]);
    if ($id !== false) {
        return (int) $id;
    }

    return insert($pdo, 'permissions', ['name' => $name, 'guard_name' => 'web']);
}

function seed(PDO $central, PDO $tenant): void
{
    // Central: rows that use the names from origin/main.
    insert($central, 'tenants', [
        'id' => SEED_TENANT,
        'name' => 'Acme',
        'employee_band' => SEED_BAND,
        'status' => 'active',
        'training_enabled' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    insert($central, 'subscription_plans', [
        'name' => 'Seed plan',
        'slug' => SEED_PLAN_SLUG,
        'sort_order' => 900,
        'features' => '[]',
        'max_employees' => SEED_PLAN_USERS,
        'max_users' => null,
        'is_default' => 0,
        'is_active' => 1,
    ]);
    insert($central, 'employee_invite_tokens', [
        'email' => SEED_EMAILS['ada'],
        'token' => SEED_INVITE_TOKEN,
        'created_at' => now(),
    ]);

    $targetsView = permissionId($central, 'org.targets.view');
    $targetsManage = permissionId($central, 'org.targets.manage');
    $usersView = permissionId($central, 'org.users.view');

    $roleId = insert($central, 'roles', [
        'tenant_id' => SEED_TENANT,
        'name' => 'seed-hr',
        'guard_name' => 'web',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    insert($central, 'role_has_permissions', ['permission_id' => $targetsView, 'role_id' => $roleId]);
    insert($central, 'role_has_permissions', ['permission_id' => $targetsManage, 'role_id' => $roleId]);

    // A user who holds both the old view permission and the new one, so the move must not duplicate the grant.
    insert($central, 'model_has_permissions', [
        'permission_id' => $targetsView,
        'model_type' => 'App\\Models\\User',
        'model_id' => 1,
        'tenant_id' => SEED_TENANT,
    ]);
    insert($central, 'model_has_permissions', [
        'permission_id' => $usersView,
        'model_type' => 'App\\Models\\User',
        'model_id' => 1,
        'tenant_id' => SEED_TENANT,
    ]);

    // Tenant: targets with a manager link, a group, and rows in every table that references a target.
    $groupId = insert($tenant, 'groups', ['name' => 'Seed group']);
    $ada = insert($tenant, 'targets', ['email' => SEED_EMAILS['ada'], 'employee_number' => SEED_USER_NUMBER]);
    $ben = insert($tenant, 'targets', ['email' => SEED_EMAILS['ben'], 'manager_target_id' => $ada]);
    $cy = insert($tenant, 'targets', ['email' => SEED_EMAILS['cy']]);

    insert($tenant, 'group_target', ['group_id' => $groupId, 'target_id' => $ada]);
    insert($tenant, 'group_target', ['group_id' => $groupId, 'target_id' => $ben]);

    $courseId = insert($tenant, 'courses', ['title' => 'Seed course']);
    $quizId = insert($tenant, 'quizzes', ['course_id' => $courseId, 'title' => 'Seed quiz']);
    $enrollmentId = insert($tenant, 'enrollments', ['course_id' => $courseId, 'target_id' => $ada]);
    insert($tenant, 'quiz_attempts', ['quiz_id' => $quizId, 'target_id' => $ada]);
    insert($tenant, 'training_attestations', [
        'enrollment_id' => $enrollmentId,
        'course_id' => $courseId,
        'target_id' => $ada,
        'text_version' => 'v1',
        'accepted_at' => now(),
    ]);

    $campaignId = insert($tenant, 'campaigns', ['name' => 'Seed campaign']);
    insert($tenant, 'campaign_recipients', ['campaign_id' => $campaignId, 'target_id' => $ben]);

    echo "seeded: targets ada={$ada} ben={$ben} cy={$cy} group={$groupId}\n";
}

function verify(PDO $central, PDO $tenant): void
{
    // Tenant: tables and columns moved to the new names.
    check(hasTable($tenant, 'org_users'), 'tenant: org_users exists');
    check(! hasTable($tenant, 'targets'), 'tenant: targets is gone');
    check(hasTable($tenant, 'group_org_user'), 'tenant: group_org_user exists');
    check(! hasTable($tenant, 'group_target'), 'tenant: group_target is gone');
    check(hasColumn($tenant, 'org_users', 'org_user_number'), 'tenant: org_users.org_user_number exists');
    check(hasColumn($tenant, 'org_users', 'manager_org_user_id'), 'tenant: org_users.manager_org_user_id exists');
    check(! hasColumn($tenant, 'org_users', 'employee_number'), 'tenant: employee_number is gone');

    $ada = (int) scalar($tenant, 'SELECT id FROM org_users WHERE email = ?', [SEED_EMAILS['ada']]);
    $ben = (int) scalar($tenant, 'SELECT id FROM org_users WHERE email = ?', [SEED_EMAILS['ben']]);
    check($ada > 0 && $ben > 0, 'tenant: seeded org users exist with their ids');

    check(
        scalar($tenant, 'SELECT org_user_number FROM org_users WHERE id = ?', [$ada]) === SEED_USER_NUMBER,
        'tenant: employee number moved to org_user_number',
    );
    check(
        (int) scalar($tenant, 'SELECT manager_org_user_id FROM org_users WHERE id = ?', [$ben]) === $ada,
        'tenant: manager link moved to manager_org_user_id',
    );
    check(
        (int) scalar($tenant, 'SELECT COUNT(*) FROM group_org_user WHERE org_user_id IN (?, ?)', [$ada, $ben]) === 2,
        'tenant: group memberships moved to group_org_user',
    );

    foreach ([
        'enrollments' => $ada,
        'quiz_attempts' => $ada,
        'training_attestations' => $ada,
        'campaign_recipients' => $ben,
    ] as $table => $expected) {
        check(
            hasColumn($tenant, $table, 'org_user_id') && ! hasColumn($tenant, $table, 'target_id'),
            "tenant: {$table} uses org_user_id",
        );
        check(
            (int) scalar($tenant, "SELECT org_user_id FROM {$table} LIMIT 1") === $expected,
            "tenant: {$table} rows point at the same org user",
        );
    }

    check(
        (int) scalar(
            $tenant,
            "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IN ('targets', 'group_target')",
        ) === 0,
        'tenant: no foreign key references the old tables',
    );
    check(
        (int) scalar(
            $tenant,
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME LIKE '%target%'",
        ) === 0,
        'tenant: no column still uses the target name',
    );

    // Central: tenant band, plan user limit, invite table, and permissions.
    check(hasColumn($central, 'tenants', 'headcount_band'), 'central: tenants.headcount_band exists');
    check(
        scalar($central, 'SELECT headcount_band FROM tenants WHERE id = ?', [SEED_TENANT]) === SEED_BAND,
        'central: tenant band moved to headcount_band',
    );
    check(! hasColumn($central, 'tenants', 'employee_band'), 'central: employee_band is gone');

    check(
        (int) scalar($central, 'SELECT max_users FROM subscription_plans WHERE slug = ?', [SEED_PLAN_SLUG]) === SEED_PLAN_USERS,
        'central: plan user limit kept from max_employees',
    );
    check(! hasColumn($central, 'subscription_plans', 'max_employees'), 'central: max_employees is gone');

    check(hasTable($central, 'user_invite_tokens'), 'central: user_invite_tokens exists');
    check(! hasTable($central, 'employee_invite_tokens'), 'central: employee_invite_tokens is gone');
    check(
        (int) scalar($central, 'SELECT COUNT(*) FROM user_invite_tokens WHERE token = ?', [SEED_INVITE_TOKEN]) === 1,
        'central: invite token row kept',
    );

    check(
        (int) scalar($central, "SELECT COUNT(*) FROM permissions WHERE name LIKE 'org.targets.%'") === 0,
        'central: no org.targets permissions remain',
    );

    $usersView = (int) scalar($central, "SELECT id FROM permissions WHERE name = 'org.users.view' AND guard_name = 'web'");
    $usersManage = (int) scalar($central, "SELECT id FROM permissions WHERE name = 'org.users.manage' AND guard_name = 'web'");
    check($usersView > 0 && $usersManage > 0, 'central: org.users.view and org.users.manage exist');

    $roleId = (int) scalar($central, "SELECT id FROM roles WHERE name = 'seed-hr' AND tenant_id = ?", [SEED_TENANT]);
    check(
        (int) scalar($central, 'SELECT COUNT(*) FROM role_has_permissions WHERE role_id = ? AND permission_id IN (?, ?)', [$roleId, $usersView, $usersManage]) === 2,
        'central: role keeps view and manage through the user permissions',
    );

    check(
        (int) scalar(
            $central,
            "SELECT COUNT(*) FROM model_has_permissions WHERE model_id = 1 AND model_type = 'App\\\\Models\\\\User' AND tenant_id = ? AND permission_id = ?",
            [SEED_TENANT, $usersView],
        ) === 1,
        'central: direct grant kept once without duplicates',
    );

    echo "upgrade path verified\n";
}

/**
 * Normalized schema: columns (type, nullable, default, extra), indexes (uniqueness and ordered columns),
 * and foreign keys (columns, referenced table and columns, rules). Names of indexes and constraints are ignored.
 *
 * @return array<string, array{columns: array<string, array{0: string, 1: string, 2: mixed, 3: string}>, indexes: array<int, string>, foreign_keys: array<int, string>}>
 */
function dumpSchema(PDO $pdo): array
{
    $tables = $pdo->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME <> 'migrations' ORDER BY TABLE_NAME",
    )->fetchAll(PDO::FETCH_COLUMN);

    $out = [];
    foreach ($tables as $table) {
        $statement = $pdo->prepare(
            'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY COLUMN_NAME',
        );
        $statement->execute([$table]);
        $columns = [];
        foreach ($statement->fetchAll() as $column) {
            $columns[$column['COLUMN_NAME']] = [$column['COLUMN_TYPE'], $column['IS_NULLABLE'], $column['COLUMN_DEFAULT'], $column['EXTRA']];
        }

        $statement = $pdo->prepare(
            'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        );
        $statement->execute([$table]);
        $indexes = [];
        foreach ($statement->fetchAll() as $index) {
            $indexes[$index['INDEX_NAME']]['unique'] = ((int) $index['NON_UNIQUE']) === 0;
            $indexes[$index['INDEX_NAME']]['cols'][] = $index['COLUMN_NAME'];
        }
        $indexList = [];
        foreach ($indexes as $index) {
            $indexList[] = ($index['unique'] ? 'UNIQUE' : 'INDEX').'('.implode(',', $index['cols']).')';
        }
        sort($indexList);

        $statement = $pdo->prepare(
            'SELECT kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE, rc.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE kcu JOIN information_schema.REFERENTIAL_CONSTRAINTS rc ON rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME AND rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA AND rc.TABLE_NAME = kcu.TABLE_NAME WHERE kcu.TABLE_SCHEMA = DATABASE() AND kcu.TABLE_NAME = ? AND kcu.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY kcu.COLUMN_NAME',
        );
        $statement->execute([$table]);
        $foreignKeys = [];
        foreach ($statement->fetchAll() as $foreignKey) {
            $foreignKeys[] = "{$foreignKey['COLUMN_NAME']}->{$foreignKey['REFERENCED_TABLE_NAME']}.{$foreignKey['REFERENCED_COLUMN_NAME']} del={$foreignKey['DELETE_RULE']} upd={$foreignKey['UPDATE_RULE']}";
        }
        sort($foreignKeys);

        $out[$table] = ['columns' => $columns, 'indexes' => $indexList, 'foreign_keys' => $foreignKeys];
    }

    return $out;
}
