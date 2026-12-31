<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Populates `jamaat_members` from JamaatOnline's full Mumineen master grid
 * (ALL HOF + FM, ~2,700 members), Sabeel dues, and overlaid effective contact
 * details from thalilist onto HOF rows only.
 *
 * Manual/admin-triggered: never runs on a cron and never writes JSON snapshots.
 * Rows with origin='local' (admin-created non-JamaatOnline records) are never
 * updated or deleted here.
 */
final class JamaatMembersSync
{
    private const LOCK_NAME = 'jamaat_members_sync';
    private const UPSERT_BATCH = 100;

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
     * @return array{roster: int, dueRows: int, upserted: int, deleted: int, contactsOverlaid: int}
     */
    public function sync(): array
    {
        if (!$this->acquireLock()) {
            throw new \RuntimeException('Another member sync is already running.');
        }

        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        try {
            $this->client->login();
            $years = $this->client->getFiscalYears();
            $this->client->selectFiscalYear(array_key_last($years));

            // Full master grid (HOF + FM), unlike getSabeelMemberRoster() which
            // only lists Sabeel-linked accounts (~1,200).
            $all = $this->client->getMumineenFullList('All');
            if ($all === []) {
                throw new \RuntimeException('JamaatOnline returned an empty Mumineen list; aborting sync.');
            }
            $this->emit('Fetched full Mumineen roster: ' . count($all) . ' members');

            // The grid has no Gender column, so derive it from two filtered POSTs.
            $genderByIts = [];
            foreach ($this->client->getMumineenFullList('M') as $m) {
                $genderByIts[$m['itsNo']] = 'Male';
            }
            foreach ($this->client->getMumineenFullList('F') as $m) {
                $genderByIts[$m['itsNo']] = 'Female';
            }
            $this->emit('Derived gender for ' . count($genderByIts) . ' members');

            $dueRows = $this->client->getSabeelDueReport('', '');
            $sabeelByIts = [];
            foreach ($dueRows as $row) {
                $its = trim((string) ($row['itsNo'] ?? ''));
                $sabeel = trim((string) ($row['sabeelNo'] ?? ''));
                if ($its === '' || $sabeel === '' || isset($sabeelByIts[$its])) {
                    continue;
                }
                $sabeelByIts[$its] = [
                    'sabeelNo' => $sabeel,
                    'mohallaName' => trim((string) ($row['mohallaName'] ?? '')),
                ];
            }

            $summary = [
                'roster' => count($all),
                'dueRows' => count($dueRows),
                'upserted' => 0,
                'deleted' => 0,
                'contactsOverlaid' => 0,
            ];

            $this->db->beginTransaction();

            $this->createStagingTable();
            $this->fillStagingTable(array_column($all, 'itsNo'));

            $batch = [];
            foreach ($all as $member) {
                $its = $member['itsNo'];
                $sabeel = $sabeelByIts[$its] ?? null;
                $isHof = $member['memberType'] === 'HOF' || $sabeel !== null;

                $row = [
                    'its_no' => $its,
                    'hof_its' => $isHof ? $its : $member['hofIts'],
                    'member_type' => $isHof ? 'HOF' : 'FM',
                    'full_name' => $member['fullName'],
                    'gender' => $genderByIts[$its] ?? null,
                    'age' => $member['age'],
                    'mohalla_name' => ($sabeel['mohallaName'] ?? '') !== '' ? $sabeel['mohallaName'] : $member['mohallaName'],
                    'sabeel_no' => $sabeel['sabeelNo'] ?? '',
                    'is_active' => $member['isActive'] ? 1 : 0,
                ];
                // Blank values in the grid must not erase existing contacts.
                $row['mobile'] = $member['mobile'];
                $row['address'] = $member['address'];

                $batch[] = $row;
                if (count($batch) >= self::UPSERT_BATCH) {
                    $summary['upserted'] += $this->upsertBatch($batch);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $summary['upserted'] += $this->upsertBatch($batch);
            }

            // Delete jamaat-owned rows that are no longer in the master roster.
            $summary['deleted'] = $this->deleteMissing();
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
            if ($c === 'its_no' || $c === 'is_active') {
                continue;
            }
            $value = "VALUES(`{$c}`)";
            if ($c === 'mobile' || $c === 'address') {
                $value = "IF({$value} = '', `{$c}`, {$value})";
            }
            $updates[] = "`{$c}` = IF(`origin` = 'local', `{$c}`, {$value})";
        }
        $updates[] = "`is_active` = IF(`origin` = 'local', `is_active`, VALUES(`is_active`))";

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

        return count($batch);
    }

    private function deleteMissing(): int
    {
        return $this->db->exec(
            'DELETE `m` FROM `jamaat_members` `m` LEFT JOIN `tmp_jamaat_members_sync` `s` '
            . 'ON `m`.`its_no` = `s`.`its_no` '
            . "WHERE `m`.`origin` = 'jamaat' AND `s`.`its_no` IS NULL"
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

    private function emit(string $message): void
    {
        if ($this->log !== null) {
            ($this->log)($message);
        }
    }
}
