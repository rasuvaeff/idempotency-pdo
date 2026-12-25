<?php

declare(strict_types=1);

/**
 * Prints the DDL of the table of idempotency keys for every supported
 * database, ready to paste into a migration.
 *
 * Usage: php examples/schema.php [table]
 */

use Rasuvaeff\IdempotencyPdo\IdempotencySchema;

require dirname(__DIR__) . '/vendor/autoload.php';

$table = $argv[1] ?? 'idempotency_keys';

foreach (['sqlite' => 'SQLite', 'mysql' => 'MySQL and MariaDB', 'pgsql' => 'PostgreSQL'] as $driver => $title) {
    echo "-- {$title}\n";

    foreach (IdempotencySchema::forDriver($driver, $table) as $statement) {
        echo $statement, ";\n";
    }

    echo "\n";
}
