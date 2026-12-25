<?php

declare(strict_types=1);

/**
 * A payment that is charged once however many times the request arrives:
 * the first request claims the key and stores its answer, a retry gets that
 * answer back, a duplicate arriving mid-flight is told to wait, and a request
 * that outlived its claim cannot overwrite the one that took the key over.
 *
 * The storage is used directly here; in an application the PSR-15 middleware
 * of rasuvaeff/idempotency makes the same calls.
 *
 * Runs on an in-memory SQLite database; nothing to set up.
 */

use Psr\Clock\ClockInterface;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Rasuvaeff\IdempotencyPdo\IdempotencySchema;
use Rasuvaeff\IdempotencyPdo\PdoIdempotencyStorage;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:');

// the table: run the statements here, or paste them into a migration
IdempotencySchema::create($pdo);

$clock = new class implements ClockInterface {
    public DateTimeImmutable $now;

    public function __construct()
    {
        $this->now = new DateTimeImmutable('2026-01-01 12:00:00', new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
};

$storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 30);
$key = new IdempotencyKey('payment-42');
$fingerprint = new IdempotencyFingerprint(hash('sha256', 'POST /payments {"amount":500}'));
$charges = 0;

$answer = static fn(int $charge): IdempotencyRecord => IdempotencyRecord::create(
    key: $key,
    fingerprint: $fingerprint,
    response: new IdempotencyResponse(201, ['Content-Type' => ['application/json']], sprintf('{"charge":%d}', $charge)),
    clock: $clock,
    ttlSeconds: 3600,
);

// 1. the first request: nothing on record, the key is free
echo 'first request: record ', var_export($storage->load($key)?->response->body, true), "\n";
$claim = $storage->claim($key, $fingerprint);

// 2. a duplicate arrives while the first is still working
echo 'duplicate mid-flight: ', $storage->claim($key, $fingerprint) === null ? 'refused' : 'CLAIMED', ', retry after ',
$storage->claimedDeadline($key)?->getTimestamp() - $clock->now()->getTimestamp(), " s\n";

// 3. the first request charges and stores its answer
$stored = $storage->store($claim, $answer(++$charges));
echo 'first request stored: ', var_export($stored, true), "\n";

// 4. a retry of the same request gets the stored answer; nothing is charged
echo 'retry: ', $storage->load($key)?->response->body, ", charges so far: {$charges}\n";

// 5. another payment whose request dies after claiming
$slowKey = new IdempotencyKey('payment-43');
$slow = $storage->claim($slowKey, $fingerprint);
$clock->now = $clock->now->modify('+31 seconds');

// the claim is past its deadline: reading notices it, the retry takes the key over
$storage->load($slowKey);
$retry = $storage->claim($slowKey, $fingerprint);
echo 'takeover after the deadline: ', $retry === null ? 'refused' : 'claimed', "\n";

$late = IdempotencyRecord::create($slowKey, $fingerprint, new IdempotencyResponse(201, [], '{"charge":"late"}'), $clock, 3600);
echo 'late store by the dead request: ', var_export($storage->store($slow, $late), true), "\n";
echo 'late release by the dead request: ', var_export($storage->release($slow), true), "\n";

$current = IdempotencyRecord::create($slowKey, $fingerprint, new IdempotencyResponse(201, [], '{"charge":"retry"}'), $clock, 3600);
echo 'store by the retry: ', var_export($storage->store($retry, $current), true), ', on record: ', $storage->load($slowKey)?->response->body, "\n";
