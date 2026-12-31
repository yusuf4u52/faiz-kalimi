<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * One cached, fully-built Sabeel statement per Sabeel number, stored as JSON
 * under a cache directory. Building a statement means live per-member Faiz/Hoob
 * lookups on JamaatOnline (see SabeelReportBuilder), far more expensive than
 * reading back an already-built report, so jamaat/index.php serves the cached
 * copy when it exists and only rebuilds on a cache miss, a new day, or an
 * explicit refresh. A statement is only valid for the calendar day it was
 * generated on, since dues change from day to day. Contact details (`hof`) are
 * excluded from the cached JSON and loaded from jamaat_members at render time.
 */
final class SabeelReportCache
{
    public function __construct(private string $dir)
    {
    }

    /**
     * A cached statement is invalid once the calendar day rolls over, so the
     * first view on a new day rebuilds it instead of showing yesterday's dues.
     * The old file is left in place as a fallback if that build fails.
     *
     * @param array{generatedAt: int, fiscalYearLabel: string, report: array} $entry
     */
    public function isValidForToday(array $entry, ?int $now = null): bool
    {
        $generatedAt = (int) ($entry['generatedAt'] ?? 0);
        if ($generatedAt <= 0) {
            return false;
        }

        $now ??= time();

        return date('Y-m-d', $generatedAt) === date('Y-m-d', $now);
    }

    /**
     * @return array{generatedAt: int, fiscalYearLabel: string, report: array}|null
     *   Null if nothing has been cached yet for this Sabeel, or the file is
     *   unreadable/corrupt.
     */
    public function read(string $sabeelNo): ?array
    {
        $path = $this->path($sabeelNo);
        if (!is_file($path)) {
            return null;
        }

        $json = file_get_contents($path);
        if ($json === false) {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data)
            || !isset($data['generatedAt'], $data['fiscalYearLabel'], $data['report'])
            || !is_array($data['report'])
        ) {
            return null;
        }

        return $data;
    }

    /**
     * Writes via a temp-file-then-rename so a reader never sees a partially
     * written file, and a failed build leaves the previous good report intact.
     *
     * @return int Timestamp the report was generated at.
     */
    public function write(string $sabeelNo, array $report, string $fiscalYearLabel): int
    {
        $generatedAt = time();
        $data = [
            'generatedAt' => $generatedAt,
            'fiscalYearLabel' => $fiscalYearLabel,
            'report' => $report,
        ];

        if (!is_dir($this->dir) && !mkdir($this->dir, 0770, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("Could not create report cache directory: {$this->dir}");
        }

        $path = $this->path($sabeelNo);
        $tmpPath = $path . '.' . getmypid() . '.tmp';
        if (file_put_contents($tmpPath, json_encode($data, JSON_THROW_ON_ERROR)) === false) {
            throw new \RuntimeException("Could not write report cache file: $tmpPath");
        }

        if (!rename($tmpPath, $path)) {
            @unlink($tmpPath);
            throw new \RuntimeException("Could not activate report cache file: $path");
        }

        return $generatedAt;
    }

    private function path(string $sabeelNo): string
    {
        // Sabeel numbers are numeric, but never let a value reach the
        // filesystem verbatim: strip anything that could traverse or escape
        // the cache directory.
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', $sabeelNo) ?? '';

        return $this->dir . '/' . $safe . '.json';
    }
}
