<?php

declare(strict_types=1);

// Sabeel statement viewer. Every signed-in member sees the statement of the
// Sabeel registered against their own Google email; allow-listed admins
// (config.php's 'access.allowed_emails') can additionally look up any Sabeel
// number.
//
// Not a login page of its own: the Google button hands off to the existing
// shared sign-in, and this page reads the PHP session it sets (shared cookie,
// path '/'). Every other file under jamaat/ stays blocked from the web by
// jamaat/.htaccess; this is the only entry point.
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
use JamaatReport\SabeelPaymentOptions;
use JamaatReport\SabeelReportBuilder;
use JamaatReport\SabeelReportCache;
use JamaatReport\SabeelReportRenderer;
use JamaatReport\SabeelStatementView;

// refresh_cache.php keeps the shared snapshot warm (see its docblock for the
// crontab). If it hasn't run in a while, fall back to a full live scrape
// rather than serving very stale data.
const CACHE_MAX_AGE_SECONDS = 15 * 60;

/**
 * Shared shell for both states of this page (the sign-in screen and the
 * statement view). Self-contained on purpose: the stylesheet is read from
 * assets/statement.css and inlined, because jamaat/.htaccess only serves
 * index.php over the web.
 */
function jamaat_render_head(string $title, string $bodyClass): void
{
    $cssPath = __DIR__ . '/assets/statement.css';
    $css = is_file($cssPath) ? (string) file_get_contents($cssPath) : '';
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <meta name="theme-color" content="#3d7373">
        <title><?= e($title) ?></title>
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Alice&family=Source+Sans+3:wght@400;600;700&display=swap">
        <style><?= $css ?></style>
    </head>
    <body class="<?= e($bodyClass) ?>">
    <?php
}

function jamaat_render_footer(): void
{
    ?>
    <footer class="app-footer">
        <p>Jamaat Sabeel Statement &middot; Kalimi Mohallah, Poona</p>
        <p>Need help? Please contact the jamaat office.</p>
    </footer>
    </body>
    </html>
    <?php
}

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
$currencySymbol = (string) ($reportConfig['currency_symbol'] ?? 'Rs. ');

$loggedInEmail = $_SESSION['email'] ?? null;
$isLoggedIn = ($_SESSION['fromLogin'] ?? null) === 'true' && $loggedInEmail !== null;

if (!$isLoggedIn) {
    jamaat_render_head('Jamaat Sabeel Statement', 'jamaat-login');
    ?>
    <main class="login-main">
        <div class="login-card">
            <div class="login-body">
                <div class="login-mark" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/>
                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                    </svg>
                </div>
                <p class="eyebrow">Kalimi Mohallah &middot; Poona</p>
                <h1>Jamaat Sabeel Statement</h1>
                <p class="login-lead">Sign in with your Google account to view the Sabeel statement registered to your email address.</p>
                <a class="btn-google" href="/fmb/index.php?next=<?= rawurlencode('/jamaat/index.php') ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" width="20" height="20" aria-hidden="true" focusable="false">
                        <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>
                        <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>
                        <path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19C6.51 42.62 14.62 48 24 48z"/>
                        <path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>
                    </svg>
                    <span>Continue with Google</span>
                </a>
                <p class="login-hint">Use the Google account the jamaat has on record for your Sabeel.</p>
            </div>
        </div>
    </main>
    <?php
    jamaat_render_footer();
    exit;
}

// Only needed past the login gate (the sign-in prompt above must work even if
// the database is unreachable).
require_once __DIR__ . '/../fmb/users/connection.php';

$isAdmin = in_array($loggedInEmail, $adminEmails, true);

// The Sabeel that belongs to the signed-in user, matched on the thalilist
// Email_ID/SEmail_ID columns. No Active/hardstop filter: a stopped Sabeel can
// still have dues worth showing.
$ownSabeelNos = [];
$lookupError = null;
$multipleSabeelWarning = null;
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

    // A member should only ever have one Sabeel. More than one row means the
    // thalilist data needs fixing, so surface it instead of offering a chooser.
    if (count($ownSabeelNos) > 1) {
        error_log('[jamaat/index.php] Multiple Sabeels registered for ' . $loggedInEmail . ': ' . implode(', ', $ownSabeelNos));
        $multipleSabeelWarning = 'More than one Sabeel is registered against this email. Please contact the jamaat office.';
    }
} catch (\Throwable $e) {
    error_log('[jamaat/index.php] thalilist lookup failed: ' . $e->getMessage());
    $lookupError = 'Could not look up your Sabeel details. Please try again later.';
}

// Only an admin may pick an arbitrary Sabeel. A member always sees their own
// (single) Sabeel; the URL can never select another one, even if their email
// is somehow linked to several rows.
$requestedSabeel = trim((string) ($_POST['sabeel_no'] ?? $_GET['sabeel_no'] ?? ''));
if ($isAdmin) {
    $selectedSabeel = $requestedSabeel !== '' ? $requestedSabeel : ($ownSabeelNos[0] ?? null);
} else {
    $selectedSabeel = $ownSabeelNos[0] ?? null;
}

$_SESSION['jamaat_csrf_token'] ??= bin2hex(random_bytes(32));
$csrfToken = $_SESSION['jamaat_csrf_token'];

$refreshRequested = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'refresh';
$errorMessage = null;
$refreshBlocked = false;
$printHtml = null;
$viewedReport = null;
$fiscalYearLabel = '';
$generatedAt = null;
$paymentItems = [];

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
        // The report document is now used only for printing. Build it without
        // UPI payees so no Pay/QR controls end up on paper.
        $printRenderer = new SabeelReportRenderer(
            $reportConfig['org_name'] ?? 'Jamaat',
            $currencySymbol
        );
        $printHtml = $printRenderer->render($viewedReport, $fiscalYearLabel, date('d-M-Y', $generatedAt ?? time()));

        $paymentOptions = new SabeelPaymentOptions(
            is_array($reportConfig['upi'] ?? null) ? $reportConfig['upi'] : [],
            $currencySymbol
        );
        $paymentItems = $paymentOptions->build($viewedReport);
    }
}
jamaat_render_head(
    $selectedSabeel !== null ? 'Sabeel ' . $selectedSabeel . ' Statement' : 'Jamaat Sabeel Statement',
    'jamaat-app'
);

$statementView = new SabeelStatementView($currencySymbol, $paymentItems);
echo $statementView->render([
    'email' => (string) $loggedInEmail,
    'isAdmin' => $isAdmin,
    'selectedSabeel' => $selectedSabeel,
    'requestedSabeel' => $requestedSabeel,
    'report' => $viewedReport,
    'fiscalYearLabel' => $fiscalYearLabel,
    'generatedAt' => $generatedAt,
    'printHtml' => $printHtml,
    'errorMessage' => $errorMessage,
    'lookupError' => $lookupError,
    'multipleSabeelWarning' => $multipleSabeelWarning,
    'csrfToken' => $csrfToken,
]);

// The QR generator is only needed when there is something to pay, so keep it
// off statements that have no payment controls (and out of the print document).
if ($paymentItems !== []) {
    $qrcodePath = __DIR__ . '/assets/qrcode.min.js';
    if (is_file($qrcodePath)) {
        echo '<script>' . file_get_contents($qrcodePath) . '</script>';
    }
}

$scriptPath = __DIR__ . '/assets/statement.js';
if (is_file($scriptPath)) {
    echo '<script>' . file_get_contents($scriptPath) . '</script>';
}

jamaat_render_footer();
