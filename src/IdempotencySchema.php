<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo;

use Rasuvaeff\IdempotencyPdo\Internal\Dialects;
use Rasuvaeff\IdempotencyPdo\Internal\TableName;

/**
 * The DDL of the table of idempotency keys, ready to run or to paste into a
 * migration of whatever tool the application already uses. The package runs
 * no migrations of its own.
 *
 * The table has the columns and the index of the one
 * `rasuvaeff/yii3-idempotency-db` creates, so both storages can work on the
 * same rows. On MySQL and MariaDB `key` is `varbinary` here, so that keys are
 * compared byte for byte.
 *
 * @api
 */
final readonly class IdempotencySchema
{
    /**
     * The statements for the database behind the connection.
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws \InvalidArgumentException for an unsupported driver or an invalid table name
     */
    public static function forConnection(\PDO $pdo, string $table = 'idempotency_keys'): array
    {
        return Dialects::forConnection($pdo)->schema(new TableName($table));
    }

    /**
     * The statements for a PDO driver name: `sqlite`, `mysql` (MySQL and
     * MariaDB) or `pgsql`.
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws \InvalidArgumentException for an unsupported driver or an invalid table name
     */
    public static function forDriver(string $driver, string $table = 'idempotency_keys'): array
    {
        return Dialects::forDriver($driver)->schema(new TableName($table));
    }

    /**
     * Creates the table and its index. Not idempotent: a second call fails on
     * the existing table.
     *
     * @throws \InvalidArgumentException for an unsupported driver or an invalid table name
     */
    public static function create(\PDO $pdo, string $table = 'idempotency_keys'): void
    {
        foreach (self::forConnection($pdo, $table) as $statement) {
            $pdo->exec($statement);
        }
    }
}
