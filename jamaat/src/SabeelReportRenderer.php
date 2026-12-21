<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Renders a Sabeel report (see SabeelReportBuilder) as a print-ready HTML
 * document that Dompdf can turn into a PDF.
 */
final class SabeelReportRenderer
{
    /**
     * @param array{
     *     sabeel?: string,
     *     faiz?: string,
     *     madresa?: string,
     *     hoob?: array<string, string>
     * } $upiPayees VPA to collect each section; Hoob entries are matched on the
     *   Hoob name. An empty array disables the Pay buttons entirely (e.g. for
     *   the emailed PDF, where the links would not be tappable anyway).
     */
    public function __construct(
        private string $orgName,
        private string $currencySymbol,
        private array $upiPayees = []
    ) {
    }

    /**
     * @param array{
     *     sabeelNo: string,
     *     itsNo: string,
     *     hof: array<string, string>,
     *     sabeelLines: array<int, array{sabeelType: string, grade: string, outstanding: float, outstandingTillYearEnd: float}>,
     *     sabeelTotal: float,
     *     sabeelTotalTillYearEnd: float,
     *     faizPreviousDue: float,
     *     faizCurrentDue: float,
     *     faizDue: float,
     *     hoobLines: array<int, array{hoobName: string, takhmeenYear: string, due: float}>,
     *     hoobTotal: float,
     *     madresaLines: array<int, array{studentName: string, standard: string, due: float}>,
     *     madresaTotal: float,
     *     grandTotal: float
     * } $report
     */
    public function render(array $report, string $fiscalYearLabel, string $generatedOn): string
    {
        $hof = $report['hof'];

        $sabeelNoRaw = $report['sabeelNo'];
        $sabeelUpiId = (string) ($this->upiPayees['sabeel'] ?? '');
        $showSabeelPay = $sabeelUpiId !== '';
        $sabeelPayHeader = $showSabeelPay ? '<th class="pay">Pay</th>' : '';
        $sabeelPayTotalCell = $showSabeelPay ? '<td class="pay"></td>' : '';

        $sabeelRows = '';
        foreach ($report['sabeelLines'] as $line) {
            $sabeelRows .= sprintf(
                '<tr><td>%s</td><td>%s</td><td class="right">%s</td><td class="right">%s</td>%s</tr>',
                $this->esc($line['sabeelType']),
                $this->esc($line['grade']),
                $this->esc($this->formatOutstanding($line['outstanding'])),
                $this->esc($this->formatOutstanding($line['outstandingTillYearEnd'])),
                $showSabeelPay
                    ? $this->payCell(
                        $sabeelUpiId,
                        $line['outstandingTillYearEnd'],
                        'Sabeel ' . $sabeelNoRaw . ' - ' . $line['sabeelType']
                    )
                    : ''
            );
        }

        $hoobSection = $this->renderLineItemsSection(
            'Hoob',
            'Hoob',
            'Year',
            'Hoob Total',
            array_map(function (array $l) use ($sabeelNoRaw): array {
                return [
                    $l['hoobName'],
                    self::formatHoobYear($l['takhmeenYear']),
                    $l['due'],
                    $this->hoobUpiId($l['hoobName']),
                    'Sabeel ' . $sabeelNoRaw . ' - ' . $l['hoobName'] . ' - ' . self::formatHoobYearShort($l['takhmeenYear']),
                ];
            }, $report['hoobLines']),
            $report['hoobTotal']
        );

        $madresaSection = $this->renderLineItemsSection(
            'Madresa',
            'Student',
            'Standard',
            'Madresa Total',
            array_map(fn (array $l) => [
                $l['studentName'],
                $l['standard'],
                $l['due'],
                (string) ($this->upiPayees['madresa'] ?? ''),
                'Sabeel ' . $sabeelNoRaw . ' - Madresa',
            ], $report['madresaLines']),
            $report['madresaTotal']
        );

        $orgName = $this->esc($this->orgName);
        $fiscalYearLabel = $this->esc($fiscalYearLabel);
        $sabeelNo = $this->esc($report['sabeelNo']);
        $itsNo = $this->esc($report['itsNo']);
        $hofName = $this->esc($hof['fullname'] ?? '');
        $sabeelTotal = $this->esc($this->formatOutstanding($report['sabeelTotal']));
        $sabeelTotalTillYearEnd = $this->esc($this->formatOutstanding($report['sabeelTotalTillYearEnd']));
        $faizPreviousDue = $this->esc($this->formatOutstanding($report['faizPreviousDue']));
        $faizCurrentDue = $this->esc($this->formatOutstanding($report['faizCurrentDue']));
        $faizTotalDue = $this->esc($this->formatOutstanding($report['faizDue']));
        $grandTotal = $this->esc($this->formatOutstanding($report['grandTotal']));
        $faizUpiId = (string) ($this->upiPayees['faiz'] ?? '');
        $showFaizPay = $faizUpiId !== '';
        $faizPayHeader = $showFaizPay ? '<th class="pay">Pay</th>' : '';
        $faizPayCell = $showFaizPay
            ? $this->payCell($faizUpiId, $report['faizDue'], 'Sabeel ' . $sabeelNoRaw . ' - FMB')
            : '';
        $generatedOn = $this->esc($generatedOn);

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #222; }
    h1 { font-size: 18px; margin-bottom: 0; }
    h2 { font-size: 14px; margin: 20px 0 0; }
    .subtitle { color: #666; margin-top: 2px; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th, td { border: 1px solid #ccc; padding: 6px 8px; text-align: left; }
    th { background: #f2f2f2; }
    td.right, th.right { text-align: right; }
    td.pay, th.pay { text-align: center; white-space: nowrap; }
    a.pay-link { background: #14532d; border-radius: 4px; color: #fff; display: inline-block; font-size: 10px; font-weight: bold; padding: 3px 10px; text-decoration: none; }
    .meta { margin-top: 12px; }
    .meta td { border: none; padding: 2px 8px 2px 0; }
    tfoot td { font-weight: bold; border-top: 2px solid #333; }
    .grand-total { margin-top: 20px; font-size: 14px; }
    .grand-total table { margin-top: 6px; }
    .footer { margin-top: 24px; color: #888; font-size: 10px; }
</style>
</head>
<body>
    <h1>{$orgName}</h1>
    <div class="subtitle">Statement of Dues &mdash; {$fiscalYearLabel}</div>

    <table class="meta">
        <tr><td><strong>Sabeel No.</strong></td><td>{$sabeelNo}</td></tr>
        <tr><td><strong>Head of Family</strong></td><td>{$hofName}</td></tr>
        <tr><td><strong>ITS No.</strong></td><td>{$itsNo}</td></tr>
    </table>

    <h2>Sabeel</h2>
    <table>
        <thead>
            <tr><th>Sabeel Type</th><th>Grade</th><th class="right">Outstanding (Till Date)</th><th class="right">Outstanding (Till Year-End)</th>{$sabeelPayHeader}</tr>
        </thead>
        <tbody>
            {$sabeelRows}
        </tbody>
        <tfoot>
            <tr><td colspan="2">Sabeel Total</td><td class="right">{$sabeelTotal}</td><td class="right">{$sabeelTotalTillYearEnd}</td>{$sabeelPayTotalCell}</tr>
        </tfoot>
    </table>

    <h2>Faiz</h2>
    <table>
        <thead>
            <tr><th class="right">Previous Due</th><th class="right">Current Due</th><th class="right">Total</th>{$faizPayHeader}</tr>
        </thead>
        <tbody>
            <tr><td class="right">{$faizPreviousDue}</td><td class="right">{$faizCurrentDue}</td><td class="right">{$faizTotalDue}</td>{$faizPayCell}</tr>
        </tbody>
    </table>

    {$hoobSection}

    {$madresaSection}

    <div class="grand-total">
        <table>
            <tr><td><strong>Grand Total</strong></td><td class="right"><strong>{$grandTotal}</strong></td></tr>
        </table>
    </div>

    <div class="footer">Generated on {$generatedOn}. This is a system-generated statement; please contact the jamaat office for any queries.</div>
</body>
</html>
HTML;
    }

    /**
     * Renders a Hoob/Madresa-shaped section (a label + secondary column + due,
     * with a totals row) — empty string if there are no lines, so the section
     * (including its heading) simply doesn't appear for a HOF with nothing
     * pending in that category.
     *
     * @param array<int, array{0: string, 1: string, 2: float, 3?: ?string, 4?: string}> $lines Each: [label, secondary column, due, UPI ID, UPI note].
     */
    private function renderLineItemsSection(
        string $heading,
        string $labelColumn,
        string $secondaryColumn,
        string $totalLabel,
        array $lines,
        float $total
    ): string {
        if ($lines === []) {
            return '';
        }

        $showPay = false;
        foreach ($lines as $line) {
            if (($line[3] ?? '') !== '') {
                $showPay = true;
                break;
            }
        }

        $rows = '';
        foreach ($lines as $line) {
            [$label, $secondary, $due] = $line;
            $rows .= sprintf(
                '<tr><td>%s</td><td>%s</td><td class="right">%s</td>%s</tr>',
                $this->esc($label),
                $this->esc($secondary),
                $this->esc($this->formatOutstanding($due)),
                $showPay ? $this->payCell($line[3] ?? null, $due, $line[4] ?? '') : ''
            );
        }

        $heading = $this->esc($heading);
        $labelColumn = $this->esc($labelColumn);
        $secondaryColumn = $this->esc($secondaryColumn);
        $totalLabel = $this->esc($totalLabel);
        $totalFormatted = $this->esc($this->formatOutstanding($total));
        $payHeader = $showPay ? '<th class="pay">Pay</th>' : '';
        $payTotalCell = $showPay ? '<td class="pay"></td>' : '';

        return <<<HTML
    <h2>{$heading}</h2>
    <table>
        <thead>
            <tr><th>{$labelColumn}</th><th>{$secondaryColumn}</th><th class="right">Due</th>{$payHeader}</tr>
        </thead>
        <tbody>
            {$rows}
        </tbody>
        <tfoot>
            <tr><td colspan="2">{$totalLabel}</td><td class="right">{$totalFormatted}</td>{$payTotalCell}</tr>
        </tfoot>
    </table>
HTML;
    }

    /**
     * Renders the Pay cell for a line: a UPI deep link that opens the payer's
     * UPI app with the amount pre-filled. Empty when the line has no VPA
     * configured or nothing is payable (paid up or an advance).
     */
    private function payCell(?string $upiId, float $amount, string $note): string
    {
        if ($upiId === null || $upiId === '' || $amount <= 0) {
            return '<td class="pay"></td>';
        }

        $href = $this->esc($this->upiPayLink($upiId, $amount, $note));
        $title = $this->esc($note);

        return '<td class="pay"><a class="pay-link" href="' . $href . '" target="_top" rel="noopener" title="' . $title . '">Pay</a></td>';
    }

    /**
     * Builds a upi:// deep link. `pa` is the routing key; there is deliberately
     * no `pn` (payee name) - UPI apps resolve and show the name registered
     * against the VPA, and a wrong hint is worse than none.
     */
    private function upiPayLink(string $upiId, float $amount, string $note): string
    {
        $query = http_build_query([
            'pa' => $upiId,
            'cu' => 'INR',
            // UPI apps accept a whole-rupee amount; no decimal point, rounded down.
            'am' => (string) (int) floor($amount),
            // UPI's note field is limited to 50 characters.
            'tn' => mb_substr($note, 0, 50),
        ], '', '&', PHP_QUERY_RFC3986);

        // '@' is allowed unescaped in a UPI deep link and some apps are picky about %40.
        return 'upi://pay?' . str_replace('%40', '@', $query);
    }

    private function hoobUpiId(string $hoobName): ?string
    {
        $byName = $this->upiPayees['hoob'] ?? [];
        if (!is_array($byName) || $byName === []) {
            return null;
        }

        $normalized = self::normalizeName($hoobName);
        foreach ($byName as $name => $upiId) {
            if ((string) $upiId !== '' && self::normalizeName((string) $name) === $normalized) {
                return (string) $upiId;
            }
        }

        return null;
    }

    /**
     * Hoob names come from a scraped page, so match ignoring case, spacing and
     * punctuation ("Eid-ul-Adha Zabihat" == "eid ul adha zabihat"). Add
     * spelling variants to config when a name doesn't match.
     */
    private static function normalizeName(string $name): string
    {
        $name = strtolower(trim($name));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $name) ?? $name);
    }

    /**
     * The year range used in the UPI note. takhmeenYear is often a single start
     * year ('1447' -> '1447-1448'), but may already be a range.
     */
    private static function formatHoobYearShort(string $takhmeenYear): string
    {
        if (!ctype_digit($takhmeenYear)) {
            return $takhmeenYear;
        }

        return $takhmeenYear . '-' . ((int) $takhmeenYear + 1);
    }

    /**
     * Hoob's takhmeenYear is scraped as a single year (e.g. '1447'), unlike
     * Faiz's own '1447-1448' range — displayed here as a range too for
     * consistency, since a Hoob pledge spans into the following year.
     */
    private static function formatHoobYear(string $takhmeenYear): string
    {
        if (!ctype_digit($takhmeenYear)) {
            return $takhmeenYear;
        }

        return $takhmeenYear . ' - ' . ((int) $takhmeenYear + 1);
    }

    /**
     * Negative outstanding means the member has paid ahead (an advance/credit);
     * positive means it's owed. Showing the bare signed number would be easy to
     * misread as the opposite, so the sign is spelled out instead.
     */
    private function formatOutstanding(float $amount): string
    {
        if ($amount < 0) {
            return $this->money(abs($amount)) . ' (Advance)';
        }
        if ($amount > 0) {
            return $this->money($amount) . ' (Due)';
        }

        return $this->money(0) . ' (Paid Up)';
    }

    private function money(float $amount): string
    {
        return $this->currencySymbol . number_format($amount, 2);
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
