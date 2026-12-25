<?php

declare(strict_types=1);

/**
 * One contender of the parallel-claim test: for every key it reads, then
 * claims, the way the middleware does, and prints the keys it won, one a line.
 *
 * Arguments: DSN, user, password, the moment its clock shows, how many keys,
 * start time (a Unix timestamp every contender waits for).
 */

use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\IdempotencyPdo\PdoIdempotencyStorage;
use Rasuvaeff\IdempotencyPdo\Tests\Support\FixedClock;
use Rasuvaeff\IdempotencyPdo\Tests\Support\TestDatabase;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $dsn, $user, $password, $now, $keys, $startAt] = $argv;

$storage = new PdoIdempotencyStorage(
    pdo: TestDatabase::open($dsn, $user === '' ? null : $user, $password === '' ? null : $password),
    clock: new FixedClock($now),
    claimTtlSeconds: 60,
    gcDivisor: 0,
);
$fingerprint = new IdempotencyFingerprint(hash('sha256', 'payload'));

time_sleep_until((float) $startAt);

for ($i = 0; $i < (int) $keys; ++$i) {
    $key = new IdempotencyKey(sprintf('key-%03d', $i));
    $storage->load($key);

    if ($storage->claim($key, $fingerprint) instanceof \Rasuvaeff\Idempotency\IdempotencyClaim) {
        echo $key->value, "\n";
    }
}
