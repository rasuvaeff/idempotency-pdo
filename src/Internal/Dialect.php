<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Internal;

/**
 * Where the supported databases disagree: quoting, how an insert finds the
 * key already taken, and the DDL.
 *
 * @internal
 */
interface Dialect
{
    public function quote(string $identifier): string;

    public function quoteTable(TableName $table): string;

    /**
     * What follows `INSERT ... VALUES (...)` so that a key already present
     * makes the statement write nothing instead of failing; an empty string
     * where the database has to fail and {@see self::isDuplicateKey()} reads
     * the failure.
     *
     * Not failing matters on PostgreSQL: there a failed statement aborts the
     * transaction the caller may have open.
     */
    public function unlessPresentClause(): string;

    /**
     * Whether the failure says "the key is already there" and nothing else.
     */
    public function isDuplicateKey(\PDOException $failure): bool;

    /**
     * Whether the database picked this statement as the victim of a deadlock:
     * it was not executed, and another connection was working on the same key.
     */
    public function isDeadlock(\PDOException $failure): bool;

    /**
     * @return non-empty-list<non-empty-string> the statements that create the table and its index
     */
    public function schema(TableName $table): array;
}
