<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Tests\Internal;

use Rasuvaeff\IdempotencyPdo\Internal\Dialects;
use Rasuvaeff\IdempotencyPdo\Internal\MysqlDialect;
use Rasuvaeff\IdempotencyPdo\Internal\PgsqlDialect;
use Rasuvaeff\IdempotencyPdo\Internal\SqliteDialect;
use Rasuvaeff\IdempotencyPdo\Internal\TableName;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

/**
 * The SQL each dialect emits, as text, and how it reads a failure. Whether a
 * server agrees is the Integration suite's question.
 */
#[Test]
#[Covers(Dialects::class)]
#[Covers(SqliteDialect::class)]
#[Covers(MysqlDialect::class)]
#[Covers(PgsqlDialect::class)]
final class DialectsTest
{
    public function picksTheDialectByDriverName(): void
    {
        Assert::instanceOf(Dialects::forDriver('sqlite'), SqliteDialect::class);
        Assert::instanceOf(Dialects::forDriver('mysql'), MysqlDialect::class);
        Assert::instanceOf(Dialects::forDriver('pgsql'), PgsqlDialect::class);
        Assert::instanceOf(Dialects::forConnection(new \PDO('sqlite::memory:')), SqliteDialect::class);
    }

    public function rejectsADriverItHasNoSqlFor(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported PDO driver "oci"');

        Dialects::forDriver('oci');
    }

    public function rejectsWhatIsNotADriverName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported PDO driver "int"');

        Dialects::forDriver(42);
    }

    public function sqliteSpeaksSqlite(): void
    {
        $dialect = new SqliteDialect();

        Assert::same($dialect->quote('key'), '"key"');
        Assert::same($dialect->quoteTable(new TableName('keys')), '"keys"');
        Assert::same($dialect->quoteTable(new TableName('aux.keys')), '"aux"."keys"');
        Assert::same($dialect->unlessPresentClause(), 'ON CONFLICT ("key") DO NOTHING');
        Assert::false($dialect->isDuplicateKey(self::failure('23000', 19)));
        Assert::false($dialect->isDeadlock(self::failure('HY000', 5)));
    }

    public function mysqlSpeaksMysql(): void
    {
        $dialect = new MysqlDialect();

        Assert::same($dialect->quote('key'), '`key`');
        Assert::same($dialect->quoteTable(new TableName('keys')), '`keys`');
        Assert::same($dialect->quoteTable(new TableName('app.keys')), '`app`.`keys`');
        Assert::same($dialect->unlessPresentClause(), '');
        Assert::true($dialect->isDuplicateKey(self::failure('23000', 1062)));
        Assert::false($dialect->isDuplicateKey(self::failure('23000', 1048)));
        Assert::false($dialect->isDuplicateKey(self::failure('40001', 1213)));
        Assert::false($dialect->isDuplicateKey(new \PDOException('no details')));
        Assert::true($dialect->isDeadlock(self::failure('40001', 1213)));
        Assert::false($dialect->isDeadlock(self::failure('HY000', 1205)));
        Assert::false($dialect->isDeadlock(self::failure('23000', 1062)));
        Assert::false($dialect->isDeadlock(new \PDOException('no details')));
    }

    public function pgsqlSpeaksPostgresql(): void
    {
        $dialect = new PgsqlDialect();

        Assert::same($dialect->quote('key'), '"key"');
        Assert::same($dialect->quoteTable(new TableName('keys')), '"keys"');
        Assert::same($dialect->quoteTable(new TableName('app.keys')), '"app"."keys"');
        Assert::same($dialect->unlessPresentClause(), 'ON CONFLICT ("key") DO NOTHING');
        Assert::false($dialect->isDuplicateKey(self::failure('23505', 7)));
        Assert::true($dialect->isDeadlock(self::failure('40P01', 7)));
        Assert::false($dialect->isDeadlock(self::failure('40001', 7)));
        Assert::false($dialect->isDeadlock(new \PDOException('no details')));
    }

    public function sqliteSchemaNamesTheDatabaseOnTheIndex(): void
    {
        $dialect = new SqliteDialect();

        Assert::same(\array_slice($dialect->schema(new TableName('keys')), 1), ['CREATE INDEX "idx_keys_expires_at" ON "keys" ("expires_at")']);
        Assert::same(\array_slice($dialect->schema(new TableName('aux.keys')), 1), ['CREATE INDEX "aux"."idx_aux_keys_expires_at" ON "keys" ("expires_at")']);
        Assert::same($this->squash($dialect->schema(new TableName('aux.keys'))[0]), 'CREATE TABLE "aux"."keys" ('
            . ' "key" varchar(255) NOT NULL PRIMARY KEY, "fingerprint" varchar(64) NOT NULL, "status_code" smallint NOT NULL DEFAULT 0,'
            . ' "headers" text NOT NULL, "body" text NOT NULL, "expires_at" varchar(30) NOT NULL,'
            . ' "claimed" boolean NOT NULL DEFAULT FALSE, "body_encoding" varchar(16) NOT NULL DEFAULT \'plain\' )');
    }

    public function mysqlSchemaWidensTheBodyAndComparesTheKeyByteForByte(): void
    {
        $dialect = new MysqlDialect();

        Assert::same(\array_slice($dialect->schema(new TableName('keys')), 1), ['CREATE INDEX `idx_keys_expires_at` ON `keys` (`expires_at`)']);
        Assert::same(\array_slice($dialect->schema(new TableName('app.keys')), 1), ['CREATE INDEX `idx_app_keys_expires_at` ON `app`.`keys` (`expires_at`)']);
        Assert::same($this->squash($dialect->schema(new TableName('app.keys'))[0]), 'CREATE TABLE `app`.`keys` ('
            . ' `key` varbinary(255) NOT NULL PRIMARY KEY, `fingerprint` varchar(64) NOT NULL, `status_code` smallint NOT NULL DEFAULT 0,'
            . ' `headers` text NOT NULL, `body` longtext NOT NULL, `expires_at` varchar(30) NOT NULL,'
            . ' `claimed` boolean NOT NULL DEFAULT FALSE, `body_encoding` varchar(16) NOT NULL DEFAULT \'plain\' )');
    }

    public function pgsqlSchemaKeepsTheIndexNameUnqualified(): void
    {
        $dialect = new PgsqlDialect();

        Assert::same(\array_slice($dialect->schema(new TableName('keys')), 1), ['CREATE INDEX "idx_keys_expires_at" ON "keys" ("expires_at")']);
        Assert::same(\array_slice($dialect->schema(new TableName('app.keys')), 1), ['CREATE INDEX "idx_app_keys_expires_at" ON "app"."keys" ("expires_at")']);
        Assert::same($this->squash($dialect->schema(new TableName('app.keys'))[0]), 'CREATE TABLE "app"."keys" ('
            . ' "key" varchar(255) NOT NULL PRIMARY KEY, "fingerprint" varchar(64) NOT NULL, "status_code" smallint NOT NULL DEFAULT 0,'
            . ' "headers" text NOT NULL, "body" text NOT NULL, "expires_at" varchar(30) NOT NULL,'
            . ' "claimed" boolean NOT NULL DEFAULT FALSE, "body_encoding" varchar(16) NOT NULL DEFAULT \'plain\' )');
    }

    private static function failure(string $sqlState, int $code): \PDOException
    {
        $failure = new \PDOException('failure');
        $failure->errorInfo = [$sqlState, $code, 'failure'];

        return $failure;
    }

    private function squash(string $sql): string
    {
        return (string) preg_replace('/\s+/', ' ', $sql);
    }
}
