<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Internal;

/**
 * @internal
 */
final readonly class SqliteDialect implements Dialect
{
    #[\Override]
    public function quote(string $identifier): string
    {
        return '"' . $identifier . '"';
    }

    #[\Override]
    public function quoteTable(TableName $table): string
    {
        return ($table->schema === null ? '' : $this->quote($table->schema) . '.') . $this->quote($table->table);
    }

    #[\Override]
    public function unlessPresentClause(): string
    {
        return 'ON CONFLICT ("key") DO NOTHING';
    }

    /**
     * The insert never fails on a taken key here, so no failure is one.
     */
    #[\Override]
    public function isDuplicateKey(\PDOException $failure): bool
    {
        return false;
    }

    /**
     * SQLite has one writer at a time and no deadlock detection; a writer
     * that waited too long gets "database is locked", which is not one.
     */
    #[\Override]
    public function isDeadlock(\PDOException $failure): bool
    {
        return false;
    }

    /**
     * SQLite names the database on the index and the bare table after `ON`:
     * `CREATE INDEX "aux"."idx" ON "t"`.
     */
    #[\Override]
    public function schema(TableName $table): array
    {
        $name = $this->quoteTable($table);
        $on = $this->quote($table->table);
        $index = ($table->schema === null ? '' : $this->quote($table->schema) . '.')
            . $this->quote(sprintf('idx_%s_expires_at', $table->forIndexName()));

        return [
            <<<SQL
                CREATE TABLE {$name} (
                    "key" varchar(255) NOT NULL PRIMARY KEY,
                    "fingerprint" varchar(64) NOT NULL,
                    "status_code" smallint NOT NULL DEFAULT 0,
                    "headers" text NOT NULL,
                    "body" text NOT NULL,
                    "expires_at" varchar(30) NOT NULL,
                    "claimed" boolean NOT NULL DEFAULT FALSE,
                    "body_encoding" varchar(16) NOT NULL DEFAULT 'plain'
                )
                SQL,
            sprintf('CREATE INDEX %s ON %s ("expires_at")', $index, $on),
        ];
    }
}
