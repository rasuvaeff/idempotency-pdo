<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Internal;

use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Rasuvaeff\IdempotencyPdo\Exception\InvalidRecordRowException;

/**
 * @internal
 */
final readonly class RecordRowMapper
{
    /**
     * The body is stored as it came: it is valid UTF-8 without NUL bytes, which
     * is all a `text` column can hold.
     */
    public const string ENCODING_PLAIN = 'plain';

    /**
     * The body was base64-encoded before it was written, because the raw bytes
     * would have been rejected by the column.
     */
    public const string ENCODING_BASE64 = 'base64';

    /**
     * @param array<array-key, mixed> $row
     */
    public function expiresAt(array $row): \DateTimeImmutable
    {
        return $this->parseExpiresAt(
            expiresAt: $this->extractString(row: $row, column: 'expires_at'),
        );
    }

    /**
     * Whether the row is a claim in flight rather than a finished record. The
     * column comes back as a boolean from PostgreSQL, an integer from SQLite
     * and MySQL, and a string from a connection that stringifies fetches.
     *
     * @param array<array-key, mixed> $row
     */
    public function isClaimed(array $row): bool
    {
        return \in_array($row['claimed'] ?? null, [true, 1, '1', 't', 'true'], strict: true);
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public function map(array $row): IdempotencyRecord
    {
        $keyValue = $this->extractString(row: $row, column: 'key');
        $fingerprintHash = $this->extractString(row: $row, column: 'fingerprint');
        $statusCode = $this->extractInt(row: $row, column: 'status_code');
        $body = $this->decodeBody(row: $row);
        $expiresAt = $this->extractString(row: $row, column: 'expires_at');

        try {
            $key = new IdempotencyKey(value: $keyValue);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidRecordRowException(message: sprintf('Invalid key in DB row: %s', $e->getMessage()), code: $e->getCode(), previous: $e);
        }

        try {
            $fingerprint = new IdempotencyFingerprint(hash: $fingerprintHash);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidRecordRowException(message: sprintf('Invalid fingerprint in DB row: %s', $e->getMessage()), code: $e->getCode(), previous: $e);
        }

        $headers = $this->extractHeaders(row: $row);

        $expiresAtDate = $this->parseExpiresAt(expiresAt: $expiresAt);

        return IdempotencyRecord::restore(
            key: $key,
            fingerprint: $fingerprint,
            response: new IdempotencyResponse(
                statusCode: $statusCode,
                headers: $headers,
                body: $body,
            ),
            expiresAt: $expiresAtDate,
        );
    }

    /**
     * A row written before the `body_encoding` column existed has no such key;
     * such a body was stored verbatim, so the missing column reads as plain.
     *
     * @param array<array-key, mixed> $row
     */
    private function decodeBody(array $row): string
    {
        $body = $this->extractString(row: $row, column: 'body');
        $encoding = $row['body_encoding'] ?? self::ENCODING_PLAIN;

        if ($encoding === self::ENCODING_PLAIN) {
            return $body;
        }

        if ($encoding !== self::ENCODING_BASE64) {
            throw new InvalidRecordRowException(
                message: sprintf(
                    'Unknown "body_encoding" in idempotency record row: %s',
                    var_export($encoding, return: true),
                ),
            );
        }

        $decoded = base64_decode($body, strict: true);

        if ($decoded === false) {
            throw new InvalidRecordRowException(
                message: 'Invalid base64 in column "body" of idempotency record row',
            );
        }

        return $decoded;
    }

    /**
     * @return array<string, list<string>>
     */
    private function extractHeaders(array $row): array
    {
        if (!isset($row['headers'])) {
            throw new InvalidRecordRowException(
                message: 'Missing column "headers" in idempotency record row',
            );
        }

        if (\is_string($row['headers'])) {
            if ($row['headers'] === '') {
                return [];
            }

            try {
                return $this->decodeHeaders(
                    headers: json_decode(json: $row['headers'], associative: true, flags: JSON_THROW_ON_ERROR),
                );
            } catch (\JsonException $e) {
                throw new InvalidRecordRowException(message: sprintf('Invalid "headers" JSON: %s', $e->getMessage()), code: $e->getCode(), previous: $e);
            }
        }

        if (\is_array($row['headers'])) {
            return $this->decodeHeaders(headers: $row['headers']);
        }

        throw new InvalidRecordRowException(
            message: sprintf(
                'Invalid column "headers" in idempotency record row: expected string or array, got %s',
                get_debug_type($row['headers']),
            ),
        );
    }

    /**
     * Plain headers, or `["base64", headers]` for the ones JSON cannot hold.
     *
     * @return array<string, list<string>>
     */
    private function decodeHeaders(mixed $headers): array
    {
        if (!\is_array($headers) || !array_is_list($headers) || ($headers[0] ?? null) !== self::ENCODING_BASE64) {
            return $this->validateHeaders(headers: $headers);
        }

        return array_map(
            fn(array $values): array => array_map($this->decodeHeaderValue(...), $values),
            $this->validateHeaders(headers: $headers[1] ?? null),
        );
    }

    private function decodeHeaderValue(string $value): string
    {
        $decoded = base64_decode($value, strict: true);

        if ($decoded === false) {
            throw new InvalidRecordRowException(message: 'Invalid base64 in column "headers" of idempotency record row');
        }

        return $decoded;
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateHeaders(mixed $headers): array
    {
        if (!\is_array($headers)) {
            throw new InvalidRecordRowException(
                message: sprintf('Invalid "headers": expected array, got %s', get_debug_type($headers)),
            );
        }

        $result = [];

        foreach (array_keys($headers) as $name) {
            if (!\is_string($name)) {
                throw new InvalidRecordRowException(
                    message: sprintf('Invalid header name: expected string, got %s', get_debug_type($name)),
                );
            }

            $result[$name] = $this->validateHeaderValues(name: $name, values: $headers[$name]);
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function validateHeaderValues(string $name, mixed $values): array
    {
        if (!\is_array($values)) {
            throw new InvalidRecordRowException(
                message: sprintf('Invalid header "%s" values: expected array, got %s', $name, get_debug_type($values)),
            );
        }

        $validatedValues = [];

        foreach ($values as $i => $value) {
            if (!\is_string($value)) {
                throw new InvalidRecordRowException(
                    message: sprintf('Invalid header "%s" value at index %d: expected string, got %s', $name, $i, get_debug_type($value)),
                );
            }

            $validatedValues[] = $value;
        }

        return $validatedValues;
    }

    private function parseExpiresAt(string $expiresAt): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($expiresAt, new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            throw new InvalidRecordRowException(message: sprintf('Invalid "expires_at" datetime: %s', $expiresAt), previous: $e);
        }
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function extractString(array $row, string $column): string
    {
        if (!isset($row[$column]) || !\is_string($row[$column])) {
            throw new InvalidRecordRowException(
                message: sprintf('Missing or invalid column "%s" in idempotency record row', $column),
            );
        }

        return $row[$column];
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function extractInt(array $row, string $column): int
    {
        if (!isset($row[$column])) {
            throw new InvalidRecordRowException(
                message: sprintf('Missing or invalid column "%s" in idempotency record row', $column),
            );
        }

        if (\is_int($row[$column])) {
            return $row[$column];
        }

        if (\is_string($row[$column]) && preg_match('/^-?\d+\z/', $row[$column]) === 1) {
            return (int) $row[$column];
        }

        throw new InvalidRecordRowException(
            message: sprintf('Missing or invalid column "%s" in idempotency record row', $column),
        );
    }
}
