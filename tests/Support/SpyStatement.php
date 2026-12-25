<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyPdo\Tests\Support;

/**
 * The statement of {@see SpyPdo}: when the connection plays MySQL, SQLite's
 * "UNIQUE constraint failed" becomes MySQL's error 1062.
 */
final class SpyStatement extends \PDOStatement
{
    private function __construct(
        private readonly bool $asMysql,
    ) {}

    #[\Override]
    public function execute(?array $params = null): bool
    {
        try {
            return parent::execute($params);
        } catch (\PDOException $failure) {
            if ($this->asMysql && str_contains($failure->getMessage(), 'UNIQUE constraint failed')) {
                $failure->errorInfo = ['23000', 1062, 'Duplicate entry for key PRIMARY'];
            }

            throw $failure;
        }
    }
}
