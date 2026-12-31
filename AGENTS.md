# AGENTS.md — idempotency-pdo

Guidance for AI agents working on this package. Read before changing code.

## What this is

Storage for `rasuvaeff/idempotency` over a plain `\PDO` connection: SQLite,
MySQL, MariaDB and PostgreSQL. No framework and no database abstraction layer.
Namespace: `Rasuvaeff\IdempotencyPdo`.

Public API:
- `PdoIdempotencyStorage implements IdempotencyStorage, ClaimedFingerprintProvider, ClaimedDeadlineProvider`
  — `load`, `claim`, `store`, `release`, `claimedFingerprint`,
  `claimedDeadline`, and `deleteExpired`.
- `IdempotencySchema` — the DDL of the table as statements: `forDriver()`,
  `forConnection()`, `create()`.
- `Exception\InvalidRecordRowException`.

Internal (`Internal\`, `@internal`): `Dialect` and its three implementations
(`SqliteDialect`, `MysqlDialect`, `PgsqlDialect`), `Dialects` (driver name →
dialect), `RecordRowMapper`, `TableName`.

The core contracts live in `rasuvaeff/idempotency`; the scenarios the storage
must pass live in `rasuvaeff/idempotency-testing`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Ownership is in the `WHERE`.** `store()` updates and `release()` deletes
   only the row with `claimed = TRUE` and exactly the claim's token in
   `expires_at`. An upsert in `store()` or a `DELETE ... WHERE key = ?` in
   `release()` lets a request that was taken over write a second response or
   free a competitor's claim — the duplication this package exists to
   prevent. `tests/StorageContractTest.php` fails when this breaks.
4. **The storage keeps no state of a request.** No map of tokens, no "current
   claim" property: one instance serves concurrent requests (Swoole, fibers).
   Everything a later call needs travels in `IdempotencyClaim`.
5. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer test:integration
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **The token is the claim's `expires_at`: the deadline plus six random
  digits as a fraction** (`2026-01-01 00:01:00.482163`). The fraction keeps
  the value a valid datetime for `rasuvaeff/yii3-idempotency-db`, sorts it
  inside its second, and makes two claims of one key differ even when they
  get the same deadline — a claim released and taken again within a second.
  Dropping the fraction brings back a shared token: the "old receipt"
  scenarios of `idempotency-testing` fail.
- **SQL compares `expires_at` with "now" plus `.999999`** (`END_OF_SECOND`).
  A bare second sorts before a deadline of that same second because of the
  fraction, and the claim would live a second too long in `deleteExpired()`
  and `deleteExpiredRow()`. In PHP the deadline is compared without its
  fraction (`deadline()`), so both sides agree on the second.
- **A refused claim must not be a failed statement on PostgreSQL**: a failed
  statement aborts the caller's transaction. Hence `ON CONFLICT ("key") DO
  NOTHING` there and on SQLite, read by the row count.
- **On MySQL a refused claim is error 1062 from a plain `INSERT`.** Not
  `INSERT IGNORE` (it also truncates an over-long value silently) and not
  `ON DUPLICATE KEY UPDATE` (with `PDO::MYSQL_ATTR_FOUND_ROWS` an untouched
  duplicate reports one affected row, which would read as a claim taken).
- **A deadlock (MySQL 1213, PostgreSQL 40P01) outside a transaction is a lost
  race, not an error**: `insert()` answers false, `deleteExpiredRow()`
  swallows it. Two requests that delete a dead claim and insert a new one
  under the same key deadlock on the index gap in InnoDB; it shows up within
  a few runs of `aDeadClaimIsTakenOverByExactlyOneOfTheContenders` once the
  handling is removed. Inside the caller's transaction the database rolled
  everything back, so the failure is rethrown.
- **`deleteExpiredRow()` repeats what the read saw** (`claimed` and the
  expiry). Between the read and the delete a competitor may have replaced the
  row; a `DELETE ... WHERE key = ?` would remove the fresh claim and two
  requests would both run the handler.
- **Takeover happens in `load()`, not in `claim()`.** `claim()` is one insert
  and never deletes. The middleware always reads first.
- **A failed sweep does not fail the claim it follows**, unless a transaction
  is open: there the claim cannot be vouched for.
- **`claimed` is written as the literal `TRUE`/`FALSE`**, not a parameter:
  the three databases disagree on how a bound boolean is typed. It is read
  back as a boolean (PostgreSQL), an integer or a string
  (`RecordRowMapper::isClaimed()`), including the `bit(1)` the Yii migration
  creates on MySQL.
- **`key` is bytes on MySQL and MariaDB** (`varbinary(255)`). A `varchar`
  key compares by the table's collation, and the defaults of both servers
  ignore case: a request under `order-1` was answered with the record of
  `Order-1` (0.1.0, #2). No binary collation has the same name on both
  servers, hence the type. Do not "align" it with `yii3-idempotency-db`; the
  "keys that differ only in case" scenario of `idempotency-testing` fails on
  its `varchar` key.
- **The table works for `rasuvaeff/yii3-idempotency-db` and the other way
  round.** Same columns and index; on MySQL `claimed` is `boolean` here and
  `bit(1)` there, and `key` is `varbinary` here and `varchar` there. A schema change is a change for both packages: run each
  storage against the other's table on MySQL, MariaDB and PostgreSQL before
  releasing.
- **`key` is a reserved word in MySQL.** It is always quoted through the
  dialect (`$this->key`); the other columns are not reserved anywhere.
- A body that is not valid UTF-8 or contains a NUL byte is base64-encoded and
  `body_encoding` records it; PostgreSQL rejects both in a `text` column.
- **`load()` compares `expires_at` before it decodes the row.** A row in a
  format this version does not know is an error while it is live and is deleted
  once it has expired; the other way round it blocks its key for good.
- Datetimes are stored as `Y-m-d H:i:s` strings in UTC.
- Identifier patterns are anchored with `\z`, not `$`.
- **The Unit suite covers the storage on in-memory SQLite.**
  `tests/Support/SpyPdo` can name another driver: the storage then takes that
  driver's paths while SQLite executes the statements, and under the `mysql`
  name a violated primary key is reported as error 1062.
- **The Integration suite is where the SQL meets real servers.** Without
  `IDEMPOTENCY_TEST_DB` it runs on a SQLite file; with `mysql`, `mariadb` or
  `pgsql` on a live server (`IDEMPOTENCY_TEST_MYSQL_PORT`,
  `IDEMPOTENCY_TEST_MARIADB_PORT`, `IDEMPOTENCY_TEST_PGSQL_PORT`; database
  `idempotency`, password `idempotency`). The plain `composer:2` image has
  neither `pdo_mysql` nor `pdo_pgsql`. The two race tests start six PHP
  processes (`tests/Support/claim-worker.php`) on 150 keys.
- A scenario count change in `rasuvaeff/idempotency-testing` changes the
  number of datasets in both suites.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit;
  and `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build` and `composer test:integration`; if the change
  touches SQL, run the Integration suite on MySQL, MariaDB and PostgreSQL too.
  If it affects public API or release safety, also run `make release-check`.
  Paste the output.
