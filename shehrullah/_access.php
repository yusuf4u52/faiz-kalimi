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
 * but still require a valid pass/session.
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

function shehrullah_form_not_open(): void
{
    unset($_SESSION['shehrullah_access']);
    http_response_code(403);

    $label = ShehrullahAccess::formStartsAtLabel();
    $detail = $label !== null
        ? 'The Sherullah form opens at <strong>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</strong>.'
        : 'The form opening time has not been configured yet.';

    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Sherullah Form Not Open Yet</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css">
    </head>
    <body class="bg-light">
        <main class="container py-5">
            <div class="row justify-content-center">
                <div class="col-12 col-md-8 col-lg-6">
                    <div class="card shadow-sm">
                        <div class="card-body p-4 p-md-5 text-center">
                            <div class="display-6 mb-3" aria-hidden="true"><i class="bi bi-clock"></i></div>
                            <h1 class="h4 mb-3">Sherullah Form Not Open Yet</h1>
                            <p class="text-body-secondary"><?= $detail ?></p>
                            <p class="small text-body-secondary mb-0">Please try again after the scheduled time.</p>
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

function shehrullah_deny_access(): void
{
    unset($_SESSION['shehrullah_access']);
    header('Location: /jamaat/index.php?shehrullah=blocked');
    exit;
}

/**
 * Runs before any Shehrullah view is routed. A valid ?t= pass is exchanged for
 * a session grant and redirected straight to the form, keeping the pass out of
 * the address bar and browser history.
 */
function shehrullah_enforce_access(): void
{
    $token = isset($_GET['t']) && is_string($_GET['t']) ? $_GET['t'] : '';
    if ($token !== '') {
        $sabeel = ShehrullahAccess::verifyPass(shehrullah_config(), $token, session_id());
        if ($sabeel !== null) {
            if (!ShehrullahAccess::canAccessForm($sabeel)) {
                shehrullah_form_not_open();
            }
            $_SESSION['shehrullah_access'] = ShehrullahAccess::newSessionGrant($sabeel);
            header('Location: /shehrullah/input-attendees/' . base64_encode($sabeel));
            exit;
        }
    }

    $access = $_SESSION['shehrullah_access'] ?? null;
    if (is_array($access)
        && ctype_digit((string) ($access['sabeel'] ?? ''))
        && (int) ($access['expires'] ?? 0) > time()
    ) {
        if (ShehrullahAccess::canAccessForm((string) $access['sabeel'])) {
            return;
        }
        shehrullah_form_not_open();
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

    if (!ShehrullahAccess::canAccessForm($sabeel)) {
        shehrullah_form_not_open();
    }
}
