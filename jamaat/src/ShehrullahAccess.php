<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Shared gate for the Shehrullah registration form, used by both
 * jamaat/index.php (issues the pass) and shehrullah/_access.php (verifies it).
 *
 * jamaat only checks that the statement shows all dues paid up, then hands the
 * member a short-lived, session-bound HMAC pass. Shehrullah itself enforces
 * the prescribed opening datetime configured in Shehrullah admin (IST),
 * restricted household sectors, and responds with an error if the form is
 * accessed too early or not available.
 */
final class ShehrullahAccess
{
    private const TIMEZONE = 'Asia/Kolkata';
    private const PASS_TTL_SECONDS = 30 * 60;
    private const SESSION_GRANT_SECONDS = 3 * 60 * 60;
    /** @var list<string> */
    private const RESTRICTED_SECTORS = ['7', '13'];

    private static bool $dbChecked = false;
    private static ?\PDO $db = null;
    private static ?int $dbStartsAt = null;
    /** @var list<string> */
    private static array $dbEarlyAccessSabeels = [];
    /** @var array<string, bool> */
    private static array $sectorRestrictionCache = [];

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
     * Parse a comma, space, semicolon or newline separated list of Sabeel
     * numbers into a unique list of numeric strings.
     *
     * @return list<string>
     */
    public static function parseSabeelList(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return [];
        }

        $seen = [];
        $sabeels = [];
        foreach ($parts as $part) {
            if (!ctype_digit($part)) {
                continue;
            }
            if (!isset($seen[$part])) {
                $seen[$part] = true;
                $sabeels[] = $part;
            }
        }

        return $sabeels;
    }

    /**
     * Load the active year's opening datetime and early-access Sabeel list
     * from `kl_shehrullah_config` once per request.
     */
    private static function loadDbConfig(): void
    {
        if (self::$dbChecked) {
            return;
        }
        self::$dbChecked = true;

        if (!defined('DB_HOST') || !defined('DB_NAME') || !defined('DB_USER')) {
            return;
        }

        try {
            $pdo = new \PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                defined('DB_PASS') ? DB_PASS : ''
            );
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            self::$db = $pdo;
            try {
                $stmt = $pdo->query(
                    'SELECT form_starts_at, early_access_sabeels FROM kl_shehrullah_config '
                    . 'WHERE start_eng_date < NOW() ORDER BY start_eng_date DESC LIMIT 1'
                );
                $row = $stmt !== false ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;
            } catch (\Throwable $columnError) {
                // Databases not yet migrated to early_access_sabeels.
                $stmt = $pdo->query(
                    'SELECT form_starts_at FROM kl_shehrullah_config '
                    . 'WHERE start_eng_date < NOW() ORDER BY start_eng_date DESC LIMIT 1'
                );
                $row = $stmt !== false ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;
            }

            if (is_array($row)) {
                $startsAt = $row['form_starts_at'] ?? '';
                self::$dbStartsAt = is_string($startsAt) ? self::parseIstDateTime($startsAt) : null;
                $earlyAccess = $row['early_access_sabeels'] ?? '';
                self::$dbEarlyAccessSabeels = is_string($earlyAccess) ? self::parseSabeelList($earlyAccess) : [];
            }
        } catch (\Throwable $e) {
            error_log('[ShehrullahAccess] Could not read Shehrullah config: ' . $e->getMessage());
            self::$db = null;
            self::$dbStartsAt = null;
            self::$dbEarlyAccessSabeels = [];
        }
    }

    /**
     * Whether the household sector for a Sabeel is restricted (Hatimi Hills
     * Phase 1 / Phase 2). Returns null when the sector lookup fails, so callers
     * can fail closed instead of silently allowing access.
     */
    public static function isRestrictedSabeel(string $sabeel): ?bool
    {
        $sabeel = trim($sabeel);
        if ($sabeel === '' || !ctype_digit($sabeel)) {
            return false;
        }
        if (array_key_exists($sabeel, self::$sectorRestrictionCache)) {
            return self::$sectorRestrictionCache[$sabeel];
        }

        self::loadDbConfig();
        if (self::$db === null) {
            return null;
        }

        try {
            $stmt = self::$db->prepare(
                "SELECT TRIM(sector) FROM jamaat_members
                 WHERE sabeel_no = ? AND member_type = 'HOF'
                 ORDER BY its_no = hof_its DESC
                 LIMIT 1"
            );
            $stmt->execute([$sabeel]);
            $sector = $stmt->fetchColumn();
            $restricted = $sector !== false
                && in_array(trim((string) $sector), self::RESTRICTED_SECTORS, true);
            self::$sectorRestrictionCache[$sabeel] = $restricted;

            return $restricted;
        } catch (\Throwable $e) {
            error_log('[ShehrullahAccess] Could not read sector for Sabeel: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Opening time set in Shehrullah admin for the current Hijri year
     * (`kl_shehrullah_config.form_starts_at`, IST), or null when unset (fail
     * closed).
     */
    public static function formStartsAt(): ?int
    {
        self::loadDbConfig();

        return self::$dbStartsAt;
    }

    public static function isEarlyAccessSabeel(string $sabeel): bool
    {
        $sabeel = trim($sabeel);
        if ($sabeel === '') {
            return false;
        }

        self::loadDbConfig();

        return in_array($sabeel, self::$dbEarlyAccessSabeels, true);
    }

    /**
     * Whether the form may be accessed at this time for the given Sabeel.
     * A restricted sector always wins. The allowlist only bypasses the opening
     * datetime; pass, session and Sabeel-ownership checks are still required
     * by the caller.
     *
     * @return 'allowed'|'restricted_sector'|'not_open'|'unavailable'
     */
    public static function formAccessState(?string $sabeel = null, ?int $now = null): string
    {
        if ($sabeel !== null) {
            $restricted = self::isRestrictedSabeel($sabeel);
            if ($restricted === true) {
                return 'restricted_sector';
            }
            if ($restricted === null) {
                return 'unavailable';
            }
        }

        if (self::isFormOpen($now)) {
            return 'allowed';
        }

        return $sabeel !== null && self::isEarlyAccessSabeel($sabeel)
            ? 'allowed'
            : 'not_open';
    }

    public static function canAccessForm(?string $sabeel = null, ?int $now = null): bool
    {
        return self::formAccessState($sabeel, $now) === 'allowed';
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

    /**
     * Build a pass that only allows printing an already-submitted form. It is
     * deliberately signed differently from a form-entry pass, so it cannot be
     * used to open or edit the form.
     *
     * @param array<string, mixed> $config
     */
    public static function makePrintPass(array $config, string $sabeelNo, string $sessionId, ?int $now = null): ?string
    {
        $secret = self::secret($config);
        if ($secret === null || !ctype_digit($sabeelNo)) {
            return null;
        }

        $expires = ($now ?? time()) + self::PASS_TTL_SECONDS;
        $signature = hash_hmac('sha256', 'print.' . $sabeelNo . '.' . $expires . '.' . $sessionId, $secret);

        return $sabeelNo . '.' . $expires . '.' . $signature;
    }

    /**
     * @param array<string, mixed> $config
     * @return string|null The authorised Sabeel number, or null if the pass is
     *   invalid, expired, issued for another session, or is not a print pass.
     */
    public static function verifyPrintPass(array $config, string $token, string $sessionId, ?int $now = null): ?string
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

        $expected = hash_hmac('sha256', 'print.' . $sabeel . '.' . $expires . '.' . $sessionId, $secret);

        return hash_equals($expected, $signature) ? $sabeel : null;
    }

    /** @return array{sabeel: string, expires: int} */
    public static function newSessionGrant(string $sabeel, ?int $now = null): array
    {
        return ['sabeel' => $sabeel, 'expires' => ($now ?? time()) + self::SESSION_GRANT_SECONDS];
    }
}
