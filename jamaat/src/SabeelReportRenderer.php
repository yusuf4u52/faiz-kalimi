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
     *     sabeel?: mixed,
     *     faiz?: mixed,
     *     madresa?: mixed,
     *     hoob?: array<string, mixed>
     * } $upiPayees Payee entries to collect each section; Hoob entries are
     *   matched on the Hoob name. Each entry is an array
     *   `['vpa' => '...@bank', 'payee_name' => 'Name', 'mc' => '7997']`
     *   (mc optional). `payee_name` is sent as UPI's `pn` parameter, which is
     *   mandatory in NPCI's UPI Linking Specification; `mc` is the 4-digit
     *   merchant category code from the bank's QR (optional in NPCI's spec,
     *   required by Google Pay's merchant intent docs). Both `vpa` and
     *   `payee_name` are required before Pay/QR buttons are emitted for an
     *   entry. An empty array disables the Pay buttons entirely (e.g. for the
     *   emailed PDF, where the links would not be tappable anyway).
     */
    /** Set while rendering whenever a Pay link is emitted (see payCell). */
    private bool $hasPayLinks = false;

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
     *     grandTotal: float  Sabeel (till year-end) + Faiz + Hoob + Madresa.
     * } $report
     */
    public function render(array $report, string $fiscalYearLabel, string $generatedOn): string
    {
        $report = self::clampNegativeAmounts($report);
        $hof = $report['hof'];

        $sabeelNoRaw = $report['sabeelNo'];
        $sabeelPayee = $this->sectionPayee('sabeel');
        $showSabeelPay = $sabeelPayee !== null;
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
                        $sabeelPayee,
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
                    $this->hoobPayee($l['hoobName']),
                    'Sabeel ' . $sabeelNoRaw . ' - ' . $l['hoobName'] . ' - ' . self::formatHoobYearShort($l['takhmeenYear']),
                ];
            }, $report['hoobLines']),
            $report['hoobTotal']
        );

        $madresaPayee = $this->sectionPayee('madresa');
        $madresaSection = $this->renderLineItemsSection(
            'Madresa',
            'Student',
            'Standard',
            'Madresa Total',
            array_map(fn (array $l) => [
                $l['studentName'],
                $l['standard'],
                $l['due'],
                $madresaPayee,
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
        $faizPayee = $this->sectionPayee('faiz');
        $showFaizPay = $faizPayee !== null;
        $faizPayHeader = $showFaizPay ? '<th class="pay">Pay</th>' : '';
        $faizPayCell = $showFaizPay
            ? $this->payCell($faizPayee, $report['faizDue'], 'Sabeel ' . $sabeelNoRaw . ' - FMB')
            : '';
        $generatedOn = $this->esc($generatedOn);
        $payScripts = $this->hasPayLinks ? $this->payScripts() : '';

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body { font-family: "Source Sans 3", DejaVu Sans, sans-serif; font-size: 12px; color: #222; }
    h1 { color: #c36d29; font-family: "Alice", Georgia, serif; font-size: 18px; margin-bottom: 0; }
    h2 { color: #c36d29; font-family: "Alice", Georgia, serif; font-size: 14px; margin: 20px 0 0; }
    .subtitle { color: #666; margin-top: 2px; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th, td { border: 1px solid #a6bfb8; padding: 6px 8px; text-align: left; }
    th { background: #a6bfb8; color: #3d7373; }
    td.right, th.right { text-align: right; }
    td.pay, th.pay { text-align: center; white-space: nowrap; }
    a.pay-link, button.pay-qr-btn { background: #3d7373; border: 0; border-radius: 4px; color: #fff; cursor: pointer; display: inline-block; font-family: inherit; font-size: 10px; font-weight: bold; padding: 3px 10px; text-decoration: none; }
    button.pay-qr-btn { margin-left: 4px; }
    .meta { margin-top: 12px; }
    .meta td { border: none; padding: 2px 8px 2px 0; }
    tfoot td { font-weight: bold; border-top: 2px solid #3d7373; }
    .grand-total { color: #c36d29; margin-top: 20px; font-size: 14px; }
    .grand-total table { margin-top: 6px; }
    .footer { margin-top: 24px; color: #888; font-size: 10px; }
    .pay-qr-overlay { align-items: center; background: rgba(17, 24, 39, .55); bottom: 0; display: none; justify-content: center; left: 0; padding: 16px; position: fixed; right: 0; top: 0; z-index: 1000; }
    .pay-qr-overlay.open { display: flex; }
    .pay-qr-card { background: #fff; border-radius: 10px; box-shadow: 0 12px 32px rgba(0, 0, 0, .3); max-width: 320px; padding: 20px; text-align: center; width: 100%; }
    .pay-qr-card h3 { font-size: 15px; margin: 0 0 4px; }
    .pay-qr-amount { font-size: 18px; font-weight: bold; }
    .pay-qr-code { margin: 10px 0; }
    .pay-qr-code svg { display: block; height: auto; margin: 0 auto; max-width: 100%; width: 220px; }
    .pay-qr-upi { color: #555; font-size: 11px; word-break: break-all; }
    .pay-qr-hint { color: #666; font-size: 11px; margin: 10px 0 0; }
    .pay-qr-close { background: #3d7373; border: 0; border-radius: 4px; color: #fff; margin-top: 12px; padding: 6px 18px; }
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
            <tr><td><strong>Grand Total (Till Year-End)</strong></td><td class="right"><strong>{$grandTotal}</strong></td></tr>
        </table>
    </div>

    <div class="footer">Generated on {$generatedOn}. This is a system-generated statement; please contact the jamaat office for any queries.</div>
    {$payScripts}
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
     * @param array<int, array{0: string, 1: string, 2: float, 3?: ?array, 4?: string}> $lines Each: [label, secondary column, due, resolved payee, UPI note].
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
            if (is_array($line[3] ?? null)) {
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
     * UPI app with the amount pre-filled, plus a QR button showing the same
     * link as a scannable QR code (see payScripts). Empty when the line has no
     * resolved payee configured or nothing is payable (paid up, i.e. zero).
     *
     * @param array{vpa: string, payee_name: string, mc: string}|null $payee
     */
    private function payCell(?array $payee, float $amount, string $note): string
    {
        if ($payee === null || $amount <= 0) {
            return '<td class="pay"></td>';
        }

        $this->hasPayLinks = true;

        $href = $this->esc($this->upiPayLink($payee, $amount, $note));
        $title = $this->esc($note);

        return '<td class="pay">'
            . '<a class="pay-link" href="' . $href . '" target="_top" rel="noopener" title="' . $title . '">Pay</a>'
            . '<button type="button" class="pay-qr-btn" data-upi="' . $href . '" title="Show QR code for ' . $title . '" aria-label="Show QR code for ' . $title . '">QR</button>'
            . '</td>';
    }

    /**
     * The QR overlay for each Pay cell. Phones/tablets get both the direct
     * `upi://` Pay link and the QR button; laptops/desktops keep only the QR
     * button. The QR generator is inlined from assets/qrcode.min.js rather than
     * loaded from a CDN so the statement keeps working offline; it is only
     * emitted when a Pay link is actually on the page (never for the emailed
     * PDF).
     */
    private function payScripts(): string
    {
        $libraryPath = __DIR__ . '/../assets/qrcode.min.js';
        $library = is_file($libraryPath) ? (string) file_get_contents($libraryPath) : '';
        if ($library === '') {
            return '';
        }

        return '<script>' . $library . '</script>' . "\n" . <<<'HTML'
<script>
(function () {
    var links = document.querySelectorAll('a.pay-link');
    var qrButtons = document.querySelectorAll('.pay-qr-btn');
    if (!links.length || !qrButtons.length || typeof qrcode === 'undefined' || !window.matchMedia) {
        return;
    }

    // Phones and tablets have a UPI app to open the upi:// link, so they keep
    // both the Pay link and the QR button. Laptops and desktops don't, so
    // there we hide the direct link and show only the QR option.
    if (!window.matchMedia('(pointer: coarse)').matches) {
        Array.prototype.forEach.call(links, function (link) {
            link.style.display = 'none';
        });
    }

    qrcode.stringToBytes = qrcode.stringToBytesFuncs['UTF-8'];

    var overlay = document.createElement('div');
    overlay.className = 'pay-qr-overlay';
    overlay.innerHTML = '<div class="pay-qr-card" role="dialog" aria-modal="true" aria-label="UPI payment QR code">'
        + '<h3>Scan to pay</h3>'
        + '<div class="pay-qr-amount"></div>'
        + '<div class="pay-qr-code"></div>'
        + '<div class="pay-qr-upi"></div>'
        + '<p class="pay-qr-hint">Open any UPI app on your phone and scan this code.</p>'
        + '<button type="button" class="pay-qr-close">Close</button>'
        + '</div>';
    document.body.appendChild(overlay);

    var amountEl = overlay.querySelector('.pay-qr-amount');
    var codeEl = overlay.querySelector('.pay-qr-code');
    var upiEl = overlay.querySelector('.pay-qr-upi');

    function close() {
        overlay.classList.remove('open');
    }

    function open(trigger) {
        var href = trigger.getAttribute('data-upi') || '';
        var params = {};
        (href.split('?')[1] || '').split('&').forEach(function (pair) {
            var bits = pair.split('=');
            if (bits[0]) {
                params[decodeURIComponent(bits[0])] = decodeURIComponent(bits[1] || '');
            }
        });

        var qr = qrcode(0, 'M');
        qr.addData(href);
        qr.make();
        codeEl.innerHTML = qr.createSvgTag(4, 8);

        amountEl.textContent = params.am ? 'Rs. ' + params.am : '';
        upiEl.textContent = params.pa || '';
        overlay.classList.add('open');
    }

    overlay.addEventListener('click', function (ev) {
        if (ev.target === overlay) { close(); }
    });
    overlay.querySelector('.pay-qr-close').addEventListener('click', close);
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') { close(); }
    });

    Array.prototype.forEach.call(qrButtons, function (button) {
        button.addEventListener('click', function () {
            open(button);
        });
    });
})();
</script>
HTML;
    }

    /**
     * Builds a NPCI-compliant upi:// deep link. `pa` is the routing key, `pn`
     * is the payee name (mandatory per NPCI's UPI Linking Specification), and
     * `tr` is a unique numeric-only transaction reference required for
     * merchant transactions and dynamic links. When configured, `mc` carries
     * the merchant category code supplied by the bank's QR.
     *
     * Since 30 June 2025 (NPCI OC 101A/2025-26), UPI apps display only the
     * bank-registered beneficiary name from Validate Address API, not `pn`.
     * Google Pay's merchant intent docs require `mc`, so we pass the exact
     * MCC decoded from each bank standee.
     *
     * @param array{vpa: string, payee_name: string, mc: string} $payee
     */
    private function upiPayLink(array $payee, float $amount, string $note): string
    {
        // NPCI's spec asks for a decimal amount and its own examples use bare
        // integers (e.g. am=10); Google Pay allows up to two decimal digits.
        // Omit ".00" for whole rupees, keep paise when actually present.
        $formattedAmount = number_format($amount, 2, '.', '');
        if (str_ends_with($formattedAmount, '.00')) {
            $formattedAmount = substr($formattedAmount, 0, -3);
        }

        $params = [
            'pa' => $payee['vpa'],
            'pn' => $payee['payee_name'],
            'cu' => 'INR',
            'am' => $formattedAmount,
            // UPI's note field is limited to 50 characters.
            'tn' => mb_substr($note, 0, 50),
            // Unique numeric-only transaction reference; 20 chars, max 35 in the UPI spec.
            'tr' => date('ymdHis') . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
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
     * Both VPA and payee name are required: NPCI marks `pa` and `pn` as
     * mandatory in both static and dynamic UPI deep links. `mc` is optional.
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
     * Negative amounts (an advance/credit on the office's report) are shown as
     * zero rather than as a separate "Advance" label, so members only ever see
     * what is actually owed. Positive means due; zero means paid up.
     */
    private function formatOutstanding(float $amount): string
    {
        if ($amount > 0) {
            return $this->money($amount) . ' (Due)';
        }

        return $this->money(0) . ' (Paid Up)';
    }

    /**
     * Total still owed using the same clamping as the rendered statement.
     * Zero means the Sabeel is paid up across Sabeel, Faiz, Hoob and Madresa.
     *
     * @param array<string, mixed> $report
     */
    public static function categoryDues(array $report): array
    {
        $r = self::clampNegativeAmounts($report);
        $dues = [
            'sabeel' => $r['sabeelTotalTillYearEnd'], 'fmb' => $r['faizDue'],
            'ikram' => 0, 'niyaz' => 0, 'other' => 0, 'madresa' => $r['madresaTotal'],
        ];
        foreach ($r['hoobLines'] as $line) {
            $name = strtolower($line['hoobName']);
            $ikram = str_contains($name, 'ikram');
            $niyaz = str_contains($name, 'niyaz') || str_contains($name, 'niaz');
            $key = $ikram === $niyaz ? 'other' : ($ikram ? 'ikram' : 'niyaz');
            $dues[$key] += $line['due'];
        }
        return $dues;
    }

    public static function totalDue(array $report): float
    {
        return (float) self::clampNegativeAmounts($report)['grandTotal'];
    }

    /**
     * Clamps any negative due figures to zero (and recomputes totals from the
     * clamped lines) so statements built before negative dues were floored —
     * e.g. already-cached reports — still render consistently and add up.
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private static function clampNegativeAmounts(array $report): array
    {
        $report['sabeelLines'] = array_map(static function (array $l): array {
            $l['outstanding'] = max(0.0, $l['outstanding']);
            $l['outstandingTillYearEnd'] = max(0.0, $l['outstandingTillYearEnd']);

            return $l;
        }, $report['sabeelLines']);
        $report['sabeelTotal'] = array_sum(array_column($report['sabeelLines'], 'outstanding'));
        $report['sabeelTotalTillYearEnd'] = array_sum(array_column($report['sabeelLines'], 'outstandingTillYearEnd'));

        $report['faizPreviousDue'] = max(0.0, $report['faizPreviousDue']);
        $report['faizCurrentDue'] = max(0.0, $report['faizCurrentDue']);
        $report['faizDue'] = $report['faizPreviousDue'] + $report['faizCurrentDue'];

        $report['hoobLines'] = array_map(static function (array $l): array {
            $l['due'] = max(0.0, $l['due']);

            return $l;
        }, $report['hoobLines']);
        $report['hoobTotal'] = array_sum(array_column($report['hoobLines'], 'due'));

        $report['madresaLines'] = array_map(static function (array $l): array {
            $l['due'] = max(0.0, $l['due']);

            return $l;
        }, $report['madresaLines']);
        $report['madresaTotal'] = array_sum(array_column($report['madresaLines'], 'due'));

        $report['grandTotal'] = $report['sabeelTotalTillYearEnd']
            + $report['faizDue']
            + $report['hoobTotal']
            + $report['madresaTotal'];

        return $report;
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
