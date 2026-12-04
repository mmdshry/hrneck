<?php

namespace Tests\Support;

use Illuminate\Support\Facades\ParallelTesting;
use PDO;
use PDOException;

/**
 * Keeps Stancl tenant schemas from colliding when Pest runs under ParaTest.
 *
 * Each worker's database prefix includes its TEST_TOKEN. The parent runner
 * (not the worker) is what invokes the process hooks, and that parent never
 * loads tests/Pest.php, so AppServiceProvider registers them as well.
 */
final class ParallelTenantDatabases
{
    public static function register(): void
    {
        static $registered = false;

        if ($registered) {
            return;
        }

        $registered = true;

        ParallelTesting::setUpProcess(function (int $token): void {
            self::applyPrefix($token);
        });

        ParallelTesting::tearDownProcess(function (int $token): void {
            self::dropDatabases($token);
        });
    }

    /**
     * Workers inherit the parent environment after setUpProcess has run for
     * every token. Re-apply this process's own TEST_TOKEN before the app boots.
     */
    public static function applyCurrentProcessPrefix(): void
    {
        $parallel = $_SERVER['LARAVEL_PARALLEL_TESTING'] ?? $_ENV['LARAVEL_PARALLEL_TESTING'] ?? getenv('LARAVEL_PARALLEL_TESTING');

        if ($parallel === false || $parallel === null || $parallel === '' || $parallel === '0') {
            return;
        }

        $token = $_SERVER['TEST_TOKEN'] ?? $_ENV['TEST_TOKEN'] ?? getenv('TEST_TOKEN');

        if (! is_string($token) && ! is_int($token)) {
            return;
        }

        if ((string) $token === '') {
            return;
        }

        self::applyPrefix((int) $token);
    }

    public static function applyPrefix(int $token): void
    {
        $prefix = 'hrneck_tenant_testing_'.$token.'_';
        $_ENV['TENANCY_DATABASE_PREFIX'] = $prefix;
        $_SERVER['TENANCY_DATABASE_PREFIX'] = $prefix;
        putenv('TENANCY_DATABASE_PREFIX='.$prefix);
    }

    /**
     * Drop schemas created for one ParaTest worker.
     *
     * Credentials match phpunit.xml. The parent runner's .env user is not the
     * account that created these databases.
     */
    public static function dropDatabases(int $token): void
    {
        $prefix = 'hrneck_tenant_testing_'.$token.'_';

        try {
            $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '');
        } catch (PDOException) {
            return;
        }

        $databases = $pdo->query('SHOW DATABASES');
        if ($databases === false) {
            return;
        }

        foreach ($databases->fetchAll(PDO::FETCH_COLUMN) as $database) {
            if (! is_string($database) || ! str_starts_with($database, $prefix)) {
                continue;
            }

            $pdo->exec('DROP DATABASE `'.str_replace('`', '``', $database).'`');
        }
    }
}
