<?php

declare(strict_types=1);

// Sabeel statement viewer. Every logged-in FMB user sees the statement(s) of
// the Sabeel(s) registered against their own Google email; allow-listed
// admins (config.php's 'access.allowed_emails') can additionally look up any
// Sabeel number.
//
// Not a login page of its own — reads the SAME PHP session fmb/index.php's
// Google Sign-In already sets (shared cookie, path '/'). Every other file
// under jamaat/ stays blocked from the web by jamaat/.htaccess; this is the
// only entry point.
//
// A statement is cached per Sabeel (see SabeelReportCache) after it is built:
// opening the page serves the cached copy when there is one, auto-builds it on
// a cache miss, and the Refresh button always rebuilds it.

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require __DIR__ . '/../fmb/vendor/autoload.php';
require_once __DIR__ . '/../fmb/users/helpers.php';

use JamaatReport\JamaatDataCache;
use JamaatReport\JamaatOnlineClient;
use JamaatReport\SabeelReportBuilder;
use JamaatReport\SabeelReportCache;
use JamaatReport\SabeelReportRenderer;

// refresh_cache.php keeps the shared snapshot warm (see its docblock for the
// crontab). If it hasn't run in a while, fall back to a full live scrape
// rather than serving very stale data.
const CACHE_MAX_AGE_SECONDS = 15 * 60;

/**
 * Build one fully-enriched Sabeel statement (bulk data from the shared
 * snapshot when it is fresh, live per-member Faiz/Hoob lookups always).
 *
 * @return array{report: array, fiscalYearLabel: string}
 */
function build_sabeel_report(array $config, string $sabeelNo): array
{
    $jo = $config['jamaatonline'];

    $client = new JamaatOnlineClient($jo['base_url'], $jo['username'], $jo['password']);
    $client->login();

    $cache = new JamaatDataCache(__DIR__ . '/cache/jamaat_snapshot.json');
    $snapshot = $cache->read();
    $useCache = $snapshot !== null && $cache->ageSeconds($snapshot) <= CACHE_MAX_AGE_SECONDS;

    if ($useCache) {
        $fiscalYearLabel = $snapshot['fiscalYearLabel'];
        $client->selectFiscalYear($snapshot['fiscalYearId']);

        $dueRows = array_values(array_filter(
            $snapshot['dueRows'],
            static fn (array $row): bool => $row['sabeelNo'] === $sabeelNo
        ));
        $roster = $snapshot['roster'];
        $madresaStudentRoster = $snapshot['madresaStudentRoster'];
        $madresaFeeRows = $snapshot['madresaFeeRows'];
    } else {
        $years = $client->getFiscalYears();
        $currentYearId = array_key_last($years);
        $client->selectFiscalYear($currentYearId);
        $fiscalYearLabel = $years[$currentYearId];

        $dueRows = $client->getSabeelDueReport($sabeelNo, '');
        $roster = $client->getSabeelMemberRoster('', $sabeelNo);

        $currentAcademicYearId = array_key_last($client->getMadresaAcademicYears());
        $madresaStudentRoster = $client->getMadresaStudentRoster();
        $madresaFeeRows = $client->getMadresaFeeDueReport($currentAcademicYearId);
    }

    $itsNoToMemberId = [];
    foreach ($roster as $memberId => $member) {
        $itsNoToMemberId[$member['itsNo']] = $memberId;
    }

    $builder = new SabeelReportBuilder($client);
    $reports = $builder->buildFromDueRows($dueRows, $itsNoToMemberId, $madresaFeeRows, $madresaStudentRoster, $fiscalYearLabel);
    $report = $reports[$sabeelNo] ?? null;

    if ($report === null) {
        throw new \RuntimeException("No Sabeel found with number \"$sabeelNo\".");
    }

    return ['report' => $report, 'fiscalYearLabel' => $fiscalYearLabel];
}

$configPath = __DIR__ . '/config/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    echo 'Missing jamaat/config/config.php — copy config.example.php and fill in real values.';
    exit;
}
$config = require $configPath;
$adminEmails = $config['access']['allowed_emails'] ?? [];
$reportConfig = $config['report'] ?? [];

$loggedInEmail = $_SESSION['email'] ?? null;
$isLoggedIn = ($_SESSION['fromLogin'] ?? null) === 'true' && $loggedInEmail !== null;

if (!$isLoggedIn) {
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html>
    <head><meta charset="utf-8"><title>Jamaat Report — Access restricted</title></head>
    <body style="font-family: sans-serif; max-width: 480px; margin: 80px auto; text-align: center;">
        <h1>Access restricted</h1>
        <p>Please sign in with your Google account on the main site first.</p>
        <p><a href="/fmb/index.php?next=<?= rawurlencode('/jamaat/index.php') ?>">Go to sign-in</a></p>
    </body>
    </html>
    <?php
    exit;
}

// Only needed past the login gate (the sign-in prompt above must work even if
// the database is unreachable).
require_once __DIR__ . '/../fmb/users/connection.php';

$isAdmin = in_array($loggedInEmail, $adminEmails, true);

// The Sabeel(s) that belong to the signed-in user, via the same thalilist
// Email_ID/SEmail_ID columns FMB's own navbar uses. No Active/hardstop filter:
// a stopped Sabeel can still have dues worth showing.
$ownSabeelNos = [];
$lookupError = null;
try {
    $result = db_query(
        $link,
        "SELECT Thali FROM thalilist WHERE (Email_ID = ? OR SEmail_ID = ?) AND Thali IS NOT NULL AND Thali <> ''",
        "ss",
        [$loggedInEmail, $loggedInEmail]
    );
    while ($row = mysqli_fetch_assoc($result)) {
        $thali = trim((string) $row['Thali']);
        if ($thali !== '') {
            $ownSabeelNos[$thali] = $thali;
        }
    }
    $ownSabeelNos = array_values($ownSabeelNos);
} catch (\Throwable $e) {
    error_log('[jamaat/index.php] thalilist lookup failed: ' . $e->getMessage());
    $lookupError = 'Could not look up your Sabeel details. Please try again later.';
}

// Only an admin may pick an arbitrary Sabeel. Everyone else only ever sees a
// Sabeel from their own $ownSabeelNos list, whatever they put in the URL.
$requestedSabeel = trim((string) ($_POST['sabeel_no'] ?? $_GET['sabeel_no'] ?? ''));
if ($isAdmin) {
    $selectedSabeel = $requestedSabeel !== '' ? $requestedSabeel : ($ownSabeelNos[0] ?? null);
} elseif ($requestedSabeel !== '' && in_array($requestedSabeel, $ownSabeelNos, true)) {
    $selectedSabeel = $requestedSabeel;
} else {
    $selectedSabeel = $ownSabeelNos[0] ?? null;
}

$_SESSION['jamaat_csrf_token'] ??= bin2hex(random_bytes(32));
$csrfToken = $_SESSION['jamaat_csrf_token'];

$refreshRequested = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'refresh';
$errorMessage = null;
$refreshBlocked = false;
$reportHtml = null;
$viewedReport = null;
$fiscalYearLabel = '';
$generatedAt = null;

if ($selectedSabeel !== null) {
    $reportCache = new SabeelReportCache(__DIR__ . '/cache/reports');

    $cached = $reportCache->read($selectedSabeel);

    $shouldBuild = $cached === null;
    if ($refreshRequested) {
        $csrfOk = isset($_POST['csrf_token']) && hash_equals($csrfToken, (string) $_POST['csrf_token']);
        if ($csrfOk) {
            $shouldBuild = true;
        } else {
            $refreshBlocked = true;
            $errorMessage = 'Your session expired, please try again.' . ($cached !== null ? ' The last generated statement is shown below.' : '');
        }
    }

    if ($shouldBuild && !$refreshBlocked) {
        try {
            // Each JamaatOnline request can take up to its own cURL timeout,
            // and transient host outages are retried (see JamaatOnlineClient),
            // so caps set too low can kill the script mid-retry.
            set_time_limit(600);

            $built = build_sabeel_report($config, $selectedSabeel);
            $generatedAt = $reportCache->write($selectedSabeel, $built['report'], $built['fiscalYearLabel']);
            $viewedReport = $built['report'];
            $fiscalYearLabel = $built['fiscalYearLabel'];
        } catch (\Throwable $e) {
            error_log('[jamaat/index.php] Report generation failed: ' . $e->getMessage());
            $errorMessage = 'Report generation failed: ' . $e->getMessage();
            if ($cached !== null) {
                $viewedReport = $cached['report'];
                $fiscalYearLabel = $cached['fiscalYearLabel'];
                $generatedAt = (int) $cached['generatedAt'];
            }
        }
    } elseif ($cached !== null) {
        $viewedReport = $cached['report'];
        $fiscalYearLabel = $cached['fiscalYearLabel'];
        $generatedAt = (int) $cached['generatedAt'];
    }

    if ($viewedReport !== null) {
        $renderer = new SabeelReportRenderer(
            $reportConfig['org_name'] ?? 'Jamaat',
            $reportConfig['currency_symbol'] ?? 'Rs. '
        );
        // PDF (via Dompdf) is only used for the emailed statement; this page
        // prints straight from the rendered HTML instead.
        $reportHtml = $renderer->render($viewedReport, $fiscalYearLabel, date('d-M-Y', $generatedAt ?? time()));
    }
}
?>
<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><title>Jamaat Report</title></head>
<body style="font-family: sans-serif; max-width: 720px; margin: 60px auto;">
    <p>Signed in as <?= e($loggedInEmail) ?><?= $isAdmin ? ' (admin)' : '' ?></p>

    <h1><?= $selectedSabeel !== null ? 'Sabeel Statement' : 'Jamaat Report' ?></h1>

    <?php if ($lookupError !== null): ?>
        <p style="color: #b00020;"><?= e($lookupError) ?></p>
    <?php endif; ?>
    <?php if ($errorMessage !== null): ?>
        <p style="color: #b00020;"><?= e($errorMessage) ?></p>
    <?php endif; ?>

    <?php if (!$isAdmin && count($ownSabeelNos) > 1): ?>
        <p>
            Your Sabeels:
            <?php foreach ($ownSabeelNos as $ownSabeel): ?>
                <?php if ($ownSabeel === $selectedSabeel): ?>
                    <strong><?= e($ownSabeel) ?></strong>
                <?php else: ?>
                    <a href="?sabeel_no=<?= rawurlencode($ownSabeel) ?>"><?= e($ownSabeel) ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>

    <?php if (!$isAdmin && $selectedSabeel === null): ?>
        <p>No Sabeel is registered against this email address. Please contact the jamaat office.</p>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
        <form method="get" style="margin: 24px 0;">
            <label>Sabeel No.
                <input type="text" name="sabeel_no" value="<?= e($requestedSabeel) ?>" required>
            </label>
            <button type="submit">Search</button>
        </form>
    <?php endif; ?>

    <?php if ($selectedSabeel !== null): ?>
        <h2>Statement for Sabeel <?= e($selectedSabeel) ?></h2>
        <?php if ($generatedAt !== null): ?>
            <p>Generated on <?= e(date('d M Y H:i', $generatedAt)) ?><?= $fiscalYearLabel !== '' ? ' | ' . e($fiscalYearLabel) : '' ?></p>
        <?php endif; ?>

        <form method="post" style="margin: 24px 0;">
            <input type="hidden" name="action" value="refresh">
            <input type="hidden" name="sabeel_no" value="<?= e($selectedSabeel) ?>">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <button type="submit">Refresh</button>
        </form>

        <?php if ($reportHtml !== null): ?>
            <button type="button" onclick="document.getElementById('reportFrame').contentWindow.print()">Print</button>
            <iframe id="reportFrame" srcdoc="<?= e($reportHtml) ?>" style="width: 100%; height: 900px; border: 1px solid #ccc;"></iframe>
        <?php endif; ?>
    <?php endif; ?>
</body>
</html>
