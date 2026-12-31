# Changelog

## 0.2.2 — 2026-12-31

- **Fixed:** an expired record that cannot be decoded no longer blocks its key. The row was decoded before its `expires_at` was looked at, so a record in a format this version does not know was an error on every request until `deleteExpired()` ran, however long ago it had expired (#9).
- Documentation: what a rollback to 0.2.0 needs.

## 0.2.1 — 2026-12-31

- **Fixed:** a response with a header value that is not UTF-8, such as a file name in Latin-1, was never stored, and once the claim expired a retry ran the handler again. Such headers are stored as base64 and replayed byte for byte. Rows with other headers look as before; a version older than this one cannot read the new ones (#7).

## 0.2.0 — 2026-12-25

- **Breaking: needs `rasuvaeff/idempotency` ^1.0.** The storage contract and the table are unchanged; take both in one command: `composer require -W rasuvaeff/idempotency:^1.0 rasuvaeff/idempotency-pdo:^0.2`.
- A row whose fingerprint is empty is reported as `InvalidRecordRowException`, like any other corrupted row; a claim row with an empty fingerprint reports no fingerprint. The core now refuses an empty fingerprint, and its exception would have surfaced instead.
- The contract suite is `rasuvaeff/idempotency-testing` ^0.3.

## 0.1.1 — 2026-12-25

- On MySQL and MariaDB `key` is `varbinary(255)` in the schema `IdempotencySchema` gives, so keys are compared byte for byte. As a `varchar` under the default collation the key ignored case: a request under `order-1` was answered with the record of `Order-1` (#2). A table created by 0.1.0 needs ``ALTER TABLE idempotency_keys MODIFY `key` varbinary(255) NOT NULL``. PostgreSQL and SQLite were not affected.

## 0.1.0 — 2026-12-25

- Initial release: `PdoIdempotencyStorage` for `rasuvaeff/idempotency` ^0.1 on SQLite, MySQL, MariaDB and PostgreSQL over a plain `PDO` connection, with `ClaimedFingerprintProvider` and `ClaimedDeadlineProvider`, and `IdempotencySchema` with the DDL of the table, whose rows `rasuvaeff/yii3-idempotency-db` reads and writes too.
