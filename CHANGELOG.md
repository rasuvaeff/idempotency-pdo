# Changelog

## 0.1.1 — 2026-12-25

- On MySQL and MariaDB `key` is `varbinary(255)` in the schema `IdempotencySchema` gives, so keys are compared byte for byte. As a `varchar` under the default collation the key ignored case: a request under `order-1` was answered with the record of `Order-1` (#2). A table created by 0.1.0 needs ``ALTER TABLE idempotency_keys MODIFY `key` varbinary(255) NOT NULL``. PostgreSQL and SQLite were not affected.

## 0.1.0 — 2026-12-25

- Initial release: `PdoIdempotencyStorage` for `rasuvaeff/idempotency` ^0.1 on SQLite, MySQL, MariaDB and PostgreSQL over a plain `PDO` connection, with `ClaimedFingerprintProvider` and `ClaimedDeadlineProvider`, and `IdempotencySchema` with the DDL of the table, whose rows `rasuvaeff/yii3-idempotency-db` reads and writes too.
