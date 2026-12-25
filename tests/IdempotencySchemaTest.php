<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Tests;

use Rasuvaeff\IdempotencyPdo\IdempotencySchema;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(IdempotencySchema::class)]
final class IdempotencySchemaTest
{
    public function givesTheStatementsOfADriver(): void
    {
        $statements = IdempotencySchema::forDriver('mysql', 'keys');

        Assert::count($statements, 2);
        Assert::string($statements[0])->contains('CREATE TABLE `keys`');
        Assert::string(IdempotencySchema::forDriver('pgsql')[0])->contains('CREATE TABLE "idempotency_keys"');
    }

    public function givesTheStatementsOfAConnection(): void
    {
        $pdo = new \PDO('sqlite::memory:');

        Assert::same(IdempotencySchema::forConnection($pdo), IdempotencySchema::forDriver('sqlite'));
        Assert::same(IdempotencySchema::forConnection($pdo, 'keys'), IdempotencySchema::forDriver('sqlite', 'keys'));
    }

    public function createsTheTableAndItsIndex(): void
    {
        $pdo = new \PDO('sqlite::memory:');

        IdempotencySchema::create($pdo);
        IdempotencySchema::create($pdo, 'keys');

        $names = $pdo->query("SELECT name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);

        Assert::same($names, ['idempotency_keys', 'idx_idempotency_keys_expires_at', 'idx_keys_expires_at', 'keys']);
    }

    public function rejectsAnInvalidTableName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Invalid table name "my keys"');

        IdempotencySchema::forDriver('sqlite', 'my keys');
    }

    public function rejectsAnUnsupportedDriver(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported PDO driver "sqlsrv"');

        IdempotencySchema::forDriver('sqlsrv');
    }
}
