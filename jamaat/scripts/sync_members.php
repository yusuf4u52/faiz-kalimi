<?php

declare(strict_types=1);

/**
 * Manual CLI sync for jamaat_members (JamaatOnline roster + thalilist contacts).
 *
 * Usage: php jamaat/scripts/sync_members.php
 */

set_time_limit(0);

require __DIR__ . '/../../fmb/vendor/autoload.php';
require_once __DIR__ . '/../../fmb/users/connection.php';

use JamaatReport\JamaatMembersSync;
use JamaatReport\JamaatOnlineClient;

$config = require __DIR__ . '/../config/config.php';
$jo = $config['jamaatonline'];

$db = new \PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$db->exec('SET SESSION wait_timeout = 600');

JamaatReport\DatabaseMigrator::runOnce($db);

$started = microtime(true);
try {
    $client = new JamaatOnlineClient($jo['base_url'], $jo['username'], $jo['password']);
    $sync = new JamaatMembersSync($db, $client, static function (string $message): void {
        echo $message . "\n";
    });
    $summary = $sync->sync();
    echo 'Sync complete in ' . round(microtime(true) - $started, 1) . "s: "
        . json_encode($summary) . "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, '[sync_members] Failed: ' . $e->getMessage() . "\n");
    exit(1);
}
