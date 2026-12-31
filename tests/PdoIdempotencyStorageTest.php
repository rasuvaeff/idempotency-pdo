<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Tests;

use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Rasuvaeff\IdempotencyPdo\Exception\InvalidRecordRowException;
use Rasuvaeff\IdempotencyPdo\IdempotencySchema;
use Rasuvaeff\IdempotencyPdo\PdoIdempotencyStorage;
use Rasuvaeff\IdempotencyPdo\Tests\Support\FixedClock;
use Rasuvaeff\IdempotencyPdo\Tests\Support\SpyPdo;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * What the contract scenarios do not see: the constructor's refusals, the
 * statements a call costs, how a failure of the database is read, and the
 * cleanup of what has expired.
 */
#[Test]
#[Covers(PdoIdempotencyStorage::class)]
final class PdoIdempotencyStorageTest
{
    public function refusesAConnectionThatDoesNotThrow(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);

        Expect::exception(\InvalidArgumentException::class)->withMessage('The PDO connection must use PDO::ERRMODE_EXCEPTION');

        new PdoIdempotencyStorage($pdo, new FixedClock());
    }

    public function refusesAConnectionThatOnlyWarns(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_WARNING);

        Expect::exception(\InvalidArgumentException::class);

        new PdoIdempotencyStorage($pdo, new FixedClock());
    }

    public function refusesAnInvalidTableName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Invalid table name "keys; DROP TABLE users"');

        new PdoIdempotencyStorage(pdo: new \PDO('sqlite::memory:'), clock: new FixedClock(), table: 'keys; DROP TABLE users');
    }

    public function refusesAClaimTtlBelowOneSecond(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Claim TTL seconds must be greater than 0');

        new PdoIdempotencyStorage(pdo: new \PDO('sqlite::memory:'), clock: new FixedClock(), claimTtlSeconds: 0);
    }

    public function refusesANegativeGcDivisor(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('GC divisor must not be negative');

        new PdoIdempotencyStorage(pdo: new \PDO('sqlite::memory:'), clock: new FixedClock(), gcDivisor: -1);
    }

    public function acceptsTheSmallestClaimTtlAndASweepTurnedOff(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $storage = new PdoIdempotencyStorage(pdo: $this->database(), clock: $clock, claimTtlSeconds: 1, gcDivisor: 0);

        $storage->claim($this->key(), $this->fingerprint());

        Assert::same($storage->claimedDeadline($this->key())?->format('Y-m-d H:i:s.u'), '2026-01-01 00:00:01.000000');
    }

    public function worksOnATableOfAnotherName(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        IdempotencySchema::create($pdo, 'main.keys');
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), table: 'main.keys');

        $storage->claim($this->key(), $this->fingerprint());

        Assert::same($pdo->query('SELECT COUNT(*) FROM keys')->fetchColumn(), 1);
    }

    public function aClaimIsOneInsertThatWritesNothingOverATakenKey(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);

        $storage->claim($this->key(), $this->fingerprint());

        Assert::same($pdo->prepared, [
            'INSERT INTO "idempotency_keys" ("key", fingerprint, status_code, headers, body, body_encoding, expires_at, claimed)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, TRUE) ON CONFLICT ("key") DO NOTHING',
        ]);
        Assert::same(
            $pdo->query('SELECT "key", fingerprint, status_code, headers, body, body_encoding, claimed FROM idempotency_keys')->fetch(\PDO::FETCH_NUM),
            ['order-1', $this->fingerprint()->hash, 0, '{}', '', 'plain', 1],
        );
    }

    public function onMysqlAClaimIsAPlainInsert(): void
    {
        $pdo = $this->database('mysql');
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);

        Assert::true($storage->claim($this->key(), $this->fingerprint()) instanceof IdempotencyClaim);
        Assert::same($pdo->prepared, [
            'INSERT INTO `idempotency_keys` (`key`, fingerprint, status_code, headers, body, body_encoding, expires_at, claimed)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, TRUE)',
        ]);
    }

    public function onMysqlADuplicateKeyErrorIsATakenKey(): void
    {
        $storage = new PdoIdempotencyStorage(pdo: $this->database('mysql'), clock: new FixedClock(), gcDivisor: 0);
        $claim = $this->claimed($storage);

        Assert::null($storage->claim($this->key(), $this->fingerprint()));
        Assert::true($storage->store($claim, $this->record(body: 'first')));
        Assert::false($storage->store($claim, $this->record(body: 'second')));
        Assert::same($storage->load($this->key())?->response->body, 'first');
    }

    #[DataProvider('driverProvider')]
    public function anotherFailureOfTheInsertReachesTheCaller(string $driver): void
    {
        $pdo = new SpyPdo($driver);
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);

        try {
            $storage->claim($this->key(), $this->fingerprint());
            Assert::fail('A missing table must be the database\'s error');
        } catch (\PDOException $e) {
            Assert::string($e->getMessage())->contains('no such table');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function driverProvider(): iterable
    {
        yield 'sqlite' => ['sqlite'];
        yield 'mysql' => ['mysql'];
        yield 'pgsql' => ['pgsql'];
    }

    public function aDeadlockedInsertIsATakenKey(): void
    {
        $pdo = $this->database('mysql');
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);
        $this->failOn($pdo, 'INSERT', SpyPdo::deadlock());

        Assert::null($storage->claim($this->key(), $this->fingerprint()));

        $pdo->before = null;
        Assert::true($storage->claim($this->key(), $this->fingerprint()) instanceof IdempotencyClaim);
    }

    public function aDeadlockInsideTheCallersTransactionReachesTheCaller(): void
    {
        $pdo = $this->database('mysql');
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);
        $this->failOn($pdo, 'INSERT', SpyPdo::deadlock());
        $pdo->beginTransaction();

        try {
            $storage->claim($this->key(), $this->fingerprint());
            Assert::fail('The database rolled the transaction back; the caller must learn');
        } catch (\PDOException $e) {
            Assert::string($e->getMessage())->contains('Deadlock');
        } finally {
            $pdo->rollBack();
        }
    }

    public function aDeadlockIsNotATakenKeyWhereTheDatabaseHasNone(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);
        $this->failOn($pdo, 'INSERT', SpyPdo::deadlock());

        Expect::exception(\PDOException::class);

        $storage->claim($this->key(), $this->fingerprint());
    }

    public function aRivalRemovingTheSameDeadClaimDoesNotFailTheRead(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database('mysql');
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 60, gcDivisor: 0);
        $storage->claim($this->key(), $this->fingerprint());
        $clock->moveTo('2026-01-01 00:01:00');
        $this->failOn($pdo, 'DELETE', SpyPdo::deadlock());

        Assert::null($storage->load($this->key()));
    }

    public function aDeadlockedCleanupInsideTheCallersTransactionReachesTheCaller(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database('mysql');
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 60, gcDivisor: 0);
        $storage->claim($this->key(), $this->fingerprint());
        $clock->moveTo('2026-01-01 00:01:00');
        $this->failOn($pdo, 'DELETE', SpyPdo::deadlock());
        $pdo->beginTransaction();

        try {
            $storage->load($this->key());
            Assert::fail('The database rolled the transaction back; the caller must learn');
        } catch (\PDOException $e) {
            Assert::string($e->getMessage())->contains('Deadlock');
        } finally {
            $pdo->rollBack();
        }
    }

    public function anotherFailureOfTheCleanupReachesTheCaller(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database('mysql');
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 60, gcDivisor: 0);
        $storage->claim($this->key(), $this->fingerprint());
        $clock->moveTo('2026-01-01 00:01:00');
        $this->failOn($pdo, 'DELETE', new \PDOException('the connection is gone'));

        Expect::exception(\PDOException::class)->withMessage('the connection is gone');

        $storage->load($this->key());
    }

    public function theTokenIsTheDeadlineWithSixRandomDigits(): void
    {
        $storage = new PdoIdempotencyStorage(pdo: $this->database(), clock: new FixedClock('2026-01-01 00:00:00'), claimTtlSeconds: 90, gcDivisor: 0);
        $tokens = [];

        for ($i = 0; $i < 20; ++$i) {
            $claim = $this->claimed($storage);
            $tokens[$claim->token] = true;
            Assert::same(preg_match('/^2026-01-01 00:01:30\.\d{6}\z/', $claim->token), 1);
            $storage->release($claim);
        }

        // twenty draws from a million: a repeat means the digits are not random
        Assert::true(\count($tokens) > 15);
    }

    public function theClockMayShowAnyTimeZone(): void
    {
        $clock = new class implements \Psr\Clock\ClockInterface {
            #[\Override]
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-01-01 03:00:00', new \DateTimeZone('Europe/Moscow'));
            }
        };
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 60, gcDivisor: 0);

        $claim = $this->claimed($storage);
        Assert::string($claim->token)->contains('2026-01-01 00:01:00.');

        $record = IdempotencyRecord::restore($claim->key, $claim->fingerprint, new IdempotencyResponse(200, [], ''), new \DateTimeImmutable('2026-01-02 03:00:00', new \DateTimeZone('Europe/Moscow')));
        $storage->store($claim, $record);

        Assert::same($pdo->query('SELECT expires_at FROM idempotency_keys')->fetchColumn(), '2026-01-02 00:00:00');
        Assert::same($storage->deleteExpired(), 0);
    }

    public function theDeadlineIsReportedToTheSecondInUtc(): void
    {
        $storage = new PdoIdempotencyStorage(pdo: $this->database(), clock: new FixedClock('2026-03-05 21:07:09'), claimTtlSeconds: 3600, gcDivisor: 0);

        $storage->claim($this->key(), $this->fingerprint());

        Assert::same($storage->claimedDeadline($this->key())?->format('Y-m-d H:i:s.u P'), '2026-03-05 22:07:09.000000 +00:00');
    }

    public function aRecordOfAnotherClaimIsRefusedBeforeAnyStatement(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);
        $claim = $this->claimed($storage);
        $pdo->prepared = [];

        try {
            $storage->store($claim, $this->record(key: 'order-2'));
            Assert::fail('A record under another key must be refused');
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), 'Idempotency record does not belong to the claim');
        }

        Assert::same($pdo->prepared, []);
    }

    public function theOwnerFinishesWithOneUpdateAndReleasesWithOneDelete(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);
        $claim = $this->claimed($storage);
        $pdo->prepared = [];

        $storage->store($claim, $this->record());

        Assert::same($pdo->prepared, [
            'UPDATE "idempotency_keys" SET status_code = ?, headers = ?, body = ?, body_encoding = ?, expires_at = ?, claimed = FALSE'
            . ' WHERE "key" = ? AND claimed = TRUE AND expires_at = ?',
        ]);

        $other = $storage->claim($this->key('order-2'), $this->fingerprint());
        $pdo->prepared = [];
        Assert::true($other instanceof \Rasuvaeff\Idempotency\IdempotencyClaim && $storage->release($other));
        Assert::same($pdo->prepared, ['DELETE FROM "idempotency_keys" WHERE "key" = ? AND claimed = TRUE AND expires_at = ?']);
    }

    public function aStoreIntoAFreeKeyIsAnInsertOfAFinishedRecord(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);
        $claim = $this->claimed($storage);
        $storage->release($claim);
        $pdo->prepared = [];

        Assert::true($storage->store($claim, $this->record(body: 'late but alone')));
        Assert::same($pdo->preparedWith('INSERT'), [
            'INSERT INTO "idempotency_keys" ("key", fingerprint, status_code, headers, body, body_encoding, expires_at, claimed)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, FALSE) ON CONFLICT ("key") DO NOTHING',
        ]);
        Assert::same(
            $pdo->query('SELECT status_code, headers, body, body_encoding, expires_at, claimed FROM idempotency_keys')->fetch(\PDO::FETCH_NUM),
            [201, '{"Content-Type":["text\/plain"]}', 'late but alone', 'plain', '2026-01-02 00:00:00', 0],
        );
    }

    public function headersJsonCannotHoldAreReplayedByteForByte(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);
        $headers = ['Content-Disposition' => ["attachment; filename=\"caf\xE9.pdf\"", 'plain'], 'X-Id' => ['42']];
        $record = $this->record();

        Assert::true($storage->store($this->claimed($storage), IdempotencyRecord::restore(
            key: $record->key,
            fingerprint: $record->fingerprint,
            response: new IdempotencyResponse(statusCode: 201, headers: $headers, body: 'pdf'),
            expiresAt: $record->expiresAt,
        )));

        Assert::same(
            $pdo->query('SELECT headers FROM idempotency_keys')->fetchColumn(),
            json_encode(['base64', ['Content-Disposition' => [base64_encode("attachment; filename=\"caf\xE9.pdf\""), 'cGxhaW4='], 'X-Id' => ['NDI=']]], JSON_THROW_ON_ERROR),
        );
        Assert::same($storage->load($this->key())?->response->headers, $headers);
    }

    #[DataProvider('bodyProvider')]
    public function aBodyATextColumnCannotHoldIsStoredAsBase64(string $body, string $stored, string $encoding): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);

        $storage->store($this->claimed($storage), $this->record(body: $body));

        Assert::same($pdo->query('SELECT body, body_encoding FROM idempotency_keys')->fetch(\PDO::FETCH_NUM), [$stored, $encoding]);
        Assert::same($storage->load($this->key())?->response->body, $body);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function bodyProvider(): iterable
    {
        yield 'text' => ['{"name":"Жанна"}', '{"name":"Жанна"}', 'plain'];
        yield 'empty' => ['', '', 'plain'];
        yield 'invalid UTF-8' => ["\xFF\xFE", base64_encode("\xFF\xFE"), 'base64'];
        yield 'a NUL byte in valid UTF-8' => ["a\0b", base64_encode("a\0b"), 'base64'];
    }

    public function readingRemovesAClaimThatReachedItsDeadline(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 60, gcDivisor: 0);
        $storage->claim($this->key(), $this->fingerprint());

        $clock->moveTo('2026-01-01 00:00:59');
        Assert::null($storage->load($this->key()));
        Assert::same($this->rows($pdo), 1);

        $clock->moveTo('2026-01-01 00:01:00');
        Assert::null($storage->load($this->key()));
        Assert::same($this->rows($pdo), 0);
    }

    public function readingRemovesARecordThatExpired(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, gcDivisor: 0);
        $storage->store($this->claimed($storage), $this->record(expiresAt: '2026-01-01 00:10:00'));

        $clock->moveTo('2026-01-01 00:09:59');
        Assert::same($storage->load($this->key())?->response->body, 'body');

        $clock->moveTo('2026-01-01 00:10:00');
        Assert::null($storage->load($this->key()));
        Assert::same($this->rows($pdo), 0);
    }

    /**
     * A row written in a format this version does not know, as after a
     * rollback: an error while it is live, and gone once it has expired.
     */
    public function readingRemovesAnExpiredRecordItCannotDecode(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, gcDivisor: 0);
        $storage->store($this->claimed($storage), $this->record(expiresAt: '2026-01-01 00:10:00'));
        $pdo->exec("UPDATE idempotency_keys SET headers = 'v9:unknown'");

        $clock->moveTo('2026-01-01 00:09:59');
        $refused = null;

        try {
            $storage->load($this->key());
        } catch (InvalidRecordRowException $e) {
            $refused = $e;
        }
        Assert::notNull($refused);
        Assert::same($this->rows($pdo), 1);

        $clock->moveTo('2026-01-01 00:10:00');
        Assert::null($storage->load($this->key()));
        Assert::same($this->rows($pdo), 0);
        Assert::notNull($storage->claim($this->key(), $this->fingerprint()));
    }

    /**
     * Between the read and the delete a rival may have replaced the row: the
     * delete repeats what the read saw, so the replacement survives.
     */
    public function theCleanupLeavesARowThatIsNoLongerTheOneThatWasRead(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 60, gcDivisor: 0);
        $storage->claim($this->key(), $this->fingerprint());
        $clock->moveTo('2026-01-01 00:01:00');

        // the rival finished the dead claim's key with a record that is already past its expiry
        $pdo->before = static function (string $sql, SpyPdo $pdo): void {
            if (str_starts_with($sql, 'DELETE')) {
                $pdo->exec("UPDATE idempotency_keys SET claimed = FALSE, expires_at = '2026-01-01 00:00:30'");
            }
        };
        $storage->load($this->key());
        Assert::same($this->rows($pdo), 1);

        // and the other way round: an expired record replaced by a dead claim
        $pdo->before = static function (string $sql, SpyPdo $pdo): void {
            if (str_starts_with($sql, 'DELETE')) {
                $pdo->exec("UPDATE idempotency_keys SET claimed = TRUE, expires_at = '2026-01-01 00:00:30.000001'");
            }
        };
        $storage->load($this->key());
        Assert::same($this->rows($pdo), 1);

        // a fresh claim in place of the dead one
        $pdo->exec("UPDATE idempotency_keys SET claimed = TRUE, expires_at = '2026-01-01 00:00:59.500000'");
        $pdo->before = static function (string $sql, SpyPdo $pdo): void {
            if (str_starts_with($sql, 'DELETE')) {
                $pdo->exec("UPDATE idempotency_keys SET expires_at = '2026-01-01 00:02:00.123456'");
            }
        };
        $storage->load($this->key());
        Assert::same($this->rows($pdo), 1);
    }

    public function theCleanupTouchesOnlyTheKeyThatWasRead(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 60, gcDivisor: 0);
        $storage->claim($this->key('order-1'), $this->fingerprint());
        $storage->claim($this->key('order-2'), $this->fingerprint());

        $clock->moveTo('2026-01-01 00:05:00');
        $storage->load($this->key('order-1'));

        Assert::same($pdo->query('SELECT "key" FROM idempotency_keys')->fetchAll(\PDO::FETCH_COLUMN), ['order-2']);
    }

    public function deleteExpiredRemovesWhatExpiredAndNothingElse(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 60, gcDivisor: 0);
        $storage->store($this->claimed($storage, 'r-1'), $this->record(key: 'r-1', expiresAt: '2026-01-01 00:00:30'));
        $storage->store($this->claimed($storage, 'r-2'), $this->record(key: 'r-2', expiresAt: '2026-01-01 00:05:00'));
        $storage->claim($this->key('c-1'), $this->fingerprint());

        $clock->moveTo('2026-01-01 00:00:29');
        Assert::same($storage->deleteExpired(), 0);

        $clock->moveTo('2026-01-01 00:00:30');
        Assert::same($storage->deleteExpired(), 1);

        $clock->moveTo('2026-01-01 00:00:59');
        Assert::same($storage->deleteExpired(), 0);

        $clock->moveTo('2026-01-01 00:01:00');
        Assert::same($storage->deleteExpired(), 1);
        Assert::same($pdo->query('SELECT "key" FROM idempotency_keys')->fetchAll(\PDO::FETCH_COLUMN), ['r-2']);
    }

    public function withADivisorOfOneEveryClaimSweeps(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 60, gcDivisor: 1);
        $storage->claim($this->key('old-1'), $this->fingerprint());
        $storage->claim($this->key('old-2'), $this->fingerprint());

        $clock->moveTo('2026-01-01 00:10:00');
        Assert::true($storage->claim($this->key('new'), $this->fingerprint()) instanceof IdempotencyClaim);

        Assert::same($pdo->query('SELECT "key" FROM idempotency_keys')->fetchAll(\PDO::FETCH_COLUMN), ['new']);
    }

    public function aRefusedClaimDoesNotSweep(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 1);
        $storage->claim($this->key(), $this->fingerprint());
        $pdo->prepared = [];

        Assert::null($storage->claim($this->key(), $this->fingerprint()));
        Assert::same($pdo->preparedWith('DELETE'), []);
    }

    public function withTheSweepTurnedOffNoClaimSweeps(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);

        for ($i = 0; $i < 50; ++$i) {
            $storage->claim($this->key('k-' . $i), $this->fingerprint());
        }

        Assert::same($pdo->preparedWith('DELETE'), []);
    }

    public function theDefaultDivisorSweepsRarely(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock());

        for ($i = 0; $i < 200; ++$i) {
            $storage->claim($this->key('k-' . $i), $this->fingerprint());
        }

        // one claim in a thousand sweeps; twenty sweeps in two hundred claims is not that
        Assert::true(\count($pdo->preparedWith('DELETE')) < 20);
    }

    public function aSweepThatFailsDoesNotFailTheClaimItFollows(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 1);
        $this->failOn($pdo, 'DELETE', new \PDOException('lock wait timeout'));

        Assert::true($storage->claim($this->key(), $this->fingerprint()) instanceof IdempotencyClaim);
        Assert::same($this->rows($pdo), 1);
    }

    public function aSweepThatFailsInsideTheCallersTransactionReachesTheCaller(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 1);
        $this->failOn($pdo, 'DELETE', new \PDOException('lock wait timeout'));
        $pdo->beginTransaction();

        try {
            $storage->claim($this->key(), $this->fingerprint());
            Assert::fail('The claim cannot be vouched for; the caller must learn');
        } catch (\PDOException $e) {
            Assert::same($e->getMessage(), 'lock wait timeout');
        } finally {
            $pdo->rollBack();
        }
    }

    public function aClaimRowWithoutAFingerprintReportsNone(): void
    {
        $pdo = $this->database();
        $storage = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), gcDivisor: 0);
        $storage->claim($this->key(), $this->fingerprint());

        Assert::same($storage->claimedFingerprint($this->key())?->hash, $this->fingerprint()->hash);

        $pdo->exec('CREATE TABLE loose ("key" varchar(255) PRIMARY KEY, fingerprint, status_code, headers, body, body_encoding, expires_at, claimed)');
        $pdo->exec("INSERT INTO loose VALUES ('order-1', NULL, 0, '{}', '', 'plain', '2026-01-01 01:00:00.000001', 1)");
        $loose = new PdoIdempotencyStorage(pdo: $pdo, clock: new FixedClock(), table: 'loose', gcDivisor: 0);

        Assert::null($loose->claimedFingerprint($this->key()));

        $pdo->exec("UPDATE loose SET fingerprint = ''");

        Assert::null($loose->claimedFingerprint($this->key()));
    }

    private function failOn(SpyPdo $pdo, string $verb, \PDOException $failure): void
    {
        $pdo->before = static function (string $sql) use ($verb, $failure): void {
            if (str_starts_with($sql, $verb)) {
                throw $failure;
            }
        };
    }

    private function rows(\PDO $pdo): int
    {
        return (int) $pdo->query('SELECT COUNT(*) FROM idempotency_keys')->fetchColumn();
    }

    /**
     * An empty table on SQLite, behind a connection that names the given driver.
     */
    private function database(string $driver = 'sqlite'): SpyPdo
    {
        $pdo = new SpyPdo($driver);

        foreach (IdempotencySchema::forDriver('sqlite') as $statement) {
            $pdo->exec($statement);
        }

        return $pdo;
    }

    private function claimed(PdoIdempotencyStorage $storage, string $key = 'order-1'): IdempotencyClaim
    {
        $claim = $storage->claim($this->key($key), $this->fingerprint());
        Assert::true($claim instanceof IdempotencyClaim);

        return $claim;
    }

    private function key(string $value = 'order-1'): IdempotencyKey
    {
        return new IdempotencyKey($value);
    }

    private function fingerprint(): IdempotencyFingerprint
    {
        return new IdempotencyFingerprint(hash('sha256', 'payload'));
    }

    private function record(string $key = 'order-1', string $body = 'body', string $expiresAt = '2026-01-02 00:00:00'): IdempotencyRecord
    {
        return IdempotencyRecord::restore(
            $this->key($key),
            $this->fingerprint(),
            new IdempotencyResponse(201, ['Content-Type' => ['text/plain']], $body),
            new \DateTimeImmutable($expiresAt, new \DateTimeZone('UTC')),
        );
    }
}
