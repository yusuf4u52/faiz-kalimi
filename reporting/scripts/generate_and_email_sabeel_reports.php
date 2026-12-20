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
//   --only-sabeel-no   Process only the given Sabeel number.
//   --only-its-no      Process only the member with the given ITS number.
//   --live             Ignore the cached snapshot and scrape everything fresh.

// Long-running cron job: per-request cURL timeouts (and retries) already bound
// each JamaatOnline call, so don't let PHP's own execution limit kill the run.
set_time_limit(0);

require __DIR__ . '/../../fmb/vendor/autoload.php';

use JamaatReport\JamaatDataCache;
use JamaatReport\JamaatOnlineClient;
use JamaatReport\SabeelReportBuilder;
use JamaatReport\SabeelReportMailer;
use JamaatReport\SabeelReportRenderer;

// Same freshness bound as index.php: refresh_cache.php keeps the snapshot
// warm, so a statement run can reuse it instead of re-downloading the whole
// jamaat-wide due report / roster / Madresa data every time.
const SNAPSHOT_MAX_AGE_SECONDS = 15 * 60;

$config = require __DIR__ . '/../config/config.php';
$jo = $config['jamaatonline'];
$smtp = $config['smtp'];
$reportConfig = $config['report'] ?? [];

$options = getopt('', ['dry-run', 'limit:', 'only-sabeel-no:', 'only-its-no:', 'live']);
$dryRun = array_key_exists('dry-run', $options);
$limit = isset($options['limit']) ? (int) $options['limit'] : null;
$onlySabeelNo = (string) ($options['only-sabeel-no'] ?? '');
$onlyItsNo = (string) ($options['only-its-no'] ?? '');
$forceLive = array_key_exists('live', $options);

$client = new JamaatOnlineClient($jo['base_url'], $jo['username'], $jo['password']);
$client->login();

$cache = new JamaatDataCache(__DIR__ . '/../cache/jamaat_snapshot.json');
$snapshot = $forceLive ? null : $cache->read();
if ($snapshot !== null && $cache->ageSeconds($snapshot) > SNAPSHOT_MAX_AGE_SECONDS) {
    $snapshot = null;
}

if ($snapshot !== null) {
    $fiscalYearLabel = $snapshot['fiscalYearLabel'];
    $client->selectFiscalYear($snapshot['fiscalYearId']);

    $dueRows = $snapshot['dueRows'];
    if ($onlySabeelNo !== '') {
        $dueRows = array_values(array_filter($dueRows, static fn (array $r): bool => $r['sabeelNo'] === $onlySabeelNo));
    }
    if ($onlyItsNo !== '') {
        $dueRows = array_values(array_filter($dueRows, static fn (array $r): bool => $r['itsNo'] === $onlyItsNo));
    }

    // Only the roster entries these due lines can reference are needed.
    $wantedIts = [];
    foreach ($dueRows as $r) {
        $wantedIts[$r['itsNo']] = true;
    }
    $roster = array_filter(
        $snapshot['roster'],
        static fn (array $m): bool => isset($wantedIts[$m['itsNo']])
    );

    $madresaStudentRoster = $snapshot['madresaStudentRoster'];
    $madresaFeeRows = $snapshot['madresaFeeRows'];

    echo "Using cached snapshot ({$cache->ageSeconds($snapshot)}s old). Fiscal year: $fiscalYearLabel\n";
    echo 'Due report lines: ' . count($dueRows) . ', roster size: ' . count($roster) . "\n\n";
} else {
    $years = $client->getFiscalYears();
    $currentYearId = array_key_last($years);
    $client->selectFiscalYear($currentYearId);
    $fiscalYearLabel = $years[$currentYearId];
    echo "Logged in. Fiscal year: $fiscalYearLabel\n";

    // A filter narrows both the due-report scrape and the roster search server-side
    // (much cheaper than fetching the whole jamaat's ~1200 members / ~1180 Sabeel
    // lines just to throw most of it away when testing against one Sabeel).
    $dueRows = $client->getSabeelDueReport($onlySabeelNo, $onlyItsNo);
    $roster = $client->getSabeelMemberRoster($onlyItsNo, $onlySabeelNo);
    echo 'Due report lines: ' . count($dueRows) . ', roster size: ' . count($roster) . "\n";

    // Madresa has no per-member filter — every run fetches the whole (small, ~60
    // student) jamaat-wide roster and fee list, and the builder below picks out
    // just the lines belonging to each Sabeel's HOF.
    $academicYears = $client->getMadresaAcademicYears();
    $currentAcademicYearId = array_key_last($academicYears);
    $madresaStudentRoster = $client->getMadresaStudentRoster();
    $madresaFeeRows = $client->getMadresaFeeDueReport($currentAcademicYearId);
    echo "Madresa academic year: {$academicYears[$currentAcademicYearId]}, students: " . count($madresaStudentRoster) . ", fee rows: " . count($madresaFeeRows) . "\n\n";
}

$itsNoToMemberId = [];
foreach ($roster as $memberId => $member) {
    $itsNoToMemberId[$member['itsNo']] = $memberId;
}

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

// true: HOFs without an email skip the expensive Faiz/Hoob lookups (they'd be
// skipped before sending anyway).
$builder = new SabeelReportBuilder($client, true);
$reports = $builder->buildFromDueRows($dueRows, $itsNoToMemberId, $madresaFeeRows, $madresaStudentRoster, $fiscalYearLabel);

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
                "Your Statement of Dues — {$fiscalYearLabel}",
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
