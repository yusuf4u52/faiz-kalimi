<?php

declare(strict_types=1);

/**
 * Apply every pending SQL file in jamaat/migrations/ and print the result.
 * Safe to re-run; already-applied migrations are skipped.
 *
 * Usage: php jamaat/scripts/migrate.php
 */

set_time_limit(0);

require __DIR__ . '/../../fmb/vendor/autoload.php';
require_once __DIR__ . '/../../fmb/users/connection.php';

use JamaatReport\DatabaseMigrator;

$db = new \PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);

$applied = DatabaseMigrator::run($db);

if ($applied === []) {
    echo "No pending migrations.\n";
} else {
    foreach ($applied as $migration) {
        echo "Applied: {$migration}\n";
    }
}

echo "jamaat_migrations:\n";
foreach ($db->query('SELECT `migration`, `applied_at` FROM `jamaat_migrations` ORDER BY `migration`') as $row) {
    echo '  ' . $row['migration'] . ' (applied ' . $row['applied_at'] . ")\n";
}
