<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Internal;

/**
 * MySQL and MariaDB: PDO reports both as `mysql`.
 *
 * @internal
 */
final readonly class MysqlDialect implements Dialect
{
    private const int DUPLICATE_ENTRY = 1062;

    private const int LOCK_DEADLOCK = 1213;

    #[\Override]
    public function quote(string $identifier): string
    {
        return '`' . $identifier . '`';
    }

    #[\Override]
    public function quoteTable(TableName $table): string
    {
        return ($table->schema === null ? '' : $this->quote($table->schema) . '.') . $this->quote($table->table);
    }

    /**
     * Neither form MySQL offers is safe. `INSERT IGNORE` also turns a value
     * too long for its column into a silent truncation. `ON DUPLICATE KEY
     * UPDATE` reports one affected row for an untouched duplicate on a
     * connection opened with `PDO::MYSQL_ATTR_FOUND_ROWS`, which would read
     * as a claim taken. A plain insert fails with error 1062, and unlike
     * PostgreSQL a failed statement leaves the transaction usable.
     */
    #[\Override]
    public function unlessPresentClause(): string
    {
        return '';
    }

    #[\Override]
    public function isDuplicateKey(\PDOException $failure): bool
    {
        return ($failure->errorInfo[1] ?? null) === self::DUPLICATE_ENTRY;
    }

    /**
     * Two connections that delete a dead claim and insert a new one under the
     * same key can lock each other out on the index gap; InnoDB then fails
     * one of them with error 1213.
     */
    #[\Override]
    public function isDeadlock(\PDOException $failure): bool
    {
        return ($failure->errorInfo[1] ?? null) === self::LOCK_DEADLOCK;
    }

    /**
     * `body` is `longtext`: `text` holds 65,535 bytes here.
     *
     * `key` is `varbinary`. A `varchar` compares by the collation of the
     * table, and the defaults of both servers ignore case: a request under
     * `order-1` would be answered with the record of `Order-1`. No binary
     * collation carries the same name on both servers, so the column is
     * bytes.
     */
    #[\Override]
    public function schema(TableName $table): array
    {
        $name = $this->quoteTable($table);
        $on = $name;
        $index = $this->quote(sprintf('idx_%s_expires_at', $table->forIndexName()));

        return [
            <<<SQL
                CREATE TABLE {$name} (
                    `key` varbinary(255) NOT NULL PRIMARY KEY,
                    `fingerprint` varchar(64) NOT NULL,
                    `status_code` smallint NOT NULL DEFAULT 0,
                    `headers` text NOT NULL,
                    `body` longtext NOT NULL,
                    `expires_at` varchar(30) NOT NULL,
                    `claimed` boolean NOT NULL DEFAULT FALSE,
                    `body_encoding` varchar(16) NOT NULL DEFAULT 'plain'
                )
                SQL,
            sprintf('CREATE INDEX %s ON %s (`expires_at`)', $index, $on),
        ];
    }
}
