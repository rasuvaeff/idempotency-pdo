<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Benchmarks;

use Rasuvaeff\IdempotencyPdo\Internal\RecordRowMapper;
use Testo\Bench;

final class RecordRowMapperBench
{
    #[Bench(
        callables: [
            'base64' => [self::class, 'mapBase64'],
        ],
        calls: 1_000,
        iterations: 10,
    )]
    public static function mapPlain(): mixed
    {
        return (new RecordRowMapper())->map([
            'key' => 'payment-42',
            'fingerprint' => '239f59ed55e737c77147cf55ad0c1b030b6d7ee748a7426952f9b852d5a935e5',
            'status_code' => 201,
            'headers' => '{"Content-Type":["application/json"],"Location":["/payments/42"]}',
            'body' => '{"id":42,"status":"captured","amount":500}',
            'body_encoding' => 'plain',
            'expires_at' => '2026-01-02 00:00:00',
            'claimed' => 0,
        ]);
    }

    public static function mapBase64(): mixed
    {
        return (new RecordRowMapper())->map([
            'key' => 'export-7',
            'fingerprint' => '239f59ed55e737c77147cf55ad0c1b030b6d7ee748a7426952f9b852d5a935e5',
            'status_code' => '200',
            'headers' => '{"Content-Type":["application/octet-stream"]}',
            'body' => 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8gISIjJCUmJygpKissLS4vMDEyMzQ1Njc4OTo7PD0+Pw==',
            'body_encoding' => 'base64',
            'expires_at' => '2026-01-02 00:00:00',
            'claimed' => false,
        ]);
    }
}
