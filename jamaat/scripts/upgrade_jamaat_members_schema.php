<?php

declare(strict_types=1);

/**
 * One-time migration of `jamaat_members` from the earlier draft schema to the
 * final single-source-of-truth schema (see migrations/001_create_jamaat_members.sql).
 * Safe to re-run: every ALTER is guarded by a column check, and one-time seeds
 * only fill empty columns.
 *
 * Usage: php jamaat/scripts/upgrade_jamaat_members_schema.php
 */

set_time_limit(0);

require __DIR__ . '/../../fmb/vendor/autoload.php';
require_once __DIR__ . '/../../fmb/users/connection.php';

use JamaatReport\JamaatOnlineClient;

$db = new \PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);

$columnsOf = static function (\PDO $db, string $table): array {
    $cols = [];
    foreach ($db->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $cols[strtolower((string) $row['Field'])] = $row;
    }
    return $cols;
};

$tables = $db->query("SHOW TABLES LIKE 'jamaat_members'")->fetchColumn();
if ($tables === false) {
    $sql = file_get_contents(__DIR__ . '/../migrations/001_create_jamaat_members.sql');
    if ($sql === false) {
        fwrite(STDERR, "Could not read 001_create_jamaat_members.sql\n");
        exit(1);
    }
    $db->exec($sql);
    echo "Created jamaat_members from 001_create_jamaat_members.sql\n";
}

$columns = $columnsOf($db, 'jamaat_members');

$drop = [
    'jamaat_member_id', 'jamaat_email', 'jamaat_mobile', 'jamaat_address',
    'contact_source', 'contact_matched_by', 'matched_thalilist_its',
    'jamaat_synced_at', 'contact_synced_at', 'last_seen_at',
    'sabeel_type', 'photo_pending',
];
foreach ($drop as $col) {
    if (isset($columns[$col])) {
        $db->exec('ALTER TABLE `jamaat_members` DROP COLUMN `' . $col . '`');
        echo "Dropped column $col\n";
    }
}

$add = [
    'semail' => "VARCHAR(190) NOT NULL DEFAULT '' COMMENT 'Secondary email from thalilist.SEmail_ID'",
    'wingflat' => "VARCHAR(120) NOT NULL DEFAULT ''",
    'society' => "VARCHAR(120) NOT NULL DEFAULT ''",
    'mohallah' => "VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'ITS classification: Kalimi / Other'",
    'misaq' => "VARCHAR(20) NOT NULL DEFAULT ''",
    'sector' => "VARCHAR(120) NOT NULL DEFAULT ''",
    'subsector' => "VARCHAR(120) NOT NULL DEFAULT ''",
    'shehrullah' => "ENUM('Y','N') NOT NULL DEFAULT 'N'",
];
foreach ($add as $col => $definition) {
    if (!isset($columns[$col])) {
        $db->exec('ALTER TABLE `jamaat_members` ADD COLUMN `' . $col . '` ' . $definition);
        echo "Added column $col\n";
    }
}

// One-time overlay of thalilist-only contact columns onto HOF rows.
$set = "`m`.`semail` = `t`.`SEmail_ID`, `m`.`wingflat` = `t`.`wingflat`, `m`.`society` = `t`.`society`";
$byIts = $db->exec(
    "UPDATE `jamaat_members` `m` INNER JOIN `thalilist` `t` ON `t`.`ITS_No` = `m`.`its_no` "
    . "SET {$set} WHERE `m`.`member_type` = 'HOF'"
);
$byThali = $db->exec(
    "UPDATE `jamaat_members` `m` INNER JOIN `thalilist` `t` ON `t`.`Thali` = `m`.`sabeel_no` "
    . 'LEFT JOIN `thalilist` `t2` ON `t2`.`ITS_No` = `m`.`its_no` '
    . "SET {$set} WHERE `m`.`member_type` = 'HOF' AND `m`.`sabeel_no` <> '' AND `t2`.`ITS_No` IS NULL"
);
echo "Seeded thalilist semail/wingflat/society on " . ($byIts + $byThali) . " HOF rows\n";

// One-time fill of ITS-only attributes from the existing its_data table, which
// is no longer maintained via upload screens. Only fills empty columns.
if ($db->query("SHOW TABLES LIKE 'its_data'")->fetchColumn() !== false) {
    $n = $db->exec(
        "UPDATE `jamaat_members` `m` INNER JOIN `its_data` `d` ON `d`.`its_id` = `m`.`its_no` SET "
        . "`m`.`mohallah` = IF(`m`.`mohallah` = '', `d`.`mohallah`, `m`.`mohallah`), "
        . "`m`.`misaq` = IF(`m`.`misaq` = '', `d`.`misaq`, `m`.`misaq`), "
        . "`m`.`sector` = IF(`m`.`sector` = '', `d`.`sector`, `m`.`sector`), "
        . "`m`.`subsector` = IF(`m`.`subsector` = '', `d`.`subsector`, `m`.`subsector`), "
        . "`m`.`shehrullah` = IF(`m`.`shehrullah` = 'N' AND `d`.`shehrullah` <> '', `d`.`shehrullah`, `m`.`shehrullah`), "
        . "`m`.`hof_its` = IF(`m`.`hof_its` = '', `d`.`hof_id`, `m`.`hof_its`)"
    );
    echo "Seeded ITS-only attributes on $n rows from its_data\n";
}

// Safety net: legacy ITS-only rows that JamaatOnline does not know about must
// not be deactivated by the sync. Mark them origin='local'.
try {
    $config = require __DIR__ . '/../config/config.php';
    $jo = $config['jamaatonline'];
    $client = new JamaatOnlineClient($jo['base_url'], $jo['username'], $jo['password']);
    $client->login();
    $roster = $client->getSabeelMemberRoster('', '');
    $rosterIts = [];
    foreach ($roster as $member) {
        $its = trim((string) ($member['itsNo'] ?? ''));
        if ($its !== '') {
            $rosterIts[] = $db->quote($its);
        }
    }
    if ($rosterIts !== []) {
        $n = $db->exec(
            "UPDATE `jamaat_members` SET `origin` = 'local' "
            . "WHERE `origin` = 'jamaat' AND `its_no` NOT IN (" . implode(',', $rosterIts) . ')'
        );
        echo "Marked $n legacy non-JamaatOnline rows as origin='local'\n";
    }
} catch (\Throwable $e) {
    echo "WARNING: could not classify legacy rows (offline?): " . $e->getMessage() . "\n";
}

echo "Schema upgrade complete.\n";
