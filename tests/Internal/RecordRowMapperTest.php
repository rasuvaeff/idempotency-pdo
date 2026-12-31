<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Tests\Internal;

use Rasuvaeff\IdempotencyPdo\Exception\InvalidRecordRowException;
use Rasuvaeff\IdempotencyPdo\Internal\RecordRowMapper;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(RecordRowMapper::class)]
#[Covers(InvalidRecordRowException::class)]
final class RecordRowMapperTest
{
    private RecordRowMapper $mapper;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->mapper = new RecordRowMapper();
    }

    public function mapsRowWithNativeTypes(): void
    {
        $record = $this->mapper->map($this->row());

        Assert::same($record->key->value, 'order-123');
        Assert::same($record->fingerprint->hash, 'abc123hash');
        Assert::same($record->response->statusCode, 200);
        Assert::same($record->response->body, '{"status":"ok"}');
        Assert::same($record->response->headers, ['Content-Type' => ['application/json']]);
        Assert::same($record->expiresAt->format('Y-m-d H:i:s'), '2026-06-12 12:00:00');
    }

    public function mapsRowWithJsonHeaders(): void
    {
        $row = $this->row(headers: '{"X-Custom":["val1","val2"]}');

        $record = $this->mapper->map($row);

        Assert::same($record->response->headers, ['X-Custom' => ['val1', 'val2']]);
    }

    public function mapsRowWithEmptyStringHeaders(): void
    {
        $row = $this->row(headers: '');

        $record = $this->mapper->map($row);

        Assert::same($record->response->headers, []);
    }

    public function mapsRowWithEmptyJsonObjectHeaders(): void
    {
        $row = $this->row(headers: '{}');

        $record = $this->mapper->map($row);

        Assert::same($record->response->headers, []);
    }

    public function mapsRowWithBase64Headers(): void
    {
        $record = $this->mapper->map($this->row(headers: '["base64",{"X-File":["Y2Fm6Q==","YQ=="]}]'));

        Assert::same($record->response->headers, ['X-File' => ["caf\xE9", 'a']]);
    }

    public function mapsRowWithNativeArrayHeaders(): void
    {
        $row = $this->row(headers: ['Content-Type' => ['text/html']]);

        $record = $this->mapper->map($row);

        Assert::same($record->response->headers, ['Content-Type' => ['text/html']]);
    }

    public function mapsRowWithStatusCodeAsString(): void
    {
        $row = $this->row(statusCode: '201');

        $record = $this->mapper->map($row);

        Assert::same($record->response->statusCode, 201);
    }

    public function mapsRowWithMultipleHeaderNames(): void
    {
        $row = $this->row(headers: [
            'Content-Type' => ['application/json'],
            'X-Request-Id' => ['req-1'],
        ]);

        $record = $this->mapper->map($row);

        Assert::same($record->response->headers, [
            'Content-Type' => ['application/json'],
            'X-Request-Id' => ['req-1'],
        ]);
    }

    public function throwsExactMessageOnMissingHeadersColumn(): void
    {
        $row = self::without($this->row(), 'headers');

        try {
            $this->mapper->map($row);
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::same($e->getMessage(), 'Missing column "headers" in idempotency record row');
        }
    }

    public function throwsExactMessageOnMissingStatusCode(): void
    {
        // Pins that the isset guard and the format-mismatch fallback in
        // extractInt() deliberately share this exact wording — see
        // infection.json5 (RecordRowMapper.php:188 equivalent mutant note).
        $row = self::without($this->row(), 'status_code');

        try {
            $this->mapper->map($row);
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::same($e->getMessage(), 'Missing or invalid column "status_code" in idempotency record row');
        }
    }

    public function throwsExactMessageOnMalformedHeadersJson(): void
    {
        $row = $this->row(headers: 'not-json');

        $jsonMessage = null;

        try {
            json_decode(json: 'not-json', associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $jsonException) {
            $jsonMessage = $jsonException->getMessage();
        }

        Assert::notNull($jsonMessage);

        try {
            $this->mapper->map($row);
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::same($e->getMessage(), sprintf('Invalid "headers" JSON: %s', $jsonMessage));
        }
    }

    public static function invalidRowProvider(): iterable
    {
        $base = [
            'key' => 'order-123',
            'fingerprint' => 'abc123hash',
            'status_code' => 200,
            'headers' => '{}',
            'body' => 'ok',
            'expires_at' => '2026-06-12 12:00:00',
        ];

        yield 'missing key' => [self::without($base, 'key'), 'key'];
        yield 'non-string key' => [['key' => 123] + $base, 'key'];
        yield 'missing fingerprint' => [self::without($base, 'fingerprint'), 'fingerprint'];
        yield 'non-string fingerprint' => [['fingerprint' => 123] + $base, 'fingerprint'];
        yield 'missing status_code' => [self::without($base, 'status_code'), 'status_code'];
        yield 'non-numeric status_code' => [['status_code' => 'abc'] + $base, 'status_code'];
        yield 'status_code with trailing junk' => [['status_code' => '12x'] + $base, 'status_code'];
        yield 'status_code with leading junk' => [['status_code' => 'x12'] + $base, 'status_code'];
        yield 'headers native non-string name' => [['headers' => [0 => ['v']]] + $base, 'header name'];
        yield 'headers value not array' => [['headers' => ['X' => 'str']] + $base, 'values'];
        yield 'missing headers' => [self::without($base, 'headers'), 'headers'];
        yield 'invalid headers type' => [['headers' => 123] + $base, 'headers'];
        yield 'malformed headers json' => [['headers' => 'not-json'] + $base, 'headers'];
        yield 'headers json not array' => [['headers' => '"string"'] + $base, 'headers'];
        yield 'headers native non-string value' => [['headers' => ['X' => [123]]] + $base, 'header "X" value'];
        yield 'headers a list of something else' => [['headers' => '["gzip",{"X":["YQ=="]}]'] + $base, 'header name'];
        yield 'headers base64 without the headers' => [['headers' => '["base64"]'] + $base, 'expected array'];
        yield 'headers base64 with a broken value' => [['headers' => '["base64",{"X":["%%%"]}]'] + $base, 'Invalid base64 in column "headers"'];
        yield 'headers base64 with a value of another type' => [['headers' => '["base64",{"X":[1]}]'] + $base, 'header "X" value'];
        yield 'missing body' => [self::without($base, 'body'), 'body'];
        yield 'non-string body' => [['body' => 123] + $base, 'body'];
        yield 'missing expires_at' => [self::without($base, 'expires_at'), 'expires_at'];
        yield 'invalid expires_at' => [['expires_at' => 'not-a-date'] + $base, 'expires_at'];
    }

    #[DataProvider('invalidRowProvider')]
    public function throwsOnInvalidRow(array $row, string $needle): void
    {
        try {
            $this->mapper->map($row);
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::true(preg_match('/' . preg_quote($needle, '/') . '/', $e->getMessage()) === 1);
        }
    }

    public function parsesExpiresAtAsUtc(): void
    {
        $record = $this->mapper->map($this->row(expiresAt: '2026-06-12 12:00:00'));

        Assert::same($record->expiresAt->getTimezone()->getName(), 'UTC');
    }

    public function extractsExpiresAtFromRow(): void
    {
        $expiresAt = $this->mapper->expiresAt($this->row(expiresAt: '2026-06-12 12:00:00'));

        Assert::same($expiresAt->format('Y-m-d H:i:s'), '2026-06-12 12:00:00');
    }

    public function expiresAtThrowsOnMissingColumn(): void
    {
        try {
            $this->mapper->expiresAt(['key' => 'order-123']);
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::true(preg_match('/expires_at/', $e->getMessage()) === 1);
        }
    }

    public function throwsOnInvalidKeyValue(): void
    {
        $row = $this->row(key: '');

        try {
            $this->mapper->map($row);
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::string($e->getMessage())->contains('Invalid key in DB row');
        }
    }

    public function throwsOnAnEmptyFingerprint(): void
    {
        try {
            $this->mapper->map($this->row(fingerprint: ''));
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::same($e->getMessage(), 'Invalid fingerprint in DB row: Fingerprint hash must not be empty');
            Assert::instanceOf($e->getPrevious(), \InvalidArgumentException::class);
        }
    }

    public function readsABodyVerbatimWhenTheEncodingColumnIsMissing(): void
    {
        // a row written before the column existed holds the body as it came
        $record = $this->mapper->map($this->row(body: 'plain text'));

        Assert::same($record->response->body, 'plain text');
    }

    public function readsABodyVerbatimWhenTheEncodingSaysPlain(): void
    {
        $record = $this->mapper->map($this->row(body: 'plain text', bodyEncoding: 'plain'));

        Assert::same($record->response->body, 'plain text');
    }

    public function decodesABase64Body(): void
    {
        $binary = "\x00\xFF\xFEbinary";

        $record = $this->mapper->map(
            $this->row(body: base64_encode($binary), bodyEncoding: 'base64'),
        );

        Assert::same($record->response->body, $binary);
    }

    public function throwsOnUnknownBodyEncoding(): void
    {
        // a value nothing in this package writes means the row was tampered with
        // or written by another version — returning the raw bytes would hand the
        // client a corrupted response body
        try {
            $this->mapper->map($this->row(bodyEncoding: 'gzip'));
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::string($e->getMessage())->contains("'gzip'");
        }
    }

    public function throwsOnNonStringBodyEncoding(): void
    {
        $row = $this->row();
        $row['body_encoding'] = 42;

        try {
            $this->mapper->map($row);
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::string($e->getMessage())->contains('body_encoding');
        }
    }

    public function throwsOnInvalidBase64Body(): void
    {
        try {
            $this->mapper->map($this->row(body: 'not base64!!', bodyEncoding: 'base64'));
            Assert::fail('Expected InvalidRecordRowException');
        } catch (InvalidRecordRowException $e) {
            Assert::string($e->getMessage())->contains('Invalid base64');
        }
    }

    private function row(
        string $key = 'order-123',
        string $fingerprint = 'abc123hash',
        int|string $statusCode = 200,
        array|string $headers = '{"Content-Type":["application/json"]}',
        string $body = '{"status":"ok"}',
        string $expiresAt = '2026-06-12 12:00:00',
        ?string $bodyEncoding = null,
    ): array {
        $row = [
            'key' => $key,
            'fingerprint' => $fingerprint,
            'status_code' => $statusCode,
            'headers' => $headers,
            'body' => $body,
            'expires_at' => $expiresAt,
        ];

        if ($bodyEncoding !== null) {
            $row['body_encoding'] = $bodyEncoding;
        }

        return $row;
    }

    private static function without(array $row, string $column): array
    {
        unset($row[$column]);

        return $row;
    }

    #[DataProvider('flagProvider')]
    public function theClaimedColumnIsReadWhateverTheDriverReturns(mixed $value, bool $expected): void
    {
        Assert::same((new RecordRowMapper())->isClaimed(['claimed' => $value]), $expected);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function flagProvider(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'integer one' => [1, true];
        yield 'integer zero' => [0, false];
        yield 'integer two' => [2, false];
        yield 'string one' => ['1', true];
        yield 'string t' => ['t', true];
        yield 'string true' => ['true', true];
        yield 'string zero' => ['0', false];
        yield 'string f' => ['f', false];
        yield 'null' => [null, false];
        yield 'float one' => [1.0, false];
    }

    public function aRowWithoutTheClaimedColumnIsNotClaimed(): void
    {
        Assert::false((new RecordRowMapper())->isClaimed([]));
    }
}
