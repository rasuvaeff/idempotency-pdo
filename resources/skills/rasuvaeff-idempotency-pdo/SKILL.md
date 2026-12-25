---
name: rasuvaeff-idempotency-pdo
description: >-
  Idempotency-Key storage on plain PDO with rasuvaeff/idempotency-pdo —
  PdoIdempotencyStorage, IdempotencySchema, SQLite, MySQL, MariaDB,
  PostgreSQL. Use when wiring the rasuvaeff/idempotency middleware to a
  database without yiisoft/db, creating the idempotency_keys table, choosing
  claimTtlSeconds or the cleanup of expired keys, or debugging duplicate
  executions, stuck 409 answers or deadlocks in a project that has this
  package installed.
---

# rasuvaeff/idempotency-pdo

`PdoIdempotencyStorage` is the storage of `rasuvaeff/idempotency` over a
plain `\PDO` connection. Namespace `Rasuvaeff\IdempotencyPdo\`.

## Safety rules — verify these on every change

1. **`claimTtlSeconds` is longer than the slowest request.** A claim past it
   is treated as abandoned and taken over; the slow request then runs to the
   end and its effect happens twice. The storage only stops the second
   *answer* from being recorded.

2. **The storage and the middleware share one clock.** A storage on another
   clock expires claims and records at the wrong moment.

3. **The connection must throw on errors.** `PDO::ERRMODE_EXCEPTION` (the
   default since PHP 8.0). The constructor refuses any other mode; do not
   catch that exception and continue.

4. **Never bypass the claim.** Do not write rows to the table yourself, do
   not call `store()` with a hand-made `IdempotencyClaim`, do not delete a
   key to "unstick" a request without knowing its handler is dead.

5. **Do not hand-edit the schema.** Take the statements from
   `IdempotencySchema`. A narrower `body`, a missing `body_encoding`, a
   non-unique `key` or, on MySQL and MariaDB, a `varchar` key (it ignores
   case) breaks the guarantees silently.

6. **The table name is configuration.** `name` or `schema.name`, never built
   from a request.

## Wiring

```php
use Rasuvaeff\Idempotency\HeaderIdempotencyKeyExtractor;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;
use Rasuvaeff\IdempotencyPdo\IdempotencySchema;
use Rasuvaeff\IdempotencyPdo\PdoIdempotencyStorage;

IdempotencySchema::create($pdo); // once; or paste IdempotencySchema::forDriver('mysql') into a migration

$storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 300);

$middleware = new IdempotencyMiddleware(
    keyExtractor: new HeaderIdempotencyKeyExtractor(),
    storage: $storage,
    responseFactory: $responseFactory,
    clock: $clock,
    scopeResolver: $scopeResolver,
);
```

## Choosing options

| Situation | Option |
|---|---|
| Requests take up to N seconds | `claimTtlSeconds` comfortably above N |
| A cron job is available | `gcDivisor: 0` and `deleteExpired()` on a schedule |
| No cron | keep `gcDivisor` at its default; lower it for a low-traffic table |
| Table in another schema | `table: 'schema.idempotency_keys'`, same name for `IdempotencySchema` |
| The key and the business rows must commit together | run the handler in a transaction of the same connection |
| Migrating from `rasuvaeff/yii3-idempotency-db` | keep the table; both storages read each other's rows |

## Debugging

| Symptom | Likely cause |
|---|---|
| The same request executed twice | `claimTtlSeconds` shorter than the request; or keys not scoped and two callers share one |
| 409 for minutes after a crash | the dead request's claim holds the key until `claimTtlSeconds` passes |
| `store()` returned false | the claim was taken over; the answer on record is the other request's |
| The table grows without bound | `gcDivisor: 0` and nobody calls `deleteExpired()` |
| `PDOException` 1213 inside a transaction | two requests raced for an expired key; retry the transaction |
| `InvalidRecordRowException` | a row was edited by hand or written by other code |
