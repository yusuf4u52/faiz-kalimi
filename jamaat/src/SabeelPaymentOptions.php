<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Resolves the UPI payment options for the on-screen statement. This is the
 * web-view counterpart to the Pay/QR controls in SabeelReportRenderer (which
 * stays unchanged for the emailed and printed statement).
 */
final class SabeelPaymentOptions
{
    public function __construct(
        private array $upiPayees,
        private string $currencySymbol
    ) {
    }

    /**
     * @param array{
     *     sabeelNo: string,
     *     sabeelLines: array<int, array{sabeelType: string, grade: string, outstanding: float, outstandingTillYearEnd: float}>,
     *     faizDue: float,
     *     hoobLines: array<int, array{hoobName: string, takhmeenYear: string, due: float}>,
     *     madresaLines: array<int, array{studentName: string, standard: string, due: float}>
     * } $report
     * @return list<array{
     *     id: string,
     *     section: string,
     *     section_label: string,
     *     title: string,
     *     subtitle: string,
     *     amount: float,
     *     amount_formatted: string,
     *     note: string,
     *     vpa: string,
     *     upi_link: string
     * }>
     */
    public function build(array $report): array
    {
        $items = [];
        $sabeelNo = (string) $report['sabeelNo'];

        $sabeelPayee = $this->sectionPayee('sabeel');
        if ($sabeelPayee !== null) {
            foreach ($report['sabeelLines'] as $index => $line) {
                $amount = (float) $line['outstandingTillYearEnd'];
                $title = trim((string) $line['sabeelType']);
                $items[] = $this->item(
                    'sabeel',
                    'Sabeel',
                    $title !== '' ? $title : 'Sabeel',
                    trim((string) $line['grade']) !== '' ? 'Grade ' . trim((string) $line['grade']) : '',
                    $amount,
                    'Sabeel ' . $sabeelNo . ' - ' . $line['sabeelType'],
                    $sabeelPayee,
                    'sabeel-' . $index
                );
            }
        }

        $faizPayee = $this->sectionPayee('faiz');
        if ($faizPayee !== null) {
            $items[] = $this->item(
                'faiz',
                'Faiz',
                'Faiz dues',
                'Previous and current dues',
                (float) $report['faizDue'],
                'Sabeel ' . $sabeelNo . ' - FMB',
                $faizPayee,
                'faiz'
            );
        }

        foreach ($report['hoobLines'] as $index => $line) {
            $hoobPayee = $this->hoobPayee((string) $line['hoobName']);
            if ($hoobPayee === null) {
                continue;
            }

            $hoobName = trim((string) $line['hoobName']);
            $items[] = $this->item(
                'hoob',
                'Hoob',
                $hoobName !== '' ? $hoobName : 'Hoob',
                'Year ' . self::formatHoobYear((string) $line['takhmeenYear']),
                (float) $line['due'],
                'Sabeel ' . $sabeelNo . ' - ' . $line['hoobName'] . ' - ' . self::formatHoobYearShort((string) $line['takhmeenYear']),
                $hoobPayee,
                'hoob-' . $index
            );
        }

        $madresaPayee = $this->sectionPayee('madresa');
        if ($madresaPayee !== null) {
            foreach ($report['madresaLines'] as $index => $line) {
                $studentName = trim((string) $line['studentName']);
                $items[] = $this->item(
                    'madresa',
                    'Madresa',
                    $studentName !== '' ? $studentName : 'Madresa fee',
                    trim((string) $line['standard']),
                    (float) $line['due'],
                    'Sabeel ' . $sabeelNo . ' - Madresa',
                    $madresaPayee,
                    'madresa-' . $index
                );
            }
        }

        return array_values(array_filter($items));
    }

    /**
     * @param array{vpa: string, payee_name: string, mc: string} $payee
     * @return array{
     *     id: string,
     *     section: string,
     *     section_label: string,
     *     title: string,
     *     subtitle: string,
     *     amount: float,
     *     amount_formatted: string,
     *     note: string,
     *     vpa: string,
     *     upi_link: string
     * }|null
     */
    private function item(
        string $section,
        string $sectionLabel,
        string $title,
        string $subtitle,
        float $amount,
        string $note,
        array $payee,
        string $id
    ): ?array {
        if ($amount <= 0) {
            return null;
        }

        return [
            'id' => $id,
            'section' => $section,
            'section_label' => $sectionLabel,
            'title' => $title,
            'subtitle' => $subtitle,
            'amount' => $amount,
            'amount_formatted' => $this->money($amount),
            'note' => $note,
            'vpa' => $payee['vpa'],
            'upi_link' => $this->upiPayLink($payee, $amount, $note),
        ];
    }

    /**
     * Builds a NPCI-compliant upi:// deep link, matching the one used by the
     * report renderer: `pa` is the payee VPA, `pn` the explicit payee name,
     * `am` the amount and `tr` a unique transaction reference.
     *
     * @param array{vpa: string, payee_name: string, mc: string} $payee
     */
    private function upiPayLink(array $payee, float $amount, string $note): string
    {
        $params = [
            'pa' => $payee['vpa'],
            'pn' => $payee['payee_name'],
            'cu' => 'INR',
            'am' => number_format($amount, 2, '.', ''),
            // UPI's note field is limited to 50 characters.
            'tn' => mb_substr($note, 0, 50),
            // Unique transaction reference; max 35 chars in the UPI spec.
            'tr' => 'SBL' . strtoupper(bin2hex(random_bytes(8))),
        ];

        if ($payee['mc'] !== '') {
            $params['mc'] = $payee['mc'];
        }

        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        // '@' is allowed unescaped in a UPI deep link and some apps are picky about %40.
        return 'upi://pay?' . str_replace('%40', '@', $query);
    }

    /**
     * @return array{vpa: string, payee_name: string, mc: string}|null
     */
    private function sectionPayee(string $section): ?array
    {
        return $this->resolvePayee($this->upiPayees[$section] ?? null);
    }

    /**
     * @return array{vpa: string, payee_name: string, mc: string}|null
     */
    private function hoobPayee(string $hoobName): ?array
    {
        $byName = $this->upiPayees['hoob'] ?? [];
        if (!is_array($byName) || $byName === []) {
            return null;
        }

        $normalized = self::normalizeName($hoobName);
        foreach ($byName as $name => $entry) {
            if (self::normalizeName((string) $name) === $normalized) {
                return $this->resolvePayee($entry);
            }
        }

        return null;
    }

    /**
     * Each configured payee must provide both a VPA and an explicit payee name
     * (see config.example.php); otherwise that section gets no Pay controls.
     *
     * @param mixed $entry
     * @return array{vpa: string, payee_name: string, mc: string}|null
     */
    private function resolvePayee($entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }

        $vpa = trim((string) ($entry['vpa'] ?? ''));
        $payeeName = trim((string) ($entry['payee_name'] ?? ''));
        if ($vpa === '' || $payeeName === '') {
            return null;
        }

        $mc = trim((string) ($entry['mc'] ?? ''));

        return [
            'vpa' => $vpa,
            'payee_name' => $payeeName,
            'mc' => preg_match('/^\d{4}$/', $mc) === 1 ? $mc : '',
        ];
    }

    /**
     * Hoob names come from a scraped page, so match ignoring case, spacing and
     * punctuation ("Eid-ul-Adha Zabihat" == "eid ul adha zabihat").
     */
    private static function normalizeName(string $name): string
    {
        $name = strtolower(trim($name));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $name) ?? $name);
    }

    private static function formatHoobYearShort(string $takhmeenYear): string
    {
        if (!ctype_digit($takhmeenYear)) {
            return $takhmeenYear;
        }

        return $takhmeenYear . '-' . ((int) $takhmeenYear + 1);
    }

    private static function formatHoobYear(string $takhmeenYear): string
    {
        if (!ctype_digit($takhmeenYear)) {
            return $takhmeenYear;
        }

        return $takhmeenYear . ' - ' . ((int) $takhmeenYear + 1);
    }

    private function money(float $amount): string
    {
        return $this->currencySymbol . number_format($amount, 2);
    }
}
