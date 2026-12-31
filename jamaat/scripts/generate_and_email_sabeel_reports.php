<?php

declare(strict_types=1);

// Cron entrypoint: for every Sabeel account, builds a Sabeel statement (current
// outstanding per Sabeel type, scraped from the office's own SabeelDueReport.aspx)
// and emails it to the Sabeel's Head of Family.
//
// Requires config/config.php's 'jamaatonline' login to have Sabeel-report viewing
// permission (a plain member/cronuser login gets redirected to Unauthorized.aspx
// on SabeelDueReport.aspx).
//
// Usage:
//   php scripts/generate_and_email_sabeel_reports.php [--dry-run] [--limit=N]
//       [--only-sabeel-no=304] [--only-its-no=30376437] [--live]
//
//   --dry-run          Build and log every report, but don't send any email.
//   --limit=N          Stop after processing N Sabeel holders (for testing).
//   --only-sabeel-no   Process only the given Sabeel number(s); comma-separated.
//   --only-its-no      Process only the member(s) with the given ITS number(s);
//                      comma-separated.
//   --live             Accepted for backwards compatibility (dues are always
//                      scraped live now; HOF contacts come from jamaat_members).

// Long-running cron job: per-request cURL timeouts (and retries) already bound
// each JamaatOnline call, so don't let PHP's own execution limit kill the run.
set_time_limit(0);

require __DIR__ . '/../../fmb/vendor/autoload.php';
require_once __DIR__ . '/../../fmb/users/connection.php';

use JamaatReport\JamaatOnlineClient;
use JamaatReport\MemberContacts;
use JamaatReport\SabeelReportBuilder;
use JamaatReport\SabeelReportMailer;
use JamaatReport\SabeelReportRenderer;

$config = require __DIR__ . '/../config/config.php';
$jo = $config['jamaatonline'];
$smtp = $config['smtp'];
$reportConfig = $config['report'] ?? [];

$options = getopt('', ['dry-run', 'limit:', 'only-sabeel-no:', 'only-its-no:', 'live']);
$dryRun = array_key_exists('dry-run', $options);
$limit = isset($options['limit']) ? (int) $options['limit'] : null;

// getopt returns a string for a single occurrence and an array when the same
// option is repeated; each value may itself be a comma-separated list.
$parseFilterValues = static function ($value): array {
    $values = [];
    foreach ((array) $value as $item) {
        foreach (explode(',', (string) $item) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $values[$part] = true;
            }
        }
    }

    return array_map('strval', array_keys($values));
};
$onlySabeelNos = $parseFilterValues($options['only-sabeel-no'] ?? '');
$onlyItsNos = $parseFilterValues($options['only-its-no'] ?? '');

$client = new JamaatOnlineClient($jo['base_url'], $jo['username'], $jo['password']);
$client->login();

$years = $client->getFiscalYears();
$currentYearId = array_key_last($years);
$client->selectFiscalYear($currentYearId);
$fiscalYearLabel = $years[$currentYearId];
echo "Logged in. Fiscal year: $fiscalYearLabel\n";

// A filter narrows the due-report scrape server-side (much cheaper than
// fetching ~1180 jamaat-wide lines when testing against one Sabeel).
if (count($onlySabeelNos) <= 1 && count($onlyItsNos) <= 1) {
    $dueRows = $client->getSabeelDueReport($onlySabeelNos[0] ?? '', $onlyItsNos[0] ?? '');
} else {
    $dueRows = [];
    $seenRows = [];
    $queries = [];
    foreach ($onlyItsNos as $its) {
        $queries[] = ['', $its];
    }
    foreach ($onlySabeelNos as $sabeelNo) {
        $queries[] = [$sabeelNo, ''];
    }
    foreach ($queries as [$sabeelNo, $its]) {
        foreach ($client->getSabeelDueReport($sabeelNo, $its) as $row) {
            $key = serialize($row);
            if (!isset($seenRows[$key])) {
                $seenRows[$key] = true;
                $dueRows[] = $row;
            }
        }
    }
    if ($onlySabeelNos !== []) {
        $dueRows = array_values(array_filter(
            $dueRows,
            static fn (array $r): bool => in_array($r['sabeelNo'], $onlySabeelNos, true)
        ));
    }
    if ($onlyItsNos !== []) {
        $dueRows = array_values(array_filter(
            $dueRows,
            static fn (array $r): bool => in_array($r['itsNo'], $onlyItsNos, true)
        ));
    }
}
echo 'Due report lines: ' . count($dueRows) . "\n";

// Madresa has no per-member filter — every run fetches the whole (small, ~60
// student) jamaat-wide roster and fee list, and the builder below picks out
// just the lines belonging to each Sabeel's HOF.
$academicYears = $client->getMadresaAcademicYears();
$currentAcademicYearId = array_key_last($academicYears);
$madresaStudentRoster = $client->getMadresaStudentRoster();
$madresaFeeRows = $client->getMadresaFeeDueReport($currentAcademicYearId);
echo "Madresa academic year: {$academicYears[$currentAcademicYearId]}, students: " . count($madresaStudentRoster) . ", fee rows: " . count($madresaFeeRows) . "\n\n";

// --limit is meant for quick tests: keep only the first N Sabeel numbers
// before building, otherwise the builder still enriches the whole jamaat just
// for the send loop below to stop after N.
if ($limit !== null) {
    $keep = [];
    foreach ($dueRows as $r) {
        if ($r['sabeelNo'] === '') {
            continue;
        }
        $keep[$r['sabeelNo']] = true;
        if (count($keep) >= $limit) {
            break;
        }
    }
    $dueRows = array_values(array_filter(
        $dueRows,
        static fn (array $r): bool => isset($keep[$r['sabeelNo']])
    ));
}

$itsNos = array_values(array_unique(array_map(
    static fn (array $r): string => (string) $r['itsNo'],
    $dueRows
)));
try {
    $hofByIts = MemberContacts::byIts(MemberContacts::connection(), $itsNos);
} catch (\Throwable $e) {
    error_log('[jamaat/reports] Contact lookup failed: ' . $e->getMessage());
    $hofByIts = [];
}

// true: HOFs without an email skip the expensive Faiz/Hoob lookups (they'd be
// skipped before sending anyway).
$builder = new SabeelReportBuilder($client, true);
$reports = $builder->buildFromDueRows($dueRows, $hofByIts, $madresaFeeRows, $madresaStudentRoster, $fiscalYearLabel);

$renderer = new SabeelReportRenderer(
    $reportConfig['org_name'] ?? 'Jamaat',
    $reportConfig['currency_symbol'] ?? 'Rs. '
);
$mailer = new SabeelReportMailer($smtp);

$sent = 0;
$skippedNoEmail = 0;
$failed = 0;
$processed = 0;

foreach ($reports as $report) {
    $processed++;
    $name = ($report['hof']['fullname'] ?? '') !== '' ? $report['hof']['fullname'] : $report['itsNo'];
    $email = trim($report['hof']['email'] ?? '');

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo "SKIP sabeel {$report['sabeelNo']} ($name, ITS {$report['itsNo']}): no valid email on file.\n";
        $skippedNoEmail++;
        continue;
    }

    if ($dryRun) {
        echo "DRY-RUN sabeel {$report['sabeelNo']} -> $name <$email>, grand total {$report['grandTotal']}\n";
    } else {
        $pdfHtml = $renderer->render($report, $fiscalYearLabel, date('d-M-Y'));
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $bodyHtml = "<p>Dear {$safeName},</p>"
            . "<p>Please find attached your statement of dues for Sabeel No. {$report['sabeelNo']} ($fiscalYearLabel).</p>"
            . '<p>This is a system-generated message; please contact the jamaat office for any queries.</p>';

        try {
            $mailer->send(
                $email,
                $name,
                "Your Statement of Dues - {$fiscalYearLabel}",
                $bodyHtml,
                $pdfHtml,
                "sabeel-{$report['sabeelNo']}-statement.pdf"
            );
            echo "SENT sabeel {$report['sabeelNo']} -> $name <$email>\n";
            $sent++;
        } catch (\Throwable $e) {
            echo "FAILED sabeel {$report['sabeelNo']} -> $name <$email>: {$e->getMessage()}\n";
            $failed++;
        }
    }

    if ($limit !== null && $processed >= $limit) {
        echo "\n(--limit=$limit reached, stopping early)\n";
        break;
    }
}

echo "\nDone. sent=$sent failed=$failed skipped_no_email=$skippedNoEmail\n";
