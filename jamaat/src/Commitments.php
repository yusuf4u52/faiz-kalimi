<?php
declare(strict_types=1);

namespace JamaatReport;

use PDO;
use DomainException;

final class Commitments
{
    // The outer exception row is aliased as x. Only numbered forms count as submitted.
    public const SUBMITTED_SQL = "EXISTS (
        SELECT 1 FROM jamaat_members m
        JOIN kl_shehrullah_takhmeen t ON t.hof_id = COALESCE(NULLIF(m.hof_its, ''), m.its_no)
        WHERE m.sabeel_no = x.sabeel_no AND t.year = x.year AND TRIM(t.form_no) <> ''
    )";

    public const LABELS = [
        'sabeel' => 'Sabeel', 'fmb' => 'FMB', 'ikram' => 'Hoob – Ikram',
        'niyaz' => 'Hoob – Niyaz', 'other' => 'Other Hoob', 'madresa' => 'Madresa',
    ];

    public static function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    }

    public static function status(string $date): string
    {
        $today = self::today();
        return $date < $today ? 'Overdue' : ($date === $today ? 'Due today' : 'Upcoming');
    }

    private static function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new DomainException('Choose a valid commitment date.');
        }
        return $value;
    }

    private static function note(mixed $value): string
    {
        $note = is_string($value) ? trim($value) : '';
        if ($note === '' || mb_strlen($note) > 1000) {
            throw new DomainException('Enter remarks of up to 1,000 characters.');
        }
        return $note;
    }

    public static function pending(PDO $db, string $id, array $dues, bool $fresh): array
    {
        $query = $db->prepare('SELECT * FROM kl_shehrullah_exception_details WHERE exception_id=? AND cleared_at IS NULL');
        $query->execute([$id]);
        $pending = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = $row['category'];
            if ($fresh && isset($dues[$key]) && $dues[$key] <= 0) {
                $db->prepare('UPDATE kl_shehrullah_exception_details SET cleared_at=NOW() WHERE id=? AND cleared_at IS NULL')
                    ->execute([$row['id']]);
            } else {
                $pending[$key] = $row;
            }
        }
        return $pending;
    }

    public static function grant(PDO $db, array $input, string $email, string $sabeel, int $year,
                                 string $id, array $uncovered): void
    {
        $reason = self::note($input['reason'] ?? null);
        $dates = $input['dates'] ?? [];
        if (!is_array($dates) || !$dates || array_diff_key($dates, $uncovered)
            || ($input['exception_id'] ?? '') !== $id || ($input['year'] ?? '') !== (string)$year) {
            throw new DomainException('Select outstanding categories on the current statement and enter their dates.');
        }
        foreach ($dates as $date) {
            if (self::date($date) < self::today()) {
                throw new DomainException('New commitments must be dated today or later.');
            }
        }
        $db->beginTransaction();
        try {
            if ($id === '') {
                $db->prepare('INSERT INTO kl_shehrullah_exceptions (sabeel_no,year,granted_by,reason) VALUES (?,?,?,?)')
                    ->execute([$sabeel,$year,$email,$reason]);
                $id = $db->lastInsertId();
            } else {
                $lock = $db->prepare('SELECT id FROM kl_shehrullah_exceptions WHERE id=? AND sabeel_no=? AND year=? AND is_active=1 FOR UPDATE');
                $lock->execute([$id,$sabeel,$year]);
                if (!$lock->fetchColumn()) {
                    throw new DomainException('This approval changed. Reload the statement.');
                }
            }
            $add = $db->prepare('INSERT INTO kl_shehrullah_exception_details
                (exception_id,category,outstanding_amount,commitment_date,granted_by,reason) VALUES (?,?,?,?,?,?)');
            foreach ($dates as $key => $date) {
                $add->execute([$id,$key,$uncovered[$key],$date,$email,$reason]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public static function followUp(PDO $db, array $input, string $email): void
    {
        $note = self::note($input['remarks'] ?? null);
        $previous = self::date($input['previous'] ?? null);
        $date = self::date($input['revised'] ?? $previous);
        if ($date !== $previous && ($date < self::today() || $date < $previous)) {
            throw new DomainException('Choose a later date that is today or in the future.');
        }
        $id = $input['detail_id'] ?? '';
        if (!is_string($id) || !ctype_digit($id)) {
            throw new DomainException('Invalid commitment.');
        }
        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT d.id FROM kl_shehrullah_exception_details d
                JOIN kl_shehrullah_exceptions x ON x.id=d.exception_id
                WHERE d.id=? AND d.commitment_date=? AND d.cleared_at IS NULL AND x.is_active=1 FOR UPDATE');
            $lock->execute([$id,$previous]);
            if (!$lock->fetchColumn()) {
                throw new DomainException('This commitment changed. Review the latest entry.');
            }
            $db->prepare('INSERT INTO kl_shehrullah_exception_followups
                (detail_id,previous_date,revised_date,remarks,recorded_by) VALUES (?,?,?,?,?)')
                ->execute([$id,$previous,$date,$note,$email]);
            $db->prepare('UPDATE kl_shehrullah_exception_details SET commitment_date=? WHERE id=?')->execute([$date,$id]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
}
