<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Populates `jamaat_members` from JamaatOnline (full HOF + FM roster, Sabeel
 * dues, and per-member Mumineen details) and overlays effective contact details
 * from thalilist onto HOF rows only.
 *
 * Manual/admin-triggered: never runs on a cron and never writes JSON snapshots.
 * Rows with origin='local' (admin-created non-JamaatOnline records) are never
 * updated or deactivated here.
 */
final class JamaatMembersSync
{
    private const LOCK_NAME = 'jamaat_members_sync';
    private const UPSERT_BATCH = 100;
    private const DETAIL_BATCH = 20;

    /** @var callable|null */
    private $log;

    public function __construct(
        private \PDO $db,
        private JamaatOnlineClient $client,
        ?callable $log = null
    ) {
        $this->log = $log;
    }

    /**
     * @return array{roster: int, dueRows: int, details: int, thalilist: int, upserted: int, deactivated: int, contactsOverlaid: int}
     */
    public function sync(): array
    {
        if (!$this->acquireLock()) {
            throw new \RuntimeException('Another member sync is already running.');
        }

        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        try {
            $this->client->login();

            $roster = $this->client->getSabeelMemberRoster('', '');
            $dueRows = $this->client->getSabeelDueReport('', '');
            if ($roster === []) {
                throw new \RuntimeException('JamaatOnline returned an empty member roster; aborting sync.');
            }

            // getSabeelMemberRoster() dedupes by MemberID, but the same ITS can
            // appear under more than one ID; keep one MemberID per ITS.
            $idsByIts = [];
            $nameByIts = [];
            foreach ($roster as $memberId => $member) {
                $its = trim((string) ($member['itsNo'] ?? ''));
                if ($its === '' || isset($idsByIts[$its])) {
                    continue;
                }
                $idsByIts[$its] = (int) $memberId;
                $nameByIts[$its] = trim((string) ($member['fullName'] ?? ''));
            }

            $sabeelByIts = [];
            foreach ($dueRows as $row) {
                $its = trim((string) ($row['itsNo'] ?? ''));
                $sabeel = trim((string) ($row['sabeelNo'] ?? ''));
                if ($its === '' || $sabeel === '') {
                    continue;
                }
                if (!isset($sabeelByIts[$its])) {
                    $sabeelByIts[$its] = [
                        'sabeelNo' => $sabeel,
                        'mohallaName' => trim((string) ($row['mohallaName'] ?? '')),
                    ];
                }
            }

            // Per-member details for every ITS (HOF and FM), fetched in chunks
            // so each curlMany() batch stays bounded.
            $detailsByIts = [];
            $itsByMemberId = array_flip($idsByIts);
            $allIds = array_values($idsByIts);
            $failedIts = [];
            foreach (array_chunk($allIds, self::DETAIL_BATCH) as $chunk) {
                $details = null;
                for ($attempt = 1; $attempt <= 2; $attempt++) {
                    try {
                        $details = $this->client->getMumineenDetails($chunk);
                        break;
                    } catch (\Throwable $e) {
                        if ($attempt === 2) {
                            $this->emit('Detail batch failed, preserving existing rows: ' . $e->getMessage());
                        } else {
                            sleep(2);
                        }
                    }
                }
                if ($details === null) {
                    foreach ($chunk as $memberId) {
                        $its = $itsByMemberId[(int) $memberId] ?? null;
                        if ($its !== null) {
                            $failedIts[$its] = true;
                        }
                    }
                    continue;
                }
                foreach ($details as $memberId => $detail) {
                    $its = $itsByMemberId[(int) $memberId] ?? null;
                    if ($its !== null) {
                        $detailsByIts[$its] = $detail;
                    }
                }
                $this->emit('Fetched details for ' . count($detailsByIts) . ' / ' . count($idsByIts) . ' members');
            }
            if (count($failedIts) > (int) (count($idsByIts) * 0.1)) {
                throw new \RuntimeException('Too many detail batches failed; aborting sync to protect existing contacts.');
            }

            // Preserve household links and HOF flags already known to the DB
            // (JamaatOnline details do not expose a HOF ITS field).
            $existingHouseholds = [];
            foreach ($this->db->query('SELECT `its_no`, `hof_its`, `member_type` FROM `jamaat_members`')
                ->fetchAll(\PDO::FETCH_ASSOC) as $row
            ) {
                $existingHouseholds[(string) $row['its_no']] = $row;
            }

            $summary = [
                'roster' => count($idsByIts),
                'dueRows' => count($dueRows),
                'details' => count($detailsByIts),
                'skippedDetails' => count($failedIts),
                'upserted' => 0,
                'deactivated' => 0,
                'contactsOverlaid' => 0,
            ];

            $this->db->beginTransaction();

            $this->createStagingTable();
            $this->fillStagingTable(array_keys($idsByIts));

            $rows = [];
            foreach ($idsByIts as $its => $memberId) {
                if (isset($failedIts[$its])) {
                    continue;
                }
                $detail = $detailsByIts[$its] ?? [];
                $sabeel = $sabeelByIts[$its] ?? null;
                $existing = $existingHouseholds[$its] ?? null;
                $hofIts = $this->pick($detail, ['hofits', 'hofitsno', 'hofitsnumber', 'headoffamilyits', 'hofid']);
                if ($hofIts === '' && $existing !== null) {
                    $hofIts = trim((string) $existing['hof_its']);
                }
                $isHof = $sabeel !== null
                    || $hofIts === $its
                    || ($existing !== null && $existing['member_type'] === 'HOF');

                $fullName = $this->pick($detail, ['fullname', 'name']);
                if ($fullName === '') {
                    $fullName = $nameByIts[$its];
                }

                $rows[] = [
                    'its_no' => $its,
                    'hof_its' => $isHof ? $its : $hofIts,
                    'member_type' => $isHof ? 'HOF' : 'FM',
                    'full_name' => $fullName,
                    'gender' => $this->nullable($this->pick($detail, ['gender', 'sex'])),
                    'date_of_birth' => $this->nullable($this->pick($detail, ['dateofbirth', 'dob', 'birthdate'])),
                    'age' => $this->nullableInt($this->pick($detail, ['age'])),
                    'mohalla_name' => $sabeel['mohallaName'] ?? '',
                    'sabeel_no' => $sabeel['sabeelNo'] ?? '',
                    'email' => $this->pick($detail, ['email', 'emailid', 'emailaddress']),
                    'mobile' => $this->pick($detail, ['mobile', 'mobileno', 'mobilephone', 'phone', 'contactno', 'contact']),
                    'address' => $this->pick($detail, ['address', 'fulladdress', 'residentialaddress', 'presentaddress']),
                ];
            }

            foreach (array_chunk($rows, self::UPSERT_BATCH) as $batch) {
                $summary['upserted'] += $this->upsertBatch($batch);
            }

            $summary['deactivated'] = $this->deactivateMissing();
            $summary['contactsOverlaid'] = $this->overlayThalilistContacts();

            $this->db->commit();

            return $summary;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        } finally {
            $this->releaseLock();
        }
    }

    private function createStagingTable(): void
    {
        $this->db->exec('DROP TEMPORARY TABLE IF EXISTS `tmp_jamaat_members_sync`');
        $this->db->exec(
            'CREATE TEMPORARY TABLE `tmp_jamaat_members_sync` ('
            . '`its_no` VARCHAR(20) NOT NULL PRIMARY KEY'
            . ') ENGINE=MEMORY'
        );
    }

    /** @param string[] $itsNos */
    private function fillStagingTable(array $itsNos): void
    {
        $stmt = $this->db->prepare('INSERT IGNORE INTO `tmp_jamaat_members_sync` (`its_no`) VALUES (?)');
        foreach ($itsNos as $its) {
            $stmt->execute([$its]);
        }
    }

    /** @param array<int, array<string, mixed>> $batch */
    private function upsertBatch(array $batch): int
    {
        $columns = array_keys($batch[0]);
        $quoted = array_map(static fn (string $c): string => '`' . $c . '`', $columns);
        $placeholders = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
        $values = implode(',', array_fill(0, count($batch), $placeholders));

        // origin='local' rows are admin-owned: keep their local identity fields.
        $updates = [];
        foreach ($columns as $c) {
            if ($c === 'its_no') {
                continue;
            }
            $updates[] = "`{$c}` = IF(`origin` = 'local', `{$c}`, VALUES(`{$c}`))";
        }
        $updates[] = "`is_active` = IF(`origin` = 'local', `is_active`, 1)";

        $sql = 'INSERT INTO `jamaat_members` (' . implode(',', $quoted) . ') VALUES ' . $values
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);

        $params = [];
        foreach ($batch as $row) {
            foreach ($columns as $c) {
                $params[] = $row[$c];
            }
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        // ON DUPLICATE KEY UPDATE counts an update as 2 affected rows;
        // report a conservative count of processed ITS numbers.
        return count($batch);
    }

    private function deactivateMissing(): int
    {
        return $this->db->exec(
            'UPDATE `jamaat_members` `m` LEFT JOIN `tmp_jamaat_members_sync` `s` '
            . 'ON `m`.`its_no` = `s`.`its_no` '
            . "SET `m`.`is_active` = 0 WHERE `m`.`origin` = 'jamaat' AND `s`.`its_no` IS NULL"
        );
    }

    private function overlayThalilistContacts(): int
    {
        $set = "`m`.`email` = `t`.`Email_ID`, "
            . "`m`.`semail` = `t`.`SEmail_ID`, "
            . "`m`.`mobile` = `t`.`CONTACT`, "
            . "`m`.`whatsapp` = `t`.`WhatsApp`, "
            . "`m`.`address` = COALESCE(NULLIF(TRIM(`t`.`Full_Address`), ''), "
            . "CONCAT_WS(', ', NULLIF(TRIM(`t`.`wingflat`), ''), NULLIF(TRIM(`t`.`society`), ''))), "
            . "`m`.`wingflat` = `t`.`wingflat`, "
            . "`m`.`society` = `t`.`society`, "
            . "`m`.`sector` = COALESCE(NULLIF(TRIM(`t`.`sector`), ''), `m`.`sector`), "
            . "`m`.`subsector` = COALESCE(NULLIF(TRIM(`t`.`subsector`), ''), `m`.`subsector`)";

        // Primary match: ITS_No on a HOF row.
        $byIts = $this->db->exec(
            "UPDATE `jamaat_members` `m` INNER JOIN `thalilist` `t` ON `t`.`ITS_No` = `m`.`its_no` "
            . "SET {$set} WHERE `m`.`member_type` = 'HOF'"
        );

        // Fallback match: Sabeel/Thali number, only when no ITS match exists.
        $byThali = $this->db->exec(
            "UPDATE `jamaat_members` `m` INNER JOIN `thalilist` `t` ON `t`.`Thali` = `m`.`sabeel_no` "
            . 'LEFT JOIN `thalilist` `t2` ON `t2`.`ITS_No` = `m`.`its_no` '
            . "SET {$set} WHERE `m`.`member_type` = 'HOF' AND `m`.`sabeel_no` <> '' AND `t2`.`ITS_No` IS NULL"
        );

        return $byIts + $byThali;
    }

    private function acquireLock(): bool
    {
        $stmt = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([self::LOCK_NAME]);

        return (int) $stmt->fetchColumn() === 1;
    }

    private function releaseLock(): void
    {
        try {
            $stmt = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([self::LOCK_NAME]);
        } catch (\Throwable $e) {
            // Lock also releases when the connection closes.
        }
    }

    /** @param array<string, string> $detail */
    private function pick(array $detail, array $candidates): string
    {
        foreach ($candidates as $key) {
            $value = trim((string) ($detail[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    private function nullableInt(string $value): ?int
    {
        return preg_match('/^\d+$/', $value) ? (int) $value : null;
    }

    private function emit(string $message): void
    {
        if ($this->log !== null) {
            ($this->log)($message);
        }
    }
}
