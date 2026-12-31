# rasuvaeff/idempotency-pdo

[![Stable Version](https://poser.pugx.org/rasuvaeff/idempotency-pdo/v/stable)](https://packagist.org/packages/rasuvaeff/idempotency-pdo)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/idempotency-pdo/downloads)](https://packagist.org/packages/rasuvaeff/idempotency-pdo)
[![Build](https://github.com/rasuvaeff/idempotency-pdo/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/idempotency-pdo/actions)
[![Static analysis](https://github.com/rasuvaeff/idempotency-pdo/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/idempotency-pdo/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/idempotency-pdo/level.svg)](https://shepherd.dev/github/rasuvaeff/idempotency-pdo)
[![License](https://poser.pugx.org/rasuvaeff/idempotency-pdo/license)](https://packagist.org/packages/rasuvaeff/idempotency-pdo)

[Русская версия](README.ru.md)

Storage for [`rasuvaeff/idempotency`](https://github.com/rasuvaeff/idempotency)
over a plain `PDO` connection: SQLite, MySQL, MariaDB and PostgreSQL, with no
database abstraction layer and no framework.

> Using an AI coding assistant? [llms.txt](llms.txt) has a compact API reference you can use.

## Requirements

- PHP 8.3+
- `ext-pdo` and the driver of your database: `pdo_sqlite`, `pdo_mysql` or `pdo_pgsql`
- `rasuvaeff/idempotency` ^1.0
- SQLite 3.24+, MySQL 8.0+, MariaDB 10.6+ or PostgreSQL 9.5+

## Installation

```bash
composer require rasuvaeff/idempotency-pdo
```

## Usage

Give the storage a PDO connection and a clock, and hand it to the middleware
of the core:

```php
use Rasuvaeff\Idempotency\HeaderIdempotencyKeyExtractor;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;
use Rasuvaeff\IdempotencyPdo\IdempotencySchema;
use Rasuvaeff\IdempotencyPdo\PdoIdempotencyStorage;

$pdo = new PDO('pgsql:host=db;dbname=shop', 'shop', $password);

// once: creates the table and its index
IdempotencySchema::create($pdo);

$storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 300);

$middleware = new IdempotencyMiddleware(
    keyExtractor: new HeaderIdempotencyKeyExtractor(),
    storage: $storage,
    responseFactory: $responseFactory,
    clock: $clock,
    scopeResolver: $scopeResolver,
);
```

A key is one row. `claim()` inserts it as a claim in flight, and the primary
key makes that atomic. `store()` turns the row into the finished record,
`release()` deletes it. `PdoIdempotencyStorage` also implements
`ClaimedFingerprintProvider` and `ClaimedDeadlineProvider`, so the middleware
tells a reused key from a duplicate and adds `Retry-After` to its 409.

### Constructor

| Argument | Default | Meaning |
|---|---|---|
| `pdo` | — | a connection that uses `PDO::ERRMODE_EXCEPTION` (the default since PHP 8.0) |
| `clock` | — | the same clock the middleware uses |
| `table` | `idempotency_keys` | table name, optionally `schema.table`; validated as an identifier |
| `claimTtlSeconds` | `3600` | how long a claim holds the key before it counts as abandoned; keep it longer than the slowest request |
| `gcDivisor` | `1000` | about one successful claim in this many also deletes expired rows; `0` turns that off |

### Schema

The package runs no migrations. `IdempotencySchema` gives the statements, and
you run them with the tool you already use:

```php
foreach (IdempotencySchema::forDriver('mysql', 'idempotency_keys') as $statement) {
    echo $statement, ";\n";
}
```

| Method | Returns |
|---|---|
| `IdempotencySchema::forDriver(string $driver, string $table = 'idempotency_keys')` | the statements for `sqlite`, `mysql` (MySQL and MariaDB) or `pgsql` |
| `IdempotencySchema::forConnection(PDO $pdo, string $table = 'idempotency_keys')` | the statements for the database behind the connection |
| `IdempotencySchema::create(PDO $pdo, string $table = 'idempotency_keys')` | nothing; runs the statements, fails if the table exists |

The table has the columns and the index of the one `rasuvaeff/yii3-idempotency-db`
creates. Both storages read each other's rows and work on each other's table,
so moving from one to the other needs no data migration.

Two types differ, on MySQL and MariaDB only. `claimed` is `boolean` here and
`bit(1)` in that migration, which changes nothing. `key` is `varbinary` here
and `varchar` there: under the default collation of both servers a `varchar`
key ignores case, so a request under `order-1` is answered with the record of
`Order-1`. If your table was created by that package or by version 0.1.0 of
this one, make the key binary:

```sql
ALTER TABLE idempotency_keys MODIFY `key` varbinary(255) NOT NULL;
```

On MySQL and MariaDB `body` is `longtext`; elsewhere `text` is unbounded. A
body that is not valid UTF-8 or contains a NUL byte is stored base64-encoded.

### A request that outlives its claim

A claim older than `claimTtlSeconds` belongs to a request that died. The next
read removes it and the next claim takes the key over. If the first request
was only slow, it finishes later and finds that the key is no longer its own:
every claim carries a token, `store()` and `release()` put it into their
`WHERE`, and the late call changes nothing and returns `false`. The storage
object keeps no state of a request, so one instance serves any number of
concurrent requests.

### Rolling back to 0.2.0

0.2.1 and later store a response header that is not valid UTF-8 as
`["base64", …]`. 0.2.0 cannot read such a record: a request with its key fails
with `InvalidRecordRowException`, also after the record has expired.

- Run `deleteExpired()` after the rollback, and again when the TTL of the
  records 0.2.1 wrote is over. It removes the expired ones.
- Do not delete records that have not expired. A retry of such a request would
  run its handler a second time.

### Cleaning up

A key is used once, so expired rows are rarely met by a read. Two ways remove
them:

- `gcDivisor`: roughly one successful claim in that many runs the sweep. A
  sweep that fails never fails the claim it follows, unless the caller has a
  transaction open.
- `deleteExpired()` on a schedule, with `gcDivisor: 0`:

```php
$deleted = $storage->deleteExpired();
```

### Transactions

The storage opens no transaction and never ends the caller's.

With no transaction open, a claim is visible to every other connection at
once, which is what makes a concurrent duplicate get its 409 immediately.

Inside a transaction of the same connection the claim and the record commit
or roll back with the business rows: a rolled back request leaves no key
behind. A duplicate arriving meanwhile waits on the primary key until that
transaction ends. A refused claim is not a failed statement on PostgreSQL, so
it does not abort the transaction.

On MySQL and MariaDB two requests racing for a key whose claim has just
expired can deadlock on the index. Outside a transaction the storage reads
the deadlock as "the key is taken". Inside one the database has rolled the
transaction back, and the `PDOException` reaches the caller.

### The PDO object inside a framework

Give the storage the `\PDO` object of the connection your code writes
through: `$connection->getNativeConnection()` in Doctrine DBAL,
`DB::connection()->getPdo()` in Laravel. A storage on another connection keeps working, but outside any transaction the application has open.

The storage keeps the object it was constructed with, and a framework replaces
that object when it reconnects — Laravel after a lost connection, Doctrine DBAL
after `close()`. A storage built before the reconnect then holds a connection
the framework no longer uses. In a short request this does not come up. In a
long-lived process — a queue worker, Octane, RoadRunner — do not keep the
storage as a singleton: build it per job or per request (`scoped()` in
Laravel's container), from the PDO object the connection holds at that moment.

### Errors

| Exception | When |
|---|---|
| `InvalidArgumentException` | invalid table name, unsupported driver, a connection that does not throw on errors, `claimTtlSeconds` below 1, negative `gcDivisor`; `store()` of a record that does not belong to the claim |
| `Exception\InvalidRecordRowException` | a row of the table does not describe a record |
| `PDOException` | everything else the database reports |

## Security

- Every value goes to the database as a bound parameter. The table name is
  the only identifier taken from configuration: it is validated against
  `/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/` and quoted.
- The table name is configuration, not user input. Do not build it from a
  request.
- Keys are compared byte for byte on every supported database created with
  `IdempotencySchema`.
- The table holds full response bodies and headers. The middleware of the
  core already leaves `Set-Cookie` out; treat the table as sensitive anyway
  and scope keys per caller with a scope resolver.
- The storage does not change attributes of the connection and opens no
  connection of its own.

## Examples

Runnable scripts live in [`examples/`](examples/).

## Development

```bash
make build        # full gate: validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make mutation
```

`composer build` covers the storage on in-memory SQLite. The Integration
suite runs on a SQLite file by default and on a live server when
`IDEMPOTENCY_TEST_DB` is `mysql`, `mariadb` or `pgsql`:

```bash
docker run -d --name idem-mysql -p 3306:3306 -e MYSQL_DATABASE=idempotency -e MYSQL_ROOT_PASSWORD=idempotency mysql:8.4
docker run --rm --network host -v "$PWD":/app -w /app -e IDEMPOTENCY_TEST_DB=mysql \
  <php image with pdo_mysql and pdo_pgsql> vendor/bin/testo --suite=Integration
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
