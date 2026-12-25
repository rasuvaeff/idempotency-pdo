<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Tests\Support;

use Rasuvaeff\IdempotencyPdo\IdempotencySchema;

/**
 * The database the Integration suite runs on: `IDEMPOTENCY_TEST_DB` names a live
 * `mysql`, `mariadb` or `pgsql` server; without it the suite runs on a SQLite
 * file, which two connections and several processes can share.
 */
final class TestDatabase
{
    public static function name(): string
    {
        $database = getenv('IDEMPOTENCY_TEST_DB');

        return \in_array($database, ['mysql', 'mariadb', 'pgsql'], strict: true) ? $database : 'sqlite';
    }

    /**
     * @return array{string, ?string, ?string} DSN, user, password
     */
    public static function credentials(): array
    {
        return match (self::name()) {
            'mysql' => [sprintf('mysql:host=127.0.0.1;port=%s;dbname=idempotency', getenv('IDEMPOTENCY_TEST_MYSQL_PORT') ?: '3306'), 'root', 'idempotency'],
            'mariadb' => [sprintf('mysql:host=127.0.0.1;port=%s;dbname=idempotency', getenv('IDEMPOTENCY_TEST_MARIADB_PORT') ?: '3307'), 'root', 'idempotency'],
            'pgsql' => [sprintf('pgsql:host=127.0.0.1;port=%s;dbname=idempotency', getenv('IDEMPOTENCY_TEST_PGSQL_PORT') ?: '5432'), 'postgres', 'idempotency'],
            default => ['sqlite:' . sys_get_temp_dir() . '/idempotency-pdo-' . getmypid() . '.sqlite', null, null],
        };
    }

    public static function connect(): \PDO
    {
        return self::open(...self::credentials());
    }

    public static function open(string $dsn, ?string $user, ?string $password): \PDO
    {
        // seconds a SQLite writer waits for another one; ignored elsewhere
        return new \PDO($dsn, $user, $password, [\PDO::ATTR_TIMEOUT => 30]);
    }

    /**
     * A connection to an empty table of keys.
     */
    public static function fresh(string $table = 'idempotency_keys'): \PDO
    {
        $pdo = self::connect();
        $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        IdempotencySchema::create($pdo, $table);

        return $pdo;
    }
}
