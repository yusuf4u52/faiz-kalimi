<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Groups JamaatOnlineClient::getSabeelDueReport() rows (one row per Sabeel-type
 * line) by Sabeel No, and enriches each with the same HOF's Faiz (Niyaz), Hoob,
 * and Madresa (children's school fees) outstanding balances plus contact details.
 */
final class SabeelReportBuilder
{
    /**
     * @param bool $skipDuesWithoutEmail When true, a HOF with no email on file
     *   skips the (expensive) Faiz/Hoob lookups, since the caller is the
     *   statement mailer and will skip them anyway. Leave false for previews.
     */
    public function __construct(private JamaatOnlineClient $client, private bool $skipDuesWithoutEmail = false)
    {
    }

    /**
     * "House Sabeel" (unlike every other Sabeel type) is billed monthly, so its
     * scraped `outstanding` only reflects what's due as of the last billing —
     * not what will have accrued by fiscal year-end. sabeelLines carries both
     * figures for every line (till-year-end just equals till-date for
     * non-monthly types, since nothing more is going to accrue on its own).
     */
    private const MONTHLY_SABEEL_TYPE = 'House Sabeel';

    /**
     * @param array<int, array{itsNo: string, fullName: string, mohallaName: string, sabeelType: string, grade: string, sabeelAmount: float, sabeelNo: string, mobile: string, paidTill: string, outstanding: float}> $dueRows
     * @param array<string, int> $itsNoToMemberId Full-roster ITS-No -> Member-ID map, see JamaatOnlineClient::getSabeelMemberRoster().
     * @param array<int, array{studentItsNo: string, studentName: string, standard: string, totalDue: float}> $madresaFeeRows See JamaatOnlineClient::getMadresaFeeDueReport().
     * @param array<string, array{studentName: string, standard: string, hofItsNo: string, hofName: string, contact: string}> $madresaStudentRoster See JamaatOnlineClient::getMadresaStudentRoster() — links a fee row's student ITS to their family's HOF ITS.
     * @param string $fiscalYearLabel e.g. '01 Apr 2026 To 31 Mar 2027' (see JamaatOnlineClient::getFiscalYears()) — used to project House Sabeel's outstanding through fiscal year-end.
     * @return array<string, array{
     *     sabeelNo: string,
     *     itsNo: string,
     *     hof: array<string, string>,
     *     sabeelLines: array<int, array{sabeelType: string, grade: string, outstanding: float, outstandingTillYearEnd: float}>,
     *     sabeelTotal: float,
     *     sabeelTotalTillYearEnd: float,
     *     faizPreviousDue: float,
     *     faizCurrentDue: float,
     *     faizDue: float,
     *     hoobLines: array<int, array{hoobName: string, takhmeenYear: string, due: float}>,
     *     hoobTotal: float,
     *     madresaLines: array<int, array{studentName: string, standard: string, due: float}>,
     *     madresaTotal: float,
     *     grandTotal: float  Sabeel (till year-end) + Faiz + Hoob + Madresa.
     * }>
     */
    public function buildFromDueRows(
        array $dueRows,
        array $itsNoToMemberId,
        array $madresaFeeRows = [],
        array $madresaStudentRoster = [],
        string $fiscalYearLabel = ''
    ): array {
        $bySabeelNo = [];
        foreach ($dueRows as $row) {
            if ($row['sabeelNo'] === '') {
                continue;
            }

            $sabeelNo = $row['sabeelNo'];
            if (!isset($bySabeelNo[$sabeelNo])) {
                $bySabeelNo[$sabeelNo] = [
                    'sabeelNo' => $sabeelNo,
                    'itsNo' => $row['itsNo'],
                    'hof' => [],
                    'sabeelLines' => [],
                    'sabeelTotal' => 0.0,
                    'sabeelTotalTillYearEnd' => 0.0,
                ];
            }

            // A negative outstanding is a credit/advance on the office's
            // report, not an amount owed; show it as zero so the statement
            // stays clear and rows add up to their totals. The projection to
            // year-end must still use the raw (possibly negative) figure so
            // an advance offsets the months still to come, and must not count
            // months the member is already paid through (paidTill).
            $outstanding = max(0.0, $row['outstanding']);
            $monthsRemaining = $this->monthsRemainingInFiscalYear($fiscalYearLabel, null, $row['paidTill']);
            $outstandingTillYearEnd = strcasecmp(trim($row['sabeelType']), self::MONTHLY_SABEEL_TYPE) === 0
                ? max(0.0, $row['outstanding'] + $monthsRemaining * $row['sabeelAmount'])
                : $outstanding;

            $bySabeelNo[$sabeelNo]['sabeelLines'][] = [
                'sabeelType' => $row['sabeelType'],
                'grade' => $row['grade'],
                'outstanding' => $outstanding,
                'outstandingTillYearEnd' => $outstandingTillYearEnd,
            ];
            $bySabeelNo[$sabeelNo]['sabeelTotal'] += $outstanding;
            $bySabeelNo[$sabeelNo]['sabeelTotalTillYearEnd'] += $outstandingTillYearEnd;
        }

        $madresaByHofIts = [];
        foreach ($madresaFeeRows as $feeRow) {
            $hofItsNo = $madresaStudentRoster[$feeRow['studentItsNo']]['hofItsNo'] ?? null;
            if ($hofItsNo === null) {
                continue;
            }
            $madresaByHofIts[$hofItsNo][] = $feeRow;
        }

        // HOF contact details for every report, in one parallel batch.
        $memberIdBySabeelNo = [];
        foreach ($bySabeelNo as $sabeelNo => $report) {
            $memberIdBySabeelNo[$sabeelNo] = $itsNoToMemberId[$report['itsNo']] ?? null;
        }
        $memberIds = array_values(array_unique(array_filter(
            $memberIdBySabeelNo,
            static fn ($memberId): bool => $memberId !== null
        )));
        $hofByMemberId = $memberIds !== [] ? $this->client->getMumineenDetails($memberIds) : [];

        foreach ($bySabeelNo as $sabeelNo => &$report) {
            $memberId = $memberIdBySabeelNo[$sabeelNo];
            $report['hof'] = $memberId !== null ? ($hofByMemberId[$memberId] ?? []) : [];
        }
        unset($report);

        // Faiz/Hoob are two page searches per member, far more expensive than
        // everything above, so the statement mailer can skip them entirely for
        // HOFs it has no email for (see $skipDuesWithoutEmail).
        $itsNosForDues = [];
        foreach ($bySabeelNo as $report) {
            if ($this->skipDuesWithoutEmail && trim($report['hof']['email'] ?? '') === '') {
                continue;
            }
            $itsNosForDues[$report['itsNo']] = $report['itsNo'];
        }
        $itsNosForDues = array_values($itsNosForDues);

        $faizByIts = [];
        $hoobByIts = [];
        if ($itsNosForDues !== []) {
            // One GET per page to grab its form fields, then every member's
            // search runs in parallel (see JamaatOnlineClient::curlMany()).
            $faizByIts = $this->client->getFaizDueReports($this->client->fetchFaizDueForm(), $itsNosForDues);
            $hoobByIts = $this->client->getHoobDueReports($this->client->fetchHoobDueForm(), $itsNosForDues);
        }

        foreach ($bySabeelNo as &$report) {
            [$report['faizPreviousDue'], $report['faizCurrentDue']] = $this->faizPreviousAndCurrentDue(
                $faizByIts[$report['itsNo']] ?? []
            );
            $report['faizDue'] = $report['faizPreviousDue'] + $report['faizCurrentDue'];

            $hoobRows = $hoobByIts[$report['itsNo']] ?? [];
            $report['hoobLines'] = array_map(
                static fn (array $r) => ['hoobName' => $r['hoobName'], 'takhmeenYear' => $r['takhmeenYear'], 'due' => max(0.0, $r['due'])],
                $hoobRows
            );
            $report['hoobTotal'] = array_sum(array_column($report['hoobLines'], 'due'));

            $madresaRows = $madresaByHofIts[$report['itsNo']] ?? [];
            $report['madresaLines'] = array_map(
                static fn (array $r) => ['studentName' => $r['studentName'], 'standard' => $r['standard'], 'due' => max(0.0, $r['totalDue'])],
                $madresaRows
            );
            $report['madresaTotal'] = array_sum(array_column($report['madresaLines'], 'due'));

            // The Sabeel figure is projected through fiscal year-end (House
            // Sabeel keeps accruing monthly), so the grand total reflects what
            // will be owed by year-end, not just what is billed today. Faiz,
            // Hoob and Madresa are already annual amounts, so they need no
            // projection.
            $report['grandTotal'] = $report['sabeelTotalTillYearEnd'] + $report['faizDue'] + $report['hoobTotal'] + $report['madresaTotal'];
        }
        unset($report);

        return $bySabeelNo;
    }

    /**
     * Faiz's due report is a running year-by-year ledger, so the total amount
     * owed is the most recent year's Due, not a sum across years — see
     * JamaatOnlineClient::getFaizDueReport(). Split here into what was already
     * outstanding going into the latest year (that row's own "Previous Due") and
     * what the latest year itself added on top ("current due"), so previous +
     * current == total.
     *
     * A negative Due (e.g. a payment that covered more than this ledger's own
     * Takhmeen + Previous Due) isn't a real Faiz credit — confirmed against the
     * JamaatOnline Takhmeen Details page, see getFaizDueReport() — so it floors
     * to 0 pending rather than being reported as an advance.
     *
     * @param array<int, array{takhmeenYear: string, previousDue: float, due: float}> $faizRows
     * @return array{0: float, 1: float} [previousDue, currentDue]
     */
    private function faizPreviousAndCurrentDue(array $faizRows): array
    {
        if ($faizRows === []) {
            return [0.0, 0.0];
        }

        usort($faizRows, static fn (array $a, array $b) => self::startYear($a['takhmeenYear']) <=> self::startYear($b['takhmeenYear']));
        $latest = end($faizRows);

        $due = max(0.0, $latest['due']);
        if ($due === 0.0) {
            return [0.0, 0.0];
        }

        $previousDue = max(0.0, $latest['previousDue']);

        return [$previousDue, $due - $previousDue];
    }

    private static function startYear(string $takhmeenYear): int
    {
        return (int) explode('-', $takhmeenYear)[0];
    }

    /**
     * Counts calendar months from the month after $today through the fiscal
     * year's end month, inclusive — e.g. today in September with the fiscal
     * year ending 31 Mar means Oct, Nov, Dec, Jan, Feb, Mar: 6 months still to
     * accrue on a monthly due like House Sabeel.
     *
     * A House Sabeel already paid ahead (`paidTill` later than the current
     * month) has those months covered, so accrual starts after paidTill rather
     * than after today — otherwise months already paid for would be counted
     * again (e.g. Sabeel 196, paid till Mar-2027, would show a fresh due).
     *
     * @param string $fiscalYearLabel e.g. '01 Apr 2026 To 31 Mar 2027', see JamaatOnlineClient::getFiscalYears().
     * @param string $paidTill e.g. 'Mar-2027', from the due report's Paid Till column.
     */
    private function monthsRemainingInFiscalYear(
        string $fiscalYearLabel,
        ?\DateTimeImmutable $today = null,
        string $paidTill = ''
    ): int {
        if (!preg_match('/to\s+(.+)$/i', trim($fiscalYearLabel), $m)) {
            return 0;
        }

        $fiscalYearEnd = \DateTimeImmutable::createFromFormat('d M Y', trim($m[1]));
        if ($fiscalYearEnd === false) {
            return 0;
        }

        $today ??= new \DateTimeImmutable();

        $startMonth = (int) $today->format('n') + 1;
        $startYear = (int) $today->format('Y');
        if ($startMonth > 12) {
            $startMonth = 1;
            $startYear++;
        }

        if ($paidTill !== '') {
            $paid = \DateTimeImmutable::createFromFormat('!M-Y', trim($paidTill));
            if ($paid !== false) {
                $paidStart = new \DateTimeImmutable($paid->format('Y-m-01'));
                $currentStart = new \DateTimeImmutable($today->format('Y-m-01'));
                if ($paidStart > $currentStart) {
                    $startMonth = (int) $paid->format('n') + 1;
                    $startYear = (int) $paid->format('Y');
                    if ($startMonth > 12) {
                        $startMonth = 1;
                        $startYear++;
                    }
                }
            }
        }

        $endMonth = (int) $fiscalYearEnd->format('n');
        $endYear = (int) $fiscalYearEnd->format('Y');

        return max(0, ($endYear - $startYear) * 12 + ($endMonth - $startMonth) + 1);
    }
}
