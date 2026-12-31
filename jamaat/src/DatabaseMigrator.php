<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Applies the SQL files in jamaat/migrations/ once each and records them in
 * `jamaat_migrations`. Safe to call on every request: already-applied
 * migrations are skipped, and a MySQL advisory lock prevents concurrent
 * requests from racing to apply the same file.
 */
final class DatabaseMigrator
{
    private static bool $ranThisRequest = false;

    /**
     * Run pending migrations at most once per PHP request.
     *
     * @return string[] Names of migrations applied.
     */
    public static function runOnce(\PDO $db): array
    {
        if (self::$ranThisRequest) {
            return [];
        }
        self::$ranThisRequest = true;

        return self::run($db);
    }

    /**
     * Apply all pending .sql migrations in filename order.
     *
     * @return string[] Names of migrations applied.
     */
    public static function run(\PDO $db, ?string $directory = null): array
    {
        $directory ??= __DIR__ . '/../migrations';
        $directory = rtrim($directory, '/\\');

        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $lockName = 'jamaat_migrations_' . (defined('DB_NAME') ? DB_NAME : 'default');
        $lock = $db->prepare('SELECT GET_LOCK(?, 15)');
        $lock->execute([$lockName]);
        $locked = (int) $lock->fetchColumn();
        $lock->closeCursor();

        if ($locked !== 1) {
            throw new \RuntimeException('Could not acquire the database migration lock.');
        }

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS `jamaat_migrations` ('
                . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, '
                . '`migration` VARCHAR(255) NOT NULL, '
                . '`checksum` CHAR(64) NOT NULL DEFAULT \'\', '
                . '`applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
                . 'PRIMARY KEY (`id`), '
                . 'UNIQUE KEY `uq_jamaat_migrations_name` (`migration`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            $applied = array_flip(array_map(
                'strval',
                $db->query('SELECT `migration` FROM `jamaat_migrations`')->fetchAll(\PDO::FETCH_COLUMN)
            ));

            $files = glob($directory . DIRECTORY_SEPARATOR . '*.sql');
            if ($files === false) {
                throw new \RuntimeException("Could not read migrations directory: {$directory}");
            }
            sort($files, SORT_STRING);

            $newlyApplied = [];
            $record = $db->prepare(
                'INSERT INTO `jamaat_migrations` (`migration`, `checksum`) VALUES (?, ?) '
                . 'ON DUPLICATE KEY UPDATE `checksum` = VALUES(`checksum`)'
            );

            foreach ($files as $file) {
                $name = basename($file);
                if (isset($applied[$name])) {
                    continue;
                }

                $sql = file_get_contents($file);
                if ($sql === false) {
                    throw new \RuntimeException("Could not read migration file: {$file}");
                }

                $db->exec($sql);
                $record->execute([$name, hash('sha256', $sql)]);
                $newlyApplied[] = $name;
            }

            return $newlyApplied;
        } finally {
            try {
                $release = $db->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$lockName]);
            } catch (\Throwable $e) {
                // The lock is also released automatically when the connection closes.
            }
        }
    }
}
