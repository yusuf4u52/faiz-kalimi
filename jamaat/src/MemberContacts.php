<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Reads effective HOF contacts from the single source of truth (`jamaat_members`).
 * Used by the Sabeel statement viewer and mailer instead of JamaatOnline's
 * GetMumineenDetailByID or any JSON snapshot.
 */
final class MemberContacts
{
    public static function connection(): \PDO
    {
        if (!defined('DB_HOST') || !defined('DB_NAME') || !defined('DB_USER')) {
            throw new \RuntimeException('Database constants (DB_HOST/DB_NAME/DB_USER) are not defined.');
        }

        $pdo = new \PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            defined('DB_PASS') ? DB_PASS : '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );

        try {
            DatabaseMigrator::runOnce($pdo);
        } catch (\Throwable $e) {
            error_log('[MemberContacts] Schema migration failed: ' . $e->getMessage());
        }

        return $pdo;
    }

    /**
     * @param string[] $itsNos
     * @return array<string, array{fullname: string, email: string, mobile: string, address: string}>
     */
    public static function byIts(\PDO $db, array $itsNos): array
    {
        $itsNos = array_values(array_unique(array_filter(
            array_map('strval', $itsNos),
            static fn (string $its): bool => $its !== ''
        )));
        if ($itsNos === []) {
            return [];
        }

        $contacts = [];
        try {
            $placeholders = implode(',', array_fill(0, count($itsNos), '?'));
            $stmt = $db->prepare(
                'SELECT `its_no`, `full_name`, `email`, `mobile`, `address` '
                . "FROM `jamaat_members` WHERE `its_no` IN ({$placeholders})"
            );
            $stmt->execute($itsNos);

            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $contacts[(string) $row['its_no']] = [
                    'fullname' => (string) $row['full_name'],
                    'email' => (string) $row['email'],
                    'mobile' => (string) $row['mobile'],
                    'address' => (string) $row['address'],
                ];
            }
        } catch (\Throwable $e) {
            error_log('[MemberContacts] jamaat_members lookup failed: ' . $e->getMessage());
        }

        return $contacts;
    }

    /** @return array{fullname: string, email: string, mobile: string, address: string} */
    public static function forIts(\PDO $db, string $itsNo): array
    {
        return self::byIts($db, [$itsNo])[$itsNo] ?? [
            'fullname' => '', 'email' => '', 'mobile' => '', 'address' => '',
        ];
    }
}
