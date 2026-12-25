<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Tests;

use Psr\Clock\ClockInterface;
use Rasuvaeff\IdempotencyPdo\IdempotencySchema;
use Rasuvaeff\IdempotencyPdo\PdoIdempotencyStorage;
use Rasuvaeff\IdempotencyTesting\StorageContract;
use Rasuvaeff\IdempotencyTesting\StorageScenario;
use Testo\Assert\ExpectNoAssertions;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The contract of `rasuvaeff/idempotency` storages, as
 * `rasuvaeff/idempotency-testing` states it, on SQLite: every group, since
 * records and claims expire by the clock here and both optional capabilities
 * are implemented.
 */
#[Test]
#[Covers(PdoIdempotencyStorage::class)]
final class StorageContractTest
{
    #[ExpectNoAssertions]
    #[DataProvider('scenarioProvider')]
    public function meetsTheContract(StorageScenario $scenario): void
    {
        $scenario->run(static function (ClockInterface $clock): PdoIdempotencyStorage {
            $pdo = new \PDO('sqlite::memory:');
            IdempotencySchema::create($pdo);

            return new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: StorageContract::CLAIM_TTL_SECONDS, gcDivisor: 0);
        });
    }

    /**
     * @return iterable<string, array{StorageScenario}>
     */
    public static function scenarioProvider(): iterable
    {
        $scenarios = [
            ...StorageContract::scenarios(),
            ...StorageContract::expiryScenarios(),
            ...StorageContract::takeoverScenarios(),
            ...StorageContract::fingerprintScenarios(),
            ...StorageContract::deadlineScenarios(),
        ];

        foreach ($scenarios as $name => $scenario) {
            yield $name => [$scenario];
        }
    }
}
