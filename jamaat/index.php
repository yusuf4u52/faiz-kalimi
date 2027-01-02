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
// a cache miss or on a new day, and the Refresh button always rebuilds it.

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

use JamaatReport\JamaatOnlineClient;
use JamaatReport\MemberContacts;
use JamaatReport\Commitments;
require_once __DIR__ . '/src/Commitments.php';
use JamaatReport\SabeelReportBuilder;
use JamaatReport\SabeelReportCache;
use JamaatReport\SabeelReportRenderer;
use JamaatReport\ShehrullahAccess;

/**
 * Shared shell for both states of this page (the sign-in screen and the
 * statement view). Self-contained on purpose: Bootstrap from a CDN plus the
 * inline styles below, so the page carries its own jamaat branding without
 * depending on another module's layout or assets.
 */
function jamaat_render_head(string $title, string $bodyClass): void
{
    $css = <<<'CSS'
:root {
    --jamaat-primary: #3d7373;
    --jamaat-primary-2: #5b8f8b;
    --jamaat-primary-dark: #2b5252;
    --jamaat-accent: #c36d29;
    --jamaat-surface: #f2f6f5;
    --jamaat-ink: #1f2937;
    --jamaat-line: #a6bfb8;
    --jamaat-focus: #1d4ed8;
}

body {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    color: var(--jamaat-ink);
    font-family: "Source Sans 3", system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
}

body.jamaat-login {
    background:
        radial-gradient(1100px 550px at 50% -10%, rgba(255, 255, 255, .16), transparent 60%),
        linear-gradient(160deg, var(--jamaat-primary-2) 0%, var(--jamaat-primary) 45%, var(--jamaat-primary-dark) 100%);
}

body.jamaat-app {
    background: var(--jamaat-surface);
}

.jamaat-main { flex: 1 0 auto; }

h1, h2, h3, h4 { font-family: "Alice", Georgia, "Times New Roman", serif; }

:focus-visible {
    outline: 3px solid var(--jamaat-focus);
    outline-offset: 3px;
}

.jamaat-card {
    background: #fff;
    border: 1px solid var(--jamaat-line);
    border-radius: .85rem;
    box-shadow: 0 1rem 2.5rem rgba(43, 82, 82, .18);
    overflow: hidden;
}

.jamaat-card-accent { border-top: 4px solid var(--jamaat-accent); }

.jamaat-mark {
    align-items: center;
    background: var(--jamaat-primary);
    border-radius: 50%;
    box-shadow: 0 0 0 .5rem rgba(61, 115, 115, .12);
    color: #fff;
    display: grid;
    font-size: 1.6rem;
    height: 4rem;
    margin: 0 auto;
    place-items: center;
    width: 4rem;
}

.jamaat-eyebrow {
    color: var(--jamaat-accent);
    font-size: .75rem;
    font-weight: 700;
    letter-spacing: .12em;
    text-transform: uppercase;
}

.btn-google {
    background: #fff;
    border: 1px solid #dadce0;
    border-radius: .5rem;
    color: #3c4043;
    font-weight: 600;
}

.btn-google:hover,
.btn-google:focus {
    background: #f8f9fa;
    border-color: #c6c9cc;
    box-shadow: 0 1px 3px rgba(60, 64, 67, .3), 0 4px 8px 3px rgba(60, 64, 67, .15);
    color: #202124;
}

.btn-jamaat {
    background: var(--jamaat-primary);
    border-color: var(--jamaat-primary);
    color: #fff;
    font-weight: 600;
}

.btn-jamaat:hover,
.btn-jamaat:focus {
    background: var(--jamaat-primary-dark);
    border-color: var(--jamaat-primary-dark);
    color: #fff;
}

.btn-jamaat:disabled {
    background: var(--jamaat-primary);
    border-color: var(--jamaat-primary);
    color: #fff;
    opacity: .75;
}

.btn-jamaat-revoke {
    --bs-btn-color: #914b17;
    --bs-btn-border-color: var(--jamaat-accent);
    --bs-btn-hover-color: #fff;
    --bs-btn-hover-bg: #914b17;
    --bs-btn-hover-border-color: #914b17;
    --bs-btn-active-color: #fff;
    --bs-btn-active-bg: #783d12;
    --bs-btn-active-border-color: #783d12;
    font-weight: 600;
}

.btn-jamaat-revoke-solid {
    --bs-btn-color: #fff;
    --bs-btn-bg: #914b17;
    --bs-btn-border-color: #914b17;
    --bs-btn-hover-bg: #783d12;
    --bs-btn-hover-border-color: #783d12;
}

.btn-jamaat-outline {
    border-color: var(--jamaat-primary);
    color: var(--jamaat-primary);
    font-weight: 600;
}

.btn-jamaat-outline:hover,
.btn-jamaat-outline:focus {
    background: var(--jamaat-primary);
    border-color: var(--jamaat-primary);
    color: #fff;
}

.btn-jamaat-outline:disabled {
    background: transparent;
    border-color: var(--jamaat-line);
    color: var(--jamaat-primary);
    opacity: .6;
}

.jamaat-actions {
    display: grid;
    gap: .5rem;
}

.jamaat-actions form,
.jamaat-actions .btn {
    width: 100%;
}

.jamaat-actions .btn {
    min-height: 44px;
}

@media (min-width: 576px) {
    .jamaat-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
    }

    .jamaat-actions form,
    .jamaat-actions .btn {
        width: auto;
    }

    .jamaat-actions .btn {
        min-height: auto;
    }
}

.jamaat-topbar {
    background: linear-gradient(135deg, var(--jamaat-primary-2), var(--jamaat-primary) 55%, var(--jamaat-primary-dark));
    border-bottom: 4px solid var(--jamaat-accent);
}

.jamaat-topbar .jamaat-eyebrow { color: #e9b98a; }

.jamaat-user { color: rgba(255, 255, 255, .85); }

.badge-soft {
    background: #eef4f3;
    border: 1px solid #cfe0dd;
    color: var(--jamaat-primary);
    font-weight: 600;
    padding: .45rem .65rem;
}

.jamaat-report-frame {
    background: #fff;
    border: 1px solid var(--jamaat-line);
    border-radius: .5rem;
    height: 75vh;
    min-height: 600px;
    width: 100%;
}

.jamaat-empty-icon { color: var(--jamaat-accent); font-size: 2.25rem; }

#grantDialog { width: min(40rem, 95vw); color: var(--jamaat-ink); }
#grantDialog .form-check-input:checked {
    background-color: var(--jamaat-primary);
    border-color: var(--jamaat-primary);
}
#grantDialog::backdrop { background: rgba(20, 48, 48, .45); }

.jamaat-footer { color: #6b7280; }

body.jamaat-login .jamaat-footer { color: rgba(255, 255, 255, .7); }

@media (max-width: 575.98px) {
    .jamaat-report-frame { height: 70vh; min-height: 480px; }
}
CSS;
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <link rel="manifest" href="/manifest.json">
        <link rel="icon" href="/assets/img/favicon.png?v=3">
        <link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png?v=3">
        <meta name="apple-mobile-web-app-title" content="Kalimi Jamaat">
        <meta name="theme-color" content="#c36d29">
        <script defer src="/assets/js/portal-pwa.js?v=2"></script>
        <title><?= e($title) ?></title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css">
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Alice&family=Source+Sans+3:wght@400;600;700&display=swap">
        <style><?= $css ?></style>
    </head>
    <body class="<?= e($bodyClass) ?>">
        <?php require_once dirname(__DIR__, 1) . '/includes/app-switcher.php'; ?>
    <?php
}

function jamaat_topbar(string $loggedInEmail, bool $isAdmin, bool $canGrantException, bool $management = false): void
{
    ?>
<header class="jamaat-topbar">
    <div class="container py-3">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <p class="jamaat-eyebrow mb-1">Kalimi Mohallah &middot; Poona</p>
                <h1 class="h4 text-white mb-0"><?= $management ? 'Shehrullah Exceptions' : 'Jamaat Sabeel Statement' ?></h1>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2 gap-sm-3">
                <span class="jamaat-user small">
                    <i class="bi bi-person-circle me-1" aria-hidden="true"></i><?= e($loggedInEmail) ?>
                </span>
                <?php if ($canGrantException): ?>
                    <a class="btn btn-sm btn-outline-light" href="<?= $management ? 'index.php' : '?view=exceptions' ?>"><?= $management ? 'Sabeel Statement' : 'Manage Exceptions' ?></a>
                <?php endif; ?>
                <?php if ($isAdmin): ?>
                    <span class="badge badge-soft">Admin</span>
                <?php endif; ?>
                <a class="btn btn-sm btn-outline-light" href="/fmb/users/logout.php">Sign out</a>
            </div>
        </div>
    </div>
</header>
    <?php
}

function jamaat_revoke(PDO $jamaatDb, string $loggedInEmail, string $id, string $selectedSabeel, int $exceptionYear): bool
{
    $revoke = $jamaatDb->prepare(
        'UPDATE kl_shehrullah_exceptions AS x SET is_active = 0, revoked_by = ?, revoked_at = NOW()
         WHERE x.id = ? AND x.sabeel_no = ? AND x.`year` = ? AND x.is_active = 1
         AND NOT ' . Commitments::SUBMITTED_SQL
    );
    $revoke->execute([$loggedInEmail, $id, $selectedSabeel, $exceptionYear]);
    return $revoke->rowCount() === 1;
}

function jamaat_render_footer(): void
{
    ?>
    <footer class="jamaat-footer text-center py-3 small">
        <div class="container">
            <p class="mb-1">Jamaat Sabeel Statement &middot; Kalimi Mohallah, Poona</p>
            <p class="mb-0">Need help? Please contact the jamaat office.</p>
        </div>
    </footer>
    </body>
    </html>
    <?php
}

/**
 * Build one fully-enriched Sabeel statement from live JamaatOnline dues and
 * DB-backed HOF contacts. The `hof` field is stripped from the returned report
 * so no contact details are persisted in the statement JSON cache.
 *
 * @return array{report: array, fiscalYearLabel: string}
 */
function build_sabeel_report(array $config, string $sabeelNo): array
{
    $jo = $config['jamaatonline'];

    $client = new JamaatOnlineClient($jo['base_url'], $jo['username'], $jo['password']);
    $client->login();

    $years = $client->getFiscalYears();
    $currentYearId = array_key_last($years);
    $client->selectFiscalYear($currentYearId);
    $fiscalYearLabel = $years[$currentYearId];

    $dueRows = $client->getSabeelDueReport($sabeelNo, '');
    $currentAcademicYearId = array_key_last($client->getMadresaAcademicYears());
    $madresaStudentRoster = $client->getMadresaStudentRoster();
    $madresaFeeRows = $client->getMadresaFeeDueReport($currentAcademicYearId);

    $itsNos = array_values(array_unique(array_map(
        static fn (array $row): string => (string) ($row['itsNo'] ?? ''),
        $dueRows
    )));
    $hofByIts = load_hof_contacts($itsNos);

    $builder = new SabeelReportBuilder($client);
    $reports = $builder->buildFromDueRows($dueRows, $hofByIts, $madresaFeeRows, $madresaStudentRoster, $fiscalYearLabel);
    $report = $reports[$sabeelNo] ?? null;

    if ($report === null) {
        throw new \RuntimeException("No Sabeel found with number \"$sabeelNo\".");
    }

    // Contacts live only in jamaat_members, never in the statement cache.
    $report['hof'] = [];

    return ['report' => $report, 'fiscalYearLabel' => $fiscalYearLabel];
}

/**
 * Load HOF contacts for the given ITS numbers. A failure here (missing
 * jamaat_members table, DB hiccup) must not take the whole statement down;
 * MemberContacts logs the error and returns what it could load.
 *
 * @param string[] $itsNos
 * @return array<string, array<string, string>>
 */
function load_hof_contacts(array $itsNos): array
{
    try {
        return MemberContacts::byIts(MemberContacts::connection(), $itsNos);
    } catch (\Throwable $e) {
        error_log('[jamaat/index.php] Contact lookup failed: ' . $e->getMessage());

        return [];
    }
}

/** Re-attach the HOF's current contact details from DB before rendering. */
function attach_hof_contact(?array &$report): void
{
    if ($report === null) {
        return;
    }
    $itsNo = (string) ($report['itsNo'] ?? '');
    if ($itsNo === '') {
        $report['hof'] = [];

        return;
    }

    try {
        $report['hof'] = MemberContacts::forIts(MemberContacts::connection(), $itsNo);
    } catch (\Throwable $e) {
        error_log('[jamaat/index.php] Contact lookup failed: ' . $e->getMessage());
        if (!isset($report['hof']) || !is_array($report['hof'])) {
            $report['hof'] = [];
        }
    }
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
    jamaat_render_head('Jamaat Sabeel Statement', 'jamaat-login');
    ?>
    <main class="jamaat-main d-flex align-items-center py-5">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-12 col-sm-10 col-md-8 col-lg-5">
                    <div class="card jamaat-card jamaat-card-accent">
                        <div class="card-body p-4 p-md-5 text-center">
                            <div class="jamaat-mark mb-4" aria-hidden="true"><i class="bi bi-journal-text"></i></div>
                            <p class="jamaat-eyebrow mb-1">Kalimi Mohallah &middot; Poona</p>
                            <h1 class="h3 mb-3">Jamaat Sabeel Statement</h1>
                            <p class="text-body-secondary mb-4">Sign in with your Google account to view the Sabeel statement registered to your email address.</p>
                            <a class="btn btn-google btn-lg w-100 d-inline-flex align-items-center justify-content-center gap-2"
                               href="/fmb/index.php?next=<?= rawurlencode('/jamaat/index.php') ?>">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" width="20" height="20" aria-hidden="true" focusable="false">
                                    <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>
                                    <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>
                                    <path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>
                                    <path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>
                                </svg>
                                Continue with Google
                            </a>
                            <p class="small text-body-secondary mt-4 mb-0">Use the Google account the jamaat has on record for your Sabeel.</p>
                        </div>
                    </div>
                </div>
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

// Apply pending SQL migrations (e.g. jamaat_members) before any lookup.
try {
    MemberContacts::connection();
} catch (\Throwable $e) {
    error_log('[jamaat/index.php] Database migration failed: ' . $e->getMessage());
}

$isAdmin = in_array($loggedInEmail, $adminEmails, true);
$canGrantException = false;
foreach ($config['access']['exception_emails'] ?? [] as $email) {
    if (is_string($email) && trim($email) !== '' && strcasecmp(trim($email), trim($loggedInEmail)) === 0) {
        $canGrantException = true;
        break;
    }
}

$_SESSION['jamaat_csrf_token'] ??= bin2hex(random_bytes(32));
$csrfToken = $_SESSION['jamaat_csrf_token'];
if (($_GET['view'] ?? '') === 'exceptions') {
    if (!$canGrantException) {
        http_response_code(403);
        exit('You do not have permission to manage exceptions.');
    }
    require __DIR__ . '/exceptions.php';
    exit;
}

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

$refreshRequested = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'refresh';
$grantRequested = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'grant_exception';
$revokeRequested = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revoke_exception';
if (($grantRequested || $revokeRequested) && (!$canGrantException || $selectedSabeel === null
    || ($_POST['sabeel_no'] ?? null) !== $selectedSabeel
    || !is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrfToken, $_POST['csrf_token']))) {
    http_response_code(403);
    exit('Exception request denied. Reload the statement and try again.');
}
$errorMessage = null;
$refreshBlocked = false;
$reportHtml = null;
$viewedReport = null;
$fiscalYearLabel = '';
$generatedAt = null;

if ($selectedSabeel !== null) {
    $reportCache = new SabeelReportCache(__DIR__ . '/cache/reports');

    $cached = $reportCache->read($selectedSabeel);

    $shouldBuild = $cached === null || !$reportCache->isValidForToday($cached);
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

    attach_hof_contact($viewedReport);

    if ($viewedReport !== null) {
        $renderer = new SabeelReportRenderer(
            $reportConfig['org_name'] ?? 'Jamaat',
            $reportConfig['currency_symbol'] ?? 'Rs. ',
            is_array($reportConfig['upi'] ?? null) ? $reportConfig['upi'] : []
        );
        // PDF (via Dompdf) is only used for the emailed statement; this page
        // prints straight from the rendered HTML instead.
        $reportHtml = $renderer->render($viewedReport, $fiscalYearLabel, date('d-M-Y', $generatedAt ?? time()));
    }
}

// Cleared dues or an active yearly exception qualify for a short-lived,
// session-bound signed pass. Shehrullah itself enforces the scheduled opening
// time, restricted household sectors, and responds with an error if the form
// is accessed too early or not available.
$shehrullahFormUrl = null;
$shehrullahHoldReason = 'Each outstanding category must be paid or approved before the form becomes available.';
$shehrullahHoldAlert = 'warning';
$shehrullahSectorRestriction = $selectedSabeel !== null
    ? ShehrullahAccess::isRestrictedSabeel($selectedSabeel)
    : false;
$shehrullahSectorBlocked = $shehrullahSectorRestriction === true;
$shehrullahSectorCheckFailed = $selectedSabeel !== null && $shehrullahSectorRestriction === null;
if ($shehrullahSectorBlocked) {
    $shehrullahHoldReason = 'The Sherullah form is not available for Hatimi Hills Phase 1 / Phase 2 (Sector 7 / 13) households.';
} elseif ($shehrullahSectorCheckFailed) {
    $shehrullahHoldReason = 'The Sherullah form is temporarily unavailable.';
    $shehrullahHoldAlert = 'danger';
}
$totalDue = $viewedReport !== null && $selectedSabeel !== null
    ? SabeelReportRenderer::totalDue($viewedReport)
    : null;
$hasException = $covered = $showGrant = false;
$pending = [];
$exceptionYear = null;
if ($shehrullahSectorRestriction === false && $totalDue !== null) {
    $exceptionFailure = 'Could not connect to the Jamaat database.';
    try {
        // A slow JamaatOnline report can outlast MySQL's idle timeout.
        $jamaatDb = MemberContacts::connection();
        $exceptionFailure = 'Could not read the year from kl_shehrullah_config.';
        // Match get_current_hijri_year() in shehrullah/_dto.php.
        $exceptionYear = (int) $jamaatDb->query(
            'SELECT `year` FROM kl_shehrullah_config WHERE start_eng_date < NOW() ORDER BY `year` DESC LIMIT 1'
        )->fetchColumn();
        if ($exceptionYear <= 0) {
            $exceptionFailure = 'No active Shehrullah year. Check the Hijri year and start date in Shehrullah administration.';
            throw new RuntimeException('No active Shehrullah year');
        }
        $exceptionFailure = 'Could not read kl_shehrullah_exceptions. Check the table, columns and database permissions.';
        $lookup = $jamaatDb->prepare(
            'SELECT id, granted_by, granted_at, reason, ' . Commitments::SUBMITTED_SQL . ' AS submitted
             FROM kl_shehrullah_exceptions x
             WHERE sabeel_no = ? AND `year` = ? AND is_active = 1 LIMIT 1'
        );
        $lookup->execute([$selectedSabeel, $exceptionYear]);
        $activeException = $lookup->fetch(PDO::FETCH_ASSOC);
        $dues = SabeelReportRenderer::categoryDues($viewedReport);
        $approvalId = (string) ($activeException['id'] ?? '');
        if ($approvalId !== '') {
            $pending = Commitments::pending($jamaatDb, $approvalId, $dues, isset($built) && $errorMessage === null);
            $hasException = true;
        }
        $outstanding = array_filter($dues, static fn($amount) => $amount > 0);
        $uncovered = array_diff_key($outstanding, $pending);
        $covered = $hasException && !$uncovered && $errorMessage === null;
        $showGrant = $canGrantException && $totalDue > 0 && $uncovered && $errorMessage === null;
        if ($uncovered && $canGrantException) {
            $shehrullahHoldReason = 'Payment or approval needed for ' . implode(', ', array_intersect_key(Commitments::LABELS, $uncovered)) . '.';
        }
        if ($revokeRequested) {
            if (!$hasException || ($_POST['year'] ?? null) !== (string) $exceptionYear
                || ($_POST['exception_id'] ?? null) !== (string) $activeException['id']) {
                $errorMessage = 'The exception changed. Nothing was revoked. Review the current statement.';
            } else {
                $exceptionFailure = 'Could not revoke the exception. Check the PHP error log.';
                // Bind the update to the exact approval shown in the confirmation dialog.
                jamaat_revoke($jamaatDb, $loggedInEmail, (string) $activeException['id'], $selectedSabeel, $exceptionYear);
                header('Location: ?sabeel_no=' . rawurlencode($selectedSabeel), true, 303);
                exit;
            }
        }
        if ($grantRequested && $showGrant) {
            $exceptionFailure = 'Could not save the commitments. Reload the statement and check the latest approvals.';
            Commitments::grant($jamaatDb, $_POST, $loggedInEmail, $selectedSabeel, $exceptionYear, $approvalId, $uncovered);
            header('Location: ?sabeel_no=' . rawurlencode($selectedSabeel), true, 303);
            exit;
        }
    } catch (DomainException $e) {
        $errorMessage = $e->getMessage();
    } catch (Throwable $e) {
        error_log('[jamaat] Exception lookup or update failed: ' . $e->getMessage());
        $showGrant = false;
        $errorMessage ??= $canGrantException
            ? $exceptionFailure . ($e instanceof PDOException ? ' SQLSTATE ' . $e->getCode() : '')
            : 'Shehrullah exception status is unavailable. Please contact the Jamaat office.';
    }
} elseif ($grantRequested && $errorMessage === null) {
    $errorMessage = 'No exception was granted. A statement with outstanding dues is required.';
}
if ($shehrullahSectorRestriction === false && $totalDue !== null && ($totalDue <= 0.0 || $covered)) {
    $pass = ShehrullahAccess::makePass($config, $selectedSabeel, session_id());
    if ($pass !== null) {
        $shehrullahFormUrl = '/shehrullah/index.php?t=' . rawurlencode($pass);
    } else {
        error_log('[jamaat/index.php] Shehrullah token secret is not configured.');
        $shehrullahHoldReason = 'The Sherullah form is temporarily unavailable.';
        $shehrullahHoldAlert = 'danger';
    }
}

// An already-submitted form can be reprinted at any time, independently of
// dues and the form opening time. Numbered rows are forms submitted online.
$shehrullahPrintUrl = null;
$shehrullahFormNo = null;
if ($selectedSabeel !== null) {
    try {
        $formDb = MemberContacts::connection();
        $formYear = $exceptionYear;
        if ($formYear === null || $formYear <= 0) {
            $formYear = (int) $formDb->query(
                'SELECT `year` FROM kl_shehrullah_config WHERE start_eng_date < NOW() ORDER BY `year` DESC LIMIT 1'
            )->fetchColumn();
        }
        if ($formYear > 0) {
            $hofLookup = $formDb->prepare(
                "SELECT COALESCE(NULLIF(hof_its, ''), its_no) AS hof_id
                 FROM jamaat_members
                 WHERE sabeel_no = ?
                 ORDER BY CASE WHEN member_type = 'HOF' THEN 0 ELSE 1 END
                 LIMIT 1"
            );
            $hofLookup->execute([$selectedSabeel]);
            $formHofId = $hofLookup->fetchColumn();
            if ($formHofId !== false && $formHofId !== null && (string) $formHofId !== '') {
                $formLookup = $formDb->prepare(
                    'SELECT form_no FROM kl_shehrullah_takhmeen WHERE hof_id = ? AND `year` = ? LIMIT 1'
                );
                $formLookup->execute([$formHofId, $formYear]);
                $formRow = $formLookup->fetch(PDO::FETCH_ASSOC);
                $formNo = is_array($formRow) ? trim((string) ($formRow['form_no'] ?? '')) : '';
                if ($formNo !== '') {
                    $printPass = ShehrullahAccess::makePrintPass($config, $selectedSabeel, session_id());
                    if ($printPass !== null) {
                        $shehrullahFormNo = $formNo;
                        $shehrullahPrintUrl = '/shehrullah/index.php?t=' . rawurlencode($printPass);
                    } else {
                        error_log('[jamaat/index.php] Shehrullah token secret is not configured for printing.');
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[jamaat/index.php] Shehrullah form print lookup failed: ' . $e->getMessage());
    }
}

jamaat_render_head(
    $selectedSabeel !== null ? 'Sabeel ' . $selectedSabeel . ' Statement' : 'Jamaat Sabeel Statement',
    'jamaat-app'
);
?>
<?php jamaat_topbar($loggedInEmail, $isAdmin, $canGrantException); ?>

<main class="jamaat-main container py-4 py-md-5">
    <?php if (($_GET['shehrullah'] ?? '') === 'blocked'): ?>
        <div class="alert alert-info" role="alert">
            <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
            Please open your Sabeel statement here and use the <strong>Fill Sherullah Form</strong> button once all dues are paid or covered by approvals. Direct links to the Shehrullah form are not available.
        </div>
    <?php endif; ?>
    <?php if ($lookupError !== null): ?>
        <div class="alert alert-danger" role="alert">
            <i class="bi bi-exclamation-octagon me-1" aria-hidden="true"></i><?= e($lookupError) ?>
        </div>
    <?php endif; ?>
    <?php if ($multipleSabeelWarning !== null): ?>
        <div class="alert alert-warning" role="alert">
            <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><?= e($multipleSabeelWarning) ?>
        </div>
    <?php endif; ?>
    <?php if ($errorMessage !== null): ?>
        <div class="alert alert-danger" role="alert">
            <i class="bi bi-exclamation-octagon me-1" aria-hidden="true"></i><?= e($errorMessage) ?>
        </div>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
        <form method="get" class="row g-2 align-items-end mb-4">
            <div class="col-12 col-sm-8 col-md-5">
                <label class="form-label small fw-semibold" for="sabeel_no">Sabeel No.</label>
                <input type="text" class="form-control" id="sabeel_no" name="sabeel_no" value="<?= e($requestedSabeel) ?>" inputmode="numeric" required>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-jamaat"><i class="bi bi-search me-1" aria-hidden="true"></i>Search</button>
            </div>
        </form>
    <?php endif; ?>

    <?php if (!$isAdmin && $selectedSabeel === null && $lookupError === null): ?>
        <div class="card jamaat-card">
            <div class="card-body p-4 p-md-5 text-center">
                <div class="jamaat-empty-icon mb-2" aria-hidden="true"><i class="bi bi-person-x"></i></div>
                <h2 class="h5">No Sabeel registered</h2>
                <p class="text-body-secondary mb-0">No Sabeel is registered against <?= e($loggedInEmail) ?>. Please contact the jamaat office.</p>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($selectedSabeel !== null): ?>
        <div class="card jamaat-card mb-4">
            <div class="card-body p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                    <div>
                        <p class="jamaat-eyebrow mb-1">Sabeel Statement</p>
                        <h2 class="h4 mb-0">Sabeel No. <?= e($selectedSabeel) ?></h2>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <?php if ($fiscalYearLabel !== ''): ?>
                            <span class="badge badge-soft"><?= e($fiscalYearLabel) ?></span>
                        <?php endif; ?>
                        <?php if ($generatedAt !== null): ?>
                            <span class="badge badge-soft"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>Generated <?= e(date('d M Y H:i', $generatedAt)) ?></span>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($shehrullahFormUrl === null): ?>
                    <div class="alert alert-<?= e($shehrullahHoldAlert) ?> d-flex align-items-start gap-2 mb-3" role="status" id="shehrullahHoldReason">
                        <i class="bi <?= $shehrullahHoldAlert === 'danger' ? 'bi-exclamation-octagon-fill' : 'bi-exclamation-triangle-fill' ?> flex-shrink-0 mt-1" aria-hidden="true"></i>
                        <div class="text-break"><?= e($shehrullahHoldReason) ?></div>
                    </div>
                <?php endif; ?>

                <div class="jamaat-actions">
                    <form method="post" id="refreshForm">
                        <input type="hidden" name="action" value="refresh">
                        <input type="hidden" name="sabeel_no" value="<?= e($selectedSabeel) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <button type="submit" class="btn btn-jamaat" id="refreshButton">
                            <span id="refreshSpinner" class="spinner-border spinner-border-sm d-none" aria-hidden="true"></span>
                            <i class="bi bi-arrow-clockwise" id="refreshIcon" aria-hidden="true"></i>
                            <span id="refreshLabel">Refresh</span>
                        </button>
                    </form>
                    <?php if ($shehrullahFormUrl !== null): ?>
                        <a class="btn btn-jamaat-outline" href="<?= e($shehrullahFormUrl) ?>">
                            <i class="bi bi-form-check me-1" aria-hidden="true"></i>Fill Sherullah Form
                        </a>
                    <?php else: ?>
                        <button type="button" class="btn btn-jamaat-outline" disabled aria-disabled="true" aria-describedby="shehrullahHoldReason">
                            <i class="bi bi-form-check me-1" aria-hidden="true"></i>Fill Sherullah Form
                        </button>
                    <?php endif; ?>
                    <?php if ($shehrullahPrintUrl !== null): ?>
                        <a class="btn btn-jamaat-outline" href="<?= e($shehrullahPrintUrl) ?>" title="Form No. <?= e((string) $shehrullahFormNo) ?>">
                            <i class="bi bi-printer me-1" aria-hidden="true"></i>Print Sherullah Form
                            <span class="small opacity-75">(<?= e((string) $shehrullahFormNo) ?>)</span>
                        </a>
                    <?php endif; ?>
                    <?php if ($showGrant): ?>
                        <button type="button" class="btn btn-jamaat" id="grantExceptionButton" aria-haspopup="dialog">
                            <i class="bi bi-shield-check me-1" aria-hidden="true"></i><?= $hasException ? 'Add commitments' : 'Grant Exception' ?>
                        </button>
                    <?php endif; ?>
                    <?php if ($reportHtml !== null): ?>
                        <button type="button" class="btn btn-outline-secondary" id="printButton">
                            <i class="bi bi-printer me-1" aria-hidden="true"></i>Print
                        </button>
                    <?php endif; ?>
                </div>
                <?php if ($hasException): ?>
                    <?php if ($covered && $totalDue > 0): ?>
                        <p class="mt-2 mb-0 fw-semibold" style="color:var(--jamaat-primary)">All outstanding categories are covered for <?= $exceptionYear ?> AH. Dues remain payable.</p>
                    <?php endif; ?>
                    <?php if ($canGrantException): ?>
                        <div class="mt-3">
                            <a class="btn btn-sm btn-jamaat-outline" href="?view=exceptions&amp;search=<?= rawurlencode($selectedSabeel) ?>&amp;year=<?= $exceptionYear ?>">Edit dates &amp; view history</a>
                            <?php foreach ($pending as $key => $item): ?>
                                <div class="mt-2"><strong><?= e(Commitments::LABELS[$key] ?? $key) ?></strong>
                                    &middot; ₹<?= number_format((float)$item['outstanding_amount'], 2) ?> at approval
                                    &middot; <?= e($item['commitment_date']) ?> &middot; <?= Commitments::status($item['commitment_date']) ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="small mt-2 text-break">
                            Granted by <?= e($activeException['granted_by']) ?> on <?= e($activeException['granted_at']) ?>
                            <div><strong>Reason</strong> <?= e($activeException['reason'] ?: 'No reason recorded') ?></div>
                        </div>
                        <button type="button" class="btn btn-jamaat-revoke mt-2" id="revokeExceptionButton" aria-haspopup="dialog" <?= $activeException['submitted'] ? 'disabled' : '' ?>>Revoke Exception</button>
                        <?php if ($activeException['submitted']): ?>
                            <p class="small text-body-secondary mb-0">The Shehrullah form has been submitted. This exception cannot be revoked.</p>
                        <?php else: ?>
                        <dialog id="revokeDialog" class="border-0 rounded shadow p-4" aria-labelledby="revokeTitle">
                            <form method="post">
                                <h2 class="h5" id="revokeTitle">Revoke exception for Sabeel <?= e($selectedSabeel) ?>?</h2>
                                <p>For <?= $exceptionYear ?> AH, the form button will be available only when dues are clear.</p>
                                <input type="hidden" name="action" value="revoke_exception">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="sabeel_no" value="<?= e($selectedSabeel) ?>">
                                <input type="hidden" name="year" value="<?= $exceptionYear ?>">
                                <input type="hidden" name="exception_id" value="<?= e((string) $activeException['id']) ?>">
                                <div class="d-flex justify-content-end gap-2 mt-3">
                                    <button type="button" class="btn btn-jamaat-outline" id="cancelRevoke" autofocus>Cancel</button>
                                    <button type="submit" class="btn btn-jamaat-revoke btn-jamaat-revoke-solid">Confirm Revocation</button>
                                </div>
                            </form>
                        </dialog>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($showGrant): ?>
                    <dialog id="grantDialog" class="border-0 rounded shadow p-4" aria-labelledby="grantTitle">
                        <form method="post">
                            <h2 class="h5" id="grantTitle">Grant exception for Sabeel <?= e($selectedSabeel) ?>?</h2>
                            <p>For <?= $exceptionYear ?> AH, every outstanding category needs payment or approval.</p>
                            <input type="hidden" name="exception_id" value="<?= e($approvalId) ?>">
                            <?php foreach (array_intersect_key(Commitments::LABELS, $outstanding) as $key => $label): ?>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                    <label class="me-auto">
                                        <input type="checkbox" class="form-check-input" data-category="<?= $key ?>" <?= isset($pending[$key]) ? 'checked disabled' : '' ?>>
                                        <?= e($label) ?> · ₹<?= number_format($dues[$key], 2) ?>
                                        <?= isset($pending[$key]) ? '(approved)' : '' ?>
                                    </label>
                                    <?php if (isset($pending[$key])): ?>
                                        <input type="date" class="form-control w-auto" aria-label="<?= e($label) ?> commitment date" value="<?= e($pending[$key]['commitment_date']) ?>" disabled>
                                        <small class="w-100 text-body-secondary text-break">
                                            Approved by <?= e($pending[$key]['granted_by']) ?> on <?= e($pending[$key]['created_at']) ?>
                                        </small>
                                    <?php else: ?>
                                        <input type="date" class="form-control w-auto" name="dates[<?= $key ?>]" aria-label="<?= e($label) ?> commitment date" min="<?= Commitments::today() ?>" required disabled>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <input type="hidden" name="action" value="grant_exception">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="sabeel_no" value="<?= e($selectedSabeel) ?>">
                            <input type="hidden" name="year" value="<?= $exceptionYear ?>">
                            <label class="form-label" for="grantReason">Reason for exception</label>
                            <textarea class="form-control" id="grantReason" name="reason" maxlength="1000" rows="3" required autofocus></textarea>
                            <div class="d-flex justify-content-end gap-2 mt-3">
                                <button type="button" class="btn btn-jamaat-outline" id="cancelGrant">Cancel</button>
                                <button type="submit" class="btn btn-jamaat">Confirm Exception</button>
                            </div>
                        </form>
                    </dialog>
                <?php endif; ?>
                <p class="small text-body-secondary mt-2 mb-0" id="refreshNote">Refreshing fetches the latest statement and can take a few minutes.</p>
            </div>
        </div>

        <?php if ($reportHtml !== null): ?>
            <div class="card jamaat-card">
                <div class="card-body p-2 p-md-3">
                    <iframe id="reportFrame" class="jamaat-report-frame" title="Sabeel statement report" srcdoc="<?= e($reportHtml) ?>"></iframe>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</main>

<script>
    (function () {
        var revokeDialog = document.getElementById('revokeDialog');
        if (revokeDialog) {
            document.getElementById('revokeExceptionButton').onclick = function () { revokeDialog.showModal(); };
            document.getElementById('cancelRevoke').onclick = function () { revokeDialog.close(); };
        }
        var dialog = document.getElementById('grantDialog');
        if (dialog) {
            document.getElementById('grantExceptionButton').onclick = function () { dialog.showModal(); };
            document.getElementById('cancelGrant').onclick = function () { dialog.close(); };
            const boxes = Array.from(dialog.querySelectorAll('[data-category]:enabled'));
            const confirm = dialog.querySelector('button[type="submit"]');
            confirm.disabled = !boxes.some(box => box.checked);
            boxes.forEach(box => {
                box.onchange = () => {
                    box.form.elements.namedItem('dates[' + box.dataset.category + ']').disabled = !box.checked;
                    confirm.disabled = !boxes.some(item => item.checked);
                };
            });
        }
        var form = document.getElementById('refreshForm');
        if (form) {
            form.addEventListener('submit', function () {
                var button = document.getElementById('refreshButton');
                var spinner = document.getElementById('refreshSpinner');
                var icon = document.getElementById('refreshIcon');
                var label = document.getElementById('refreshLabel');
                var note = document.getElementById('refreshNote');
                if (button) { button.disabled = true; }
                if (spinner) { spinner.classList.remove('d-none'); }
                if (icon) { icon.classList.add('d-none'); }
                if (label) { label.textContent = 'Generating…'; }
                if (note) { note.textContent = 'Fetching the latest statement. Please keep this page open.'; }
            });
        }

        var printButton = document.getElementById('printButton');
        if (printButton) {
            printButton.addEventListener('click', function () {
                var frame = document.getElementById('reportFrame');
                if (frame && frame.contentWindow) { frame.contentWindow.print(); }
            });
        }
    })();
</script>
<?php
jamaat_render_footer();
