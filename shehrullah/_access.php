<?php
/**
 * Access gate for the Shehrulla(h) registration form.
 *
 * The form is never reachable by typing/bookmarking a /shehrullah/ URL:
 * jamaat/index.php issues a short-lived HMAC pass only when a Sabeel's
 * statement shows all dues paid up. This file verifies that pass against the
 * shared secret in jamaat/config/config.php, binds it to the current PHP
 * session (so a copied link cannot be used in another browser), and enforces
 * the prescribed form opening datetime (IST) set in Shehrullah admin. Sabeel
 * numbers in the admin early-access list may enter before that opening time,
 * but still require a valid pass/session. Households in restricted sectors
 * (Hatimi Hills Phase 1 / Phase 2) are never allowed to fill the form.
 */

require_once __DIR__ . '/../jamaat/src/ShehrullahAccess.php';

use JamaatReport\ShehrullahAccess;

function shehrullah_config(): array
{
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/../jamaat/config/config.php';
    }

    return $config;
}

function shehrullah_render_form_denied(
    string $title,
    string $heading,
    string $icon,
    string $detailHtml,
    string $note
): void {
    unset($_SESSION['shehrullah_access']);
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css">
    </head>
    <body class="bg-light">
        <main class="container py-5">
            <div class="row justify-content-center">
                <div class="col-12 col-md-8 col-lg-6">
                    <div class="card shadow-sm">
                        <div class="card-body p-4 p-md-5 text-center">
                            <div class="display-6 mb-3" aria-hidden="true"><i class="bi <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"></i></div>
                            <h1 class="h4 mb-3"><?= htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') ?></h1>
                            <p class="text-body-secondary"><?= $detailHtml ?></p>
                            <p class="small text-body-secondary mb-0"><?= htmlspecialchars($note, ENT_QUOTES, 'UTF-8') ?></p>
                            <a class="btn btn-outline-secondary mt-4" href="/jamaat/index.php">Back to Sabeel Statement</a>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </body>
    </html>
    <?php
    exit;
}

function shehrullah_form_not_open(): void
{
    $label = ShehrullahAccess::formStartsAtLabel();
    $detail = $label !== null
        ? 'The Sherullah form opens at <strong>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</strong>.'
        : 'The form opening time has not been configured yet.';

    shehrullah_render_form_denied(
        'Sherullah Form Not Open Yet',
        'Sherullah Form Not Open Yet',
        'bi-clock',
        $detail,
        'Please try again after the scheduled time.'
    );
}

function shehrullah_form_restricted(): void
{
    $detail = 'This Sabeel belongs to Hatimi Hills Phase 1 or Phase 2 (Sector 7 / 13) '
        . 'and cannot fill the Sherullah form.';

    shehrullah_render_form_denied(
        'Sherullah Form Not Available',
        'Sherullah Form Not Available',
        'bi-shield-lock',
        htmlspecialchars($detail, ENT_QUOTES, 'UTF-8'),
        'Please contact the Jamaat office if you believe this is incorrect.'
    );
}

function shehrullah_form_unavailable(): void
{
    shehrullah_render_form_denied(
        'Sherullah Form Temporarily Unavailable',
        'Sherullah Form Temporarily Unavailable',
        'bi-exclamation-triangle',
        'We could not verify whether this Sabeel may use the Sherullah form.',
        'Please try again later or contact the Jamaat office.'
    );
}

function shehrullah_deny_access(): void
{
    unset($_SESSION['shehrullah_access']);
    header('Location: /jamaat/index.php?shehrullah=blocked');
    exit;
}

function shehrullah_is_print_request(): bool
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    return is_string($path) && preg_match('#/shehrullah/print-form(?:/|$)#', $path) === 1;
}

function shehrullah_valid_grant(string $sessionKey, ?string $sabeel = null): bool
{
    $grant = $_SESSION[$sessionKey] ?? null;
    if (!is_array($grant)
        || !ctype_digit((string) ($grant['sabeel'] ?? ''))
        || (int) ($grant['expires'] ?? 0) <= time()
    ) {
        return false;
    }

    return $sabeel === null || hash_equals((string) $grant['sabeel'], $sabeel);
}

/**
 * Enforces the Sabeel-specific part of the form policy: restricted household
 * sectors and the opening datetime / early-access allowlist.
 */
function shehrullah_assert_form_access(string $sabeel): void
{
    switch (ShehrullahAccess::formAccessState($sabeel)) {
        case 'allowed':
            return;
        case 'restricted_sector':
            shehrullah_form_restricted();
            break;
        case 'unavailable':
            shehrullah_form_unavailable();
            break;
        default:
            shehrullah_form_not_open();
            break;
    }
    exit;
}

/**
 * Runs before any Shehrullah view is routed. A valid ?t= pass is exchanged for
 * a session grant and redirected straight to the form, keeping the pass out of
 * the address bar and browser history. Print passes are separate: they only
 * grant access to the print view and do not allow opening or editing the form.
 */
function shehrullah_enforce_access(): void
{
    $config = shehrullah_config();
    $token = isset($_GET['t']) && is_string($_GET['t']) ? $_GET['t'] : '';
    if ($token !== '') {
        $sabeel = ShehrullahAccess::verifyPass($config, $token, session_id());
        if ($sabeel !== null) {
            shehrullah_assert_form_access($sabeel);
            $_SESSION['shehrullah_access'] = ShehrullahAccess::newSessionGrant($sabeel);
            header('Location: /shehrullah/input-attendees/' . base64_encode($sabeel));
            exit;
        }

        $printSabeel = ShehrullahAccess::verifyPrintPass($config, $token, session_id());
        if ($printSabeel !== null) {
            $_SESSION['shehrullah_print_access'] = ShehrullahAccess::newSessionGrant($printSabeel);
            header('Location: /shehrullah/print-form/' . base64_encode($printSabeel));
            exit;
        }
    }

    // Already-submitted forms stay printable after the form closes. Both a
    // print grant and an existing form grant prove ownership of the Sabeel.
    if (shehrullah_is_print_request()) {
        if (shehrullah_valid_grant('shehrullah_print_access')
            || shehrullah_valid_grant('shehrullah_access')
        ) {
            return;
        }
        shehrullah_deny_access();
    }

    $access = $_SESSION['shehrullah_access'] ?? null;
    if (is_array($access)
        && ctype_digit((string) ($access['sabeel'] ?? ''))
        && (int) ($access['expires'] ?? 0) > time()
    ) {
        shehrullah_assert_form_access((string) $access['sabeel']);
        return;
    }

    if (!ShehrullahAccess::isFormOpen()) {
        shehrullah_form_not_open();
    }

    shehrullah_deny_access();
}

/**
 * Stops a member with a pass for their own Sabeel from using the Sabeel search
 * box or a crafted URL to reach a different Sabeel's form.
 */
function shehrullah_assert_sabeel_allowed(string $sabeel): void
{
    $access = $_SESSION['shehrullah_access'] ?? null;
    if (!is_array($access)
        || (string) ($access['sabeel'] ?? '') !== $sabeel
        || (int) ($access['expires'] ?? 0) <= time()
    ) {
        shehrullah_deny_access();
    }

    shehrullah_assert_form_access($sabeel);
}

/**
 * Printing an already-submitted form is allowed with either a print pass or
 * the form session grant for the same Sabeel. It is not tied to the form
 * opening time, so members can reprint later.
 */
function shehrullah_assert_print_allowed(string $sabeel): void
{
    $sabeel = trim($sabeel);
    if (shehrullah_valid_grant('shehrullah_print_access', $sabeel)
        || shehrullah_valid_grant('shehrullah_access', $sabeel)
    ) {
        return;
    }

    shehrullah_deny_access();
}
