<?php
/**
 * Access gate for the Shehrulla(h) registration form.
 *
 * The form is never reachable by typing/bookmarking a /shehrullah/ URL:
 * jamaat/index.php issues a short-lived HMAC pass only when a Sabeel's
 * statement shows all dues paid up. This file verifies that pass against the
 * shared secret in jamaat/config/config.php, binds it to the current PHP
 * session (so a copied link cannot be used in another browser), and keeps a
 * session-scoped grant for the Sabeel it was issued for.
 */

function shehrullah_access_secret(): ?string
{
    $configPath = __DIR__ . '/../jamaat/config/config.php';
    if (!is_file($configPath)) {
        return null;
    }

    $config = require $configPath;
    $secret = $config['shehrullah']['token_secret'] ?? '';

    return is_string($secret) && $secret !== '' && $secret !== 'CHANGE_ME' ? $secret : null;
}

/**
 * @return string|null The authorised Sabeel number, or null if the pass is
 *   invalid, expired, or was issued for another session.
 */
function shehrullah_verify_form_pass(string $token, string $secret): ?string
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }

    [$sabeel, $expires, $signature] = $parts;
    if (!ctype_digit($sabeel) || !ctype_digit($expires) || (int) $expires < time()) {
        return null;
    }

    $expected = hash_hmac('sha256', $sabeel . '.' . $expires . '.' . session_id(), $secret);

    return hash_equals($expected, $signature) ? $sabeel : null;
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
    $secret = shehrullah_access_secret();
    $token = isset($_GET['t']) && is_string($_GET['t']) ? $_GET['t'] : '';

    if ($token !== '' && $secret !== null) {
        $sabeel = shehrullah_verify_form_pass($token, $secret);
        if ($sabeel !== null) {
            $_SESSION['shehrullah_access'] = [
                'sabeel' => $sabeel,
                'expires' => time() + 3 * 60 * 60,
            ];
            header('Location: /shehrullah/input-attendees/' . base64_encode($sabeel));
            exit;
        }
    }

    $access = $_SESSION['shehrullah_access'] ?? null;
    if (is_array($access)
        && ctype_digit((string) ($access['sabeel'] ?? ''))
        && (int) ($access['expires'] ?? 0) > time()
    ) {
        return;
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
}
