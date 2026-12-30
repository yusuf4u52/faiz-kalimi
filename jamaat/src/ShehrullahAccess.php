<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Shared gate for the Shehrullah registration form, used by both
 * jamaat/index.php (issues the pass) and shehrullah/_access.php (verifies it).
 *
 * jamaat only checks that the statement shows all dues paid up, then hands the
 * member a short-lived, session-bound HMAC pass. Shehrullah itself enforces
 * the prescribed opening datetime configured in Shehrullah admin (IST) and
 * responds with an error if the form is accessed too early.
 */
final class ShehrullahAccess
{
    private const TIMEZONE = 'Asia/Kolkata';
    private const PASS_TTL_SECONDS = 30 * 60;
    private const SESSION_GRANT_SECONDS = 3 * 60 * 60;

    private static bool $dbChecked = false;
    private static ?int $dbStartsAt = null;

    /** @param array<string, mixed> $config */
    public static function secret(array $config): ?string
    {
        $secret = $config['shehrullah']['token_secret'] ?? '';

        return is_string($secret) && $secret !== '' && $secret !== 'CHANGE_ME' ? $secret : null;
    }

    /**
     * Parse an IST wall-clock datetime ('Y-m-d H:i:s' or 'Y-m-d\TH:i').
     */
    public static function parseIstDateTime(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $tz = new \DateTimeZone(self::TIMEZONE);
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $tz);
        if ($dt === false) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $tz);
        }
        if ($dt === false) {
            return null;
        }

        $errors = \DateTimeImmutable::getLastErrors();
        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $dt->getTimestamp();
    }

    /**
     * Opening time set in Shehrullah admin for the current Hijri year
     * (`kl_shehrullah_config.form_starts_at`, IST), or null when unset (fail
     * closed).
     */
    public static function formStartsAt(): ?int
    {
        if (self::$dbChecked) {
            return self::$dbStartsAt;
        }
        self::$dbChecked = true;

        if (!defined('DB_HOST') || !defined('DB_NAME') || !defined('DB_USER')) {
            return null;
        }

        try {
            $pdo = new \PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                defined('DB_PASS') ? DB_PASS : ''
            );
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $stmt = $pdo->query(
                'SELECT form_starts_at FROM kl_shehrullah_config '
                . 'WHERE start_eng_date < NOW() ORDER BY start_eng_date DESC LIMIT 1'
            );
            $value = $stmt !== false ? $stmt->fetchColumn() : false;
            self::$dbStartsAt = is_string($value) ? self::parseIstDateTime($value) : null;
        } catch (\Throwable $e) {
            error_log('[ShehrullahAccess] Could not read form_starts_at: ' . $e->getMessage());
            self::$dbStartsAt = null;
        }

        return self::$dbStartsAt;
    }

    public static function formStartsAtLabel(): ?string
    {
        $start = self::formStartsAt();
        if ($start === null) {
            return null;
        }

        return (new \DateTimeImmutable('@' . $start))
            ->setTimezone(new \DateTimeZone(self::TIMEZONE))
            ->format('d M Y, H:i') . ' IST';
    }

    public static function isFormOpen(?int $now = null): bool
    {
        $start = self::formStartsAt();

        return $start !== null && ($now ?? time()) >= $start;
    }

    /**
     * Build the signed pass embedded in the jamaat button link.
     *
     * @param array<string, mixed> $config
     */
    public static function makePass(array $config, string $sabeelNo, string $sessionId, ?int $now = null): ?string
    {
        $secret = self::secret($config);
        if ($secret === null || !ctype_digit($sabeelNo)) {
            return null;
        }

        $expires = ($now ?? time()) + self::PASS_TTL_SECONDS;
        $signature = hash_hmac('sha256', $sabeelNo . '.' . $expires . '.' . $sessionId, $secret);

        return $sabeelNo . '.' . $expires . '.' . $signature;
    }

    /**
     * @return string|null The authorised Sabeel number, or null if the pass is
     *   invalid, expired, or issued for another session.
     * @param array<string, mixed> $config
     */
    public static function verifyPass(array $config, string $token, string $sessionId, ?int $now = null): ?string
    {
        $secret = self::secret($config);
        if ($secret === null) {
            return null;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$sabeel, $expires, $signature] = $parts;
        if (!ctype_digit($sabeel) || !ctype_digit($expires) || (int) $expires < ($now ?? time())) {
            return null;
        }

        $expected = hash_hmac('sha256', $sabeel . '.' . $expires . '.' . $sessionId, $secret);

        return hash_equals($expected, $signature) ? $sabeel : null;
    }

    /** @return array{sabeel: string, expires: int} */
    public static function newSessionGrant(string $sabeel, ?int $now = null): array
    {
        return ['sabeel' => $sabeel, 'expires' => ($now ?? time()) + self::SESSION_GRANT_SECONDS];
    }
}
