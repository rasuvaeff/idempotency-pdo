# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `payment_retry.php` | a key claimed, finished and replayed; a duplicate refused mid-flight; a claim taken over after its deadline, whose late `store()` and `release()` change nothing | No |
| `schema.php` | the DDL of the table for SQLite, MySQL/MariaDB and PostgreSQL, ready for a migration | No |

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/payment_retry.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/schema.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/schema.php app.idempotency_keys
```
