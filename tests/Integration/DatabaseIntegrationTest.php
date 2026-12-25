<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Tests\Integration;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Rasuvaeff\IdempotencyPdo\PdoIdempotencyStorage;
use Rasuvaeff\IdempotencyPdo\Tests\Support\FixedClock;
use Rasuvaeff\IdempotencyPdo\Tests\Support\TestDatabase;
use Rasuvaeff\IdempotencyTesting\StorageContract;
use Rasuvaeff\IdempotencyTesting\StorageScenario;
use Testo\Assert;
use Testo\Assert\ExpectNoAssertions;
use Testo\Codecov\CoversNothing;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The storage on a live database: the contract, the caller's transaction,
 * and several processes claiming one key at the same instant.
 * `IDEMPOTENCY_TEST_DB` selects MySQL, MariaDB or PostgreSQL; without it the
 * suite runs on a SQLite file.
 */
#[Test]
#[CoversNothing]
final class DatabaseIntegrationTest
{
    private const int CONTENDERS = 6;

    private const int KEYS = 150;

    #[ExpectNoAssertions]
    #[DataProvider('scenarioProvider')]
    public function meetsTheContract(StorageScenario $scenario): void
    {
        $scenario->run(static fn(ClockInterface $clock): PdoIdempotencyStorage => new PdoIdempotencyStorage(
            pdo: TestDatabase::fresh(),
            clock: $clock,
            claimTtlSeconds: StorageContract::CLAIM_TTL_SECONDS,
            gcDivisor: 0,
        ));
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

    public function aSchemaQualifiedTableWorks(): void
    {
        $table = match (TestDatabase::name()) {
            'pgsql' => 'public.keys_qualified',
            'sqlite' => 'main.keys_qualified',
            default => 'idempotency.keys_qualified',
        };
        $storage = new PdoIdempotencyStorage(pdo: TestDatabase::fresh($table), clock: new FixedClock(), table: $table);

        $claim = $storage->claim($this->key('q-1'), $this->fingerprint());

        Assert::true($claim instanceof \Rasuvaeff\Idempotency\IdempotencyClaim && $storage->release($claim));
    }

    /**
     * On PostgreSQL a statement that fails aborts the whole transaction, so a
     * refused claim must not be a failed statement.
     */
    public function aRefusedClaimLeavesTheCallersTransactionUsable(): void
    {
        $pdo = TestDatabase::fresh();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);

        $pdo->beginTransaction();
        $claim = $storage->claim($this->key('t-1'), $this->fingerprint());
        Assert::true($claim instanceof \Rasuvaeff\Idempotency\IdempotencyClaim);
        Assert::null($storage->claim($this->key('t-1'), $this->fingerprint()));
        Assert::true($storage->store($claim, $this->record($claim->key, 'first')));
        Assert::false($storage->store($claim, $this->record($claim->key, 'second')));
        Assert::same($storage->load($this->key('t-1'))?->response->body, 'first');
        $pdo->commit();

        Assert::same($storage->load($this->key('t-1'))?->response->body, 'first');
    }

    public function aClaimRolledBackWithTheCallersTransactionFreesTheKey(): void
    {
        $pdo = TestDatabase::fresh();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);

        $pdo->beginTransaction();
        $claim = $storage->claim($this->key('t-2'), $this->fingerprint());
        Assert::true($claim instanceof \Rasuvaeff\Idempotency\IdempotencyClaim && $storage->store($claim, $this->record($claim->key, 'lost')));
        $pdo->rollBack();

        Assert::null($storage->load($this->key('t-2')));
        Assert::true($storage->claim($this->key('t-2'), $this->fingerprint()) instanceof \Rasuvaeff\Idempotency\IdempotencyClaim);
    }

    public function theSweepRemovesWhatExpiredAndNothingElse(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $storage = new PdoIdempotencyStorage(pdo: TestDatabase::fresh(), clock: $clock, claimTtlSeconds: 60, gcDivisor: 0);

        $short = $storage->claim($this->key('s-1'), $this->fingerprint());
        $long = $storage->claim($this->key('s-2'), $this->fingerprint());
        Assert::true($short instanceof \Rasuvaeff\Idempotency\IdempotencyClaim && $long instanceof \Rasuvaeff\Idempotency\IdempotencyClaim);
        $storage->store($short, IdempotencyRecord::restore($short->key, $short->fingerprint, new IdempotencyResponse(200, [], 'a'), $clock->now()->modify('+30 seconds')));
        $storage->store($long, IdempotencyRecord::restore($long->key, $long->fingerprint, new IdempotencyResponse(200, [], 'b'), $clock->now()->modify('+300 seconds')));
        $storage->claim($this->key('s-3'), $this->fingerprint());

        $clock->moveTo('2026-01-01 00:00:29');
        Assert::same($storage->deleteExpired(), 0);

        $clock->moveTo('2026-01-01 00:00:30');
        Assert::same($storage->deleteExpired(), 1);

        $clock->moveTo('2026-01-01 00:00:59');
        Assert::same($storage->deleteExpired(), 0);

        $clock->moveTo('2026-01-01 00:01:00');
        Assert::same($storage->deleteExpired(), 1);
        Assert::same($storage->load($this->key('s-2'))?->response->body, 'b');
    }

    /**
     * Every contender asks for every key at the same instant; each key goes
     * to exactly one of them.
     */
    public function aFreeKeyGoesToExactlyOneOfTheContenders(): void
    {
        TestDatabase::fresh();

        $this->contend('2026-01-01 00:00:00');
    }

    /**
     * The same race over keys whose claims have just passed their deadline:
     * each contender reads the dead claim, removes it and claims.
     */
    public function aDeadClaimIsTakenOverByExactlyOneOfTheContenders(): void
    {
        $storage = new PdoIdempotencyStorage(pdo: TestDatabase::fresh(), clock: new FixedClock('2026-01-01 00:00:00'), claimTtlSeconds: 60, gcDivisor: 0);

        for ($i = 0; $i < self::KEYS; ++$i) {
            Assert::true($storage->claim($this->key(sprintf('key-%03d', $i)), $this->fingerprint()) instanceof \Rasuvaeff\Idempotency\IdempotencyClaim);
        }

        $this->contend('2026-01-01 00:01:01');
    }

    private function contend(string $now): void
    {
        [$dsn, $user, $password] = TestDatabase::credentials();
        $startAt = (string) (microtime(as_float: true) + 1.5);
        $processes = [];
        $pipes = [];

        for ($contender = 0; $contender < self::CONTENDERS; ++$contender) {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/../Support/claim-worker.php', $dsn, $user ?? '', $password ?? '', $now, (string) self::KEYS, $startAt],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$contender],
            );
            Assert::true(\is_resource($process));
            $processes[$contender] = $process;
        }

        $won = [];
        $winners = 0;

        foreach ($processes as $contender => $process) {
            $output = (string) stream_get_contents($pipes[$contender][1]);
            $errors = (string) stream_get_contents($pipes[$contender][2]);
            Assert::same([proc_close($process), $errors], [0, '']);

            $keys = $output === '' ? [] : explode("\n", trim($output));
            $winners += $keys === [] ? 0 : 1;
            array_push($won, ...$keys);
        }

        $expected = [];

        for ($i = 0; $i < self::KEYS; ++$i) {
            $expected[] = sprintf('key-%03d', $i);
        }

        sort($won);

        Assert::same($won, $expected);
        // SQLite hands its one write lock back to the process that never sleeps,
        // so there a single contender may win every key
        Assert::true($winners > 1 || TestDatabase::name() === 'sqlite');
    }

    private function key(string $value): IdempotencyKey
    {
        return new IdempotencyKey($value);
    }

    private function fingerprint(): IdempotencyFingerprint
    {
        return new IdempotencyFingerprint(hash('sha256', 'payload'));
    }

    private function record(IdempotencyKey $key, string $body): IdempotencyRecord
    {
        return IdempotencyRecord::restore(
            $key,
            $this->fingerprint(),
            new IdempotencyResponse(201, ['Content-Type' => ['text/plain']], $body),
            new \DateTimeImmutable('2026-01-02 00:00:00', new \DateTimeZone('UTC')),
        );
    }
}
