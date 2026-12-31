<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Idempotency\ClaimedDeadlineProvider;
use Rasuvaeff\Idempotency\ClaimedFingerprintProvider;
use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyStorage;
use Rasuvaeff\IdempotencyPdo\Internal\Dialect;
use Rasuvaeff\IdempotencyPdo\Internal\Dialects;
use Rasuvaeff\IdempotencyPdo\Internal\RecordRowMapper;
use Rasuvaeff\IdempotencyPdo\Internal\TableName;

/**
 * {@see IdempotencyStorage} over a plain `\PDO`: SQLite, MySQL, MariaDB and
 * PostgreSQL.
 *
 * A key is one row. `claim()` inserts it as a claim in flight; the primary
 * key is what makes the claim atomic. `store()` turns that row into the
 * finished record, `release()` deletes it. A claim older than
 * `claimTtlSeconds` belongs to a request that died: `load()` removes it and
 * the next claim takes the key over.
 *
 * Every claim carries a token of its own, and `store()` and `release()` put
 * it into their `WHERE`. A request that outlived its claim and was taken over
 * therefore changes nothing and is told so. The storage object keeps no
 * state of a request: one instance serves any number of them at once.
 *
 * The storage opens no connection and no transaction, changes no attribute
 * of the connection, and requires `PDO::ERRMODE_EXCEPTION` — under any other
 * mode a failed statement would read as "nothing matched".
 *
 * @api
 */
final readonly class PdoIdempotencyStorage implements IdempotencyStorage, ClaimedFingerprintProvider, ClaimedDeadlineProvider
{
    private const int MIN_CLAIM_TTL_SECONDS = 1;

    private const int DEFAULT_GC_DIVISOR = 1000;

    private const int GC_DISABLED = 0;

    /**
     * The single draw that triggers a sweep. A constant rather than a literal
     * so the lower bound and the comparison can never drift apart.
     */
    private const int GC_HIT = 1;

    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * Appended to "now" wherever SQL compares it with `expires_at`. A claim's
     * deadline carries a fraction — its token — so a bare second would sort
     * before a deadline of that very second.
     */
    private const string END_OF_SECOND = '.999999';

    private const int NONCE_MIN = 0;

    private const int NONCE_MAX = 999_999;

    private Dialect $dialect;

    private RecordRowMapper $mapper;

    private string $table;

    private string $key;

    /**
     * @param \PDO $pdo the application's connection
     * @param int $claimTtlSeconds deadline of a claim in flight: a claim older
     *                             than this is treated as abandoned by a dead
     *                             process and may be taken over. Keep it longer
     *                             than the slowest request
     * @param int $gcDivisor roughly one successful claim in `gcDivisor` also
     *                       deletes expired rows. Nothing else removes them: a
     *                       key is used once, so the cleanup on `load()` rarely
     *                       fires. `0` turns the sweep off for an application
     *                       that calls {@see self::deleteExpired()} on a
     *                       schedule instead
     *
     * @throws \InvalidArgumentException when the table name is not a valid
     *                                   identifier, the driver is not supported,
     *                                   the connection does not throw on errors,
     *                                   or a number is out of range
     */
    public function __construct(
        private \PDO $pdo,
        private ClockInterface $clock,
        string $table = 'idempotency_keys',
        private int $claimTtlSeconds = 3600,
        private int $gcDivisor = self::DEFAULT_GC_DIVISOR,
    ) {
        if ($claimTtlSeconds < self::MIN_CLAIM_TTL_SECONDS) {
            throw new \InvalidArgumentException('Claim TTL seconds must be greater than 0');
        }

        if ($gcDivisor < self::GC_DISABLED) {
            throw new \InvalidArgumentException('GC divisor must not be negative');
        }

        $this->dialect = Dialects::forConnection($pdo);
        $this->table = $this->dialect->quoteTable(new TableName($table));
        $this->key = $this->dialect->quote('key');
        $this->mapper = new RecordRowMapper();

        if ($pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw new \InvalidArgumentException('The PDO connection must use PDO::ERRMODE_EXCEPTION');
        }
    }

    /**
     * Reading is also where what has expired is noticed: an expired record
     * and a claim past its deadline are deleted, each only while it is still
     * the row that was read.
     */
    #[\Override]
    public function load(IdempotencyKey $key): ?IdempotencyRecord
    {
        $row = $this->row($key);

        if ($row === null) {
            return null;
        }

        if ($this->mapper->isClaimed(row: $row)) {
            if ($this->clock->now() >= $this->deadline($row)) {
                $this->deleteExpiredRow(key: $key, claimed: true);
            }

            return null;
        }

        // before decoding: an expired row must go even when this version cannot read it
        if ($this->clock->now() >= $this->mapper->expiresAt(row: $row)) {
            $this->deleteExpiredRow(key: $key, claimed: false);

            return null;
        }

        return $this->mapper->map(row: $row);
    }

    /**
     * Only a claim in flight answers; a finished record has no claim to
     * report, however fresh it is.
     */
    #[\Override]
    public function claimedFingerprint(IdempotencyKey $key): ?IdempotencyFingerprint
    {
        $row = $this->row($key);

        if ($row === null || !$this->mapper->isClaimed(row: $row)) {
            return null;
        }

        if (!isset($row['fingerprint']) || !\is_string($row['fingerprint']) || $row['fingerprint'] === '') {
            return null;
        }

        return new IdempotencyFingerprint($row['fingerprint']);
    }

    /**
     * The moment the claim in flight may be taken over, to the second.
     */
    #[\Override]
    public function claimedDeadline(IdempotencyKey $key): ?\DateTimeImmutable
    {
        $row = $this->row($key);

        return $row === null || !$this->mapper->isClaimed(row: $row) ? null : $this->deadline($row);
    }

    /**
     * The claim's token is the `expires_at` value this call wrote: the
     * deadline, followed by six random digits where a fraction of a second
     * would be. The fraction keeps the value a valid datetime, sorts it
     * inside its second, and tells apart two claims of one key that got the
     * same deadline — a claim released and taken again within a second. The
     * token travels in the returned claim; the storage keeps nothing.
     */
    #[\Override]
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): ?IdempotencyClaim
    {
        $token = sprintf(
            '%s.%06d',
            $this->format($this->clock->now()->modify("+{$this->claimTtlSeconds} seconds")),
            random_int(self::NONCE_MIN, self::NONCE_MAX),
        );

        if (!$this->insert([$key->value, $fingerprint->hash, 0, '{}', '', RecordRowMapper::ENCODING_PLAIN, $token], claimed: true)) {
            return null;
        }

        $this->sweepAfterClaim();

        return new IdempotencyClaim(key: $key, fingerprint: $fingerprint, token: $token);
    }

    /**
     * Writes the response only into the claim it is handed: the `UPDATE`
     * matches a claim row with exactly this claim's token.
     *
     * When nothing matches, the claim row is gone — a takeover, or the sweep
     * removed it. The record is then inserted only into a free key: the
     * insert either lands, or finds a competitor's newer claim or record
     * there, which is left untouched, and the answer is false.
     */
    #[\Override]
    public function store(IdempotencyClaim $claim, IdempotencyRecord $record): bool
    {
        if (!$claim->covers($record)) {
            throw new \InvalidArgumentException('Idempotency record does not belong to the claim');
        }

        $headers = $this->encodeHeaders($record->response->headers);
        [$body, $encoding] = $this->encodeBody($record->response->body);
        $expiresAt = $this->format($record->expiresAt);

        $updated = $this->run(
            sprintf(
                'UPDATE %s SET status_code = ?, headers = ?, body = ?, body_encoding = ?, expires_at = ?, claimed = FALSE'
                . ' WHERE %s = ? AND claimed = TRUE AND expires_at = ?',
                $this->table,
                $this->key,
            ),
            [$record->response->statusCode, $headers, $body, $encoding, $expiresAt, $record->key->value, $claim->token],
        );

        if ($updated > 0) {
            return true;
        }

        return $this->insert(
            [$record->key->value, $record->fingerprint->hash, $record->response->statusCode, $headers, $body, $encoding, $expiresAt],
            claimed: false,
        );
    }

    /**
     * Deletes only the claim it is handed, and only while it is still that
     * claim: a release by a request that was taken over carries another
     * token and matches nothing.
     */
    #[\Override]
    public function release(IdempotencyClaim $claim): bool
    {
        return $this->run(
            sprintf('DELETE FROM %s WHERE %s = ? AND claimed = TRUE AND expires_at = ?', $this->table, $this->key),
            [$claim->key->value, $claim->token],
        ) > 0;
    }

    /**
     * Deletes every expired row — records past their `expiresAt` and claims
     * past their deadline — and returns how many.
     */
    public function deleteExpired(): int
    {
        return $this->run(
            sprintf('DELETE FROM %s WHERE expires_at <= ?', $this->table),
            [$this->format($this->clock->now()) . self::END_OF_SECOND],
        );
    }

    /**
     * Inserts a row for the key unless one is there.
     *
     * @param array{string, string, int, string, string, string, string} $values key, fingerprint, status code, headers, body, body encoding, expires_at
     */
    private function insert(array $values, bool $claimed): bool
    {
        try {
            return $this->run(
                rtrim(sprintf(
                    'INSERT INTO %s (%s, fingerprint, status_code, headers, body, body_encoding, expires_at, claimed)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, %s) %s',
                    $this->table,
                    $this->key,
                    $claimed ? 'TRUE' : 'FALSE',
                    $this->dialect->unlessPresentClause(),
                )),
                $values,
            ) > 0;
        } catch (\PDOException $failure) {
            if ($this->dialect->isDuplicateKey($failure) || $this->lostToARival($failure)) {
                return false;
            }

            throw $failure;
        }
    }

    /**
     * Deletes a row only while it is still the one the caller judged expired.
     *
     * A `DELETE ... WHERE key = ?` cannot tell the row it has just read as
     * expired from a fresh one a competitor created in between, so at the
     * boundary two requests could each delete the other's claim and both run
     * the handler.
     */
    private function deleteExpiredRow(IdempotencyKey $key, bool $claimed): void
    {
        try {
            $this->run(
                sprintf(
                    'DELETE FROM %s WHERE %s = ? AND claimed = %s AND expires_at <= ?',
                    $this->table,
                    $this->key,
                    $claimed ? 'TRUE' : 'FALSE',
                ),
                [$key->value, $this->format($this->clock->now()) . self::END_OF_SECOND],
            );
        } catch (\PDOException $failure) {
            // the rival is removing the same row; whether it is gone yet does
            // not change the answer of load()
            if (!$this->lostToARival($failure)) {
                throw $failure;
            }
        }
    }

    /**
     * A deadlock outside a transaction: the statement did nothing, and it
     * lost to a connection working on the same key — the key is contested,
     * which is what "taken" means. Inside the caller's transaction the
     * database has rolled that transaction back, so the failure is the
     * caller's to see.
     */
    private function lostToARival(\PDOException $failure): bool
    {
        return $this->dialect->isDeadlock($failure) && !$this->pdo->inTransaction();
    }

    /**
     * A failed sweep must not fail the claim that is already taken: the key
     * would stay claimed with nobody to process it. Inside the caller's
     * transaction the failure may have rolled the claim back or aborted the
     * transaction, so there the claim cannot be vouched for and the failure
     * is passed on.
     */
    private function sweepAfterClaim(): void
    {
        if ($this->gcDivisor === self::GC_DISABLED || random_int(self::GC_HIT, $this->gcDivisor) !== self::GC_HIT) {
            return;
        }

        try {
            $this->deleteExpired();
        } catch (\PDOException $failure) {
            if ($this->pdo->inTransaction()) {
                throw $failure;
            }
        }
    }

    /**
     * JSON holds valid UTF-8 only, and a header value may be any bytes: a file
     * name in Latin-1, for one. Failing here would lose the response of a
     * request whose side effects are committed, so such headers go in as
     * base64 inside a JSON list, a shape plain headers never have.
     *
     * @param array<string, list<string>> $headers
     */
    private function encodeHeaders(array $headers): string
    {
        try {
            return json_encode(value: $headers, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return json_encode(
                value: [RecordRowMapper::ENCODING_BASE64, array_map(static fn(array $values): array => array_map(base64_encode(...), $values), $headers)],
                flags: JSON_THROW_ON_ERROR,
            );
        }
    }

    /**
     * A `text` column cannot hold what is not valid UTF-8: PostgreSQL rejects
     * an invalid byte sequence and the NUL byte outright. Failing here would
     * fail a request whose side effects are already committed, so a binary
     * body is base64-encoded and the row records that.
     *
     * @return array{string, string}
     */
    private function encodeBody(string $body): array
    {
        if (preg_match('//u', $body) === 1 && !str_contains($body, "\0")) {
            return [$body, RecordRowMapper::ENCODING_PLAIN];
        }

        return [base64_encode($body), RecordRowMapper::ENCODING_BASE64];
    }

    /**
     * The deadline of a claim row without its token: the whole second.
     *
     * @param array<array-key, mixed> $row
     */
    private function deadline(array $row): \DateTimeImmutable
    {
        $expiresAt = $this->mapper->expiresAt(row: $row);

        return $expiresAt->setTime((int) $expiresAt->format('G'), (int) $expiresAt->format('i'), (int) $expiresAt->format('s'));
    }

    /**
     * @return ?array<array-key, mixed>
     */
    private function row(IdempotencyKey $key): ?array
    {
        $statement = $this->pdo->prepare(sprintf(
            'SELECT %s, fingerprint, status_code, headers, body, body_encoding, expires_at, claimed FROM %s WHERE %s = ?',
            $this->key,
            $this->table,
            $this->key,
        ));
        $statement->execute([$key->value]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return \is_array($row) ? $row : null;
    }

    /**
     * Executes a statement and returns the number of rows it affected.
     *
     * @param list<int|string> $parameters
     */
    private function run(string $sql, array $parameters): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->rowCount();
    }

    private function format(\DateTimeImmutable $dateTime): string
    {
        return $dateTime
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format(self::DATETIME_FORMAT);
    }
}
