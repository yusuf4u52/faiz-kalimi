<?php

declare(strict_types=1);

namespace JamaatReport;

/**
 * Renders the on-screen Sabeel statement for every viewport size. It is built
 * from the same report array as the email/print renderer, but reflows as a
 * normal page instead of being shown as a report document in an iframe.
 */
final class SabeelStatementView
{
    /**
     * @param list<array{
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
     * }> $paymentItems
     */
    public function __construct(
        private string $currencySymbol,
        private array $paymentItems
    ) {
    }

    /**
     * @param array{
     *     email: string,
     *     isAdmin: bool,
     *     selectedSabeel: ?string,
     *     requestedSabeel: string,
     *     report: ?array,
     *     fiscalYearLabel: string,
     *     generatedAt: ?int,
     *     printHtml: ?string,
     *     errorMessage: ?string,
     *     lookupError: ?string,
     *     multipleSabeelWarning: ?string,
     *     csrfToken: string
     * } $context
     */
    public function render(array $context): string
    {
        $html = '<a class="skip-link" href="#main-content">Skip to statement</a>';
        $html .= $this->renderTopbar($context);
        $html .= '<main class="app-main" id="main-content">';
        $html .= $this->renderRefreshStatus();
        $html .= $this->renderNotices($context);
        $html .= $this->renderAdminLookup($context);

        $selectedSabeel = $context['selectedSabeel'];
        $report = $context['report'];

        if ($selectedSabeel !== null && is_array($report)) {
            $html .= $this->renderStatement(
                $report,
                (string) $context['fiscalYearLabel'],
                $context['generatedAt'] !== null ? (int) $context['generatedAt'] : null
            );
        } elseif ($selectedSabeel !== null) {
            $html .= $this->renderEmptyCard(
                'Statement not available',
                'We could not load this statement. Use Check for updates from the menu to try again.'
            );
        } elseif ($context['isAdmin']) {
            if ($context['lookupError'] === null) {
                $html .= $this->renderEmptyCard(
                    'Look up a statement',
                    'Enter a Sabeel number above to view its statement.',
                    'search'
                );
            }
        } elseif ($context['lookupError'] === null) {
            $html .= $this->renderEmptyCard(
                'No Sabeel registered',
                'No Sabeel is registered against ' . $context['email'] . '. Please contact the jamaat office.',
                'user'
            );
        }

        $html .= '</main>';
        $html .= $this->renderPaymentDialog();
        $html .= $this->renderPrintFrame($context['printHtml']);

        return $html;
    }

    /**
     * @param array{
     *     email: string,
     *     isAdmin: bool,
     *     selectedSabeel: ?string,
     *     printHtml: ?string,
     *     csrfToken: string
     * } $context
     */
    private function renderTopbar(array $context): string
    {
        $email = $context['email'];
        $initial = mb_strtoupper(mb_substr($email, 0, 1));
        if ($initial === '') {
            $initial = '?';
        }

        $actions = '';
        if ($context['selectedSabeel'] !== null) {
            $actions .= '<form method="post" id="refreshForm" class="menu-form">'
                . '<input type="hidden" name="action" value="refresh">'
                . '<input type="hidden" name="sabeel_no" value="' . $this->esc((string) $context['selectedSabeel']) . '">'
                . '<input type="hidden" name="csrf_token" value="' . $this->esc($context['csrfToken']) . '">'
                . '<button type="submit" class="menu-item" id="refreshButton">'
                . $this->icon('refresh')
                . '<span class="menu-item-label">Check for updates</span>'
                . '</button>'
                . '<p class="menu-note">Fetches the latest statement. This can take a few minutes.</p>'
                . '</form>';
        }
        if ($context['printHtml'] !== null) {
            $actions .= '<button type="button" class="menu-item" id="printButton">'
                . $this->icon('print')
                . '<span class="menu-item-label">Print / Save as PDF</span>'
                . '</button>';
        }

        $adminBadge = $context['isAdmin'] ? '<span class="admin-badge">Admin</span>' : '';

        return '<header class="app-topbar">'
            . '<div class="app-topbar-inner">'
            . '<a class="brand" href="/jamaat/index.php" aria-label="Jamaat Sabeel statement home">'
            . '<span class="brand-mark" aria-hidden="true">' . $this->icon('journal') . '</span>'
            . '<span class="brand-text">'
            . '<span class="brand-eyebrow">Kalimi Mohallah &middot; Poona</span>'
            . '<h1 class="brand-title">Jamaat Sabeel</h1>'
            . '</span>'
            . '</a>'
            . '<div class="account-menu">'
            . '<button type="button" class="account-button" id="accountMenuButton" aria-expanded="false" aria-controls="accountMenu">'
            . '<span class="account-avatar" aria-hidden="true">' . $this->esc($initial) . '</span>'
            . '<span class="account-button-label">Menu</span>'
            . $this->icon('chevron')
            . '</button>'
            . '<div class="account-menu-panel" id="accountMenu" hidden>'
            . '<div class="account-identity">'
            . '<span class="identity-label">Signed in as</span>'
            . '<span class="identity-email">' . $this->esc($email) . '</span>'
            . $adminBadge
            . '</div>'
            . ($actions !== '' ? '<div class="account-menu-actions">' . $actions . '</div>' : '')
            . '<div class="account-menu-footer">'
            . '<a class="menu-item menu-item-danger" href="/fmb/users/logout.php">'
            . $this->icon('logout')
            . '<span>Sign out</span>'
            . '</a>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</header>';
    }

    private function renderRefreshStatus(): string
    {
        return '<div class="refresh-status" id="refreshStatus" role="status" aria-live="polite" hidden>'
            . '<span class="spinner" aria-hidden="true"></span>'
            . '<div><strong>Checking for the latest statement&hellip;</strong>'
            . '<p>This can take a few minutes. Please keep this page open.</p></div>'
            . '</div>';
    }

    /**
     * @param array{
     *     errorMessage: ?string,
     *     lookupError: ?string,
     *     multipleSabeelWarning: ?string
     * } $context
     */
    private function renderNotices(array $context): string
    {
        $notices = '';
        if ($context['lookupError'] !== null) {
            $notices .= $this->notice('danger', $context['lookupError']);
        }
        if ($context['multipleSabeelWarning'] !== null) {
            $notices .= $this->notice('warning', $context['multipleSabeelWarning']);
        }
        if ($context['errorMessage'] !== null) {
            $notices .= $this->notice('danger', $context['errorMessage']);
        }

        return $notices !== '' ? '<div class="notices">' . $notices . '</div>' : '';
    }

    private function notice(string $tone, string $message): string
    {
        return '<div class="notice notice-' . $this->esc($tone) . '" role="' . ($tone === 'danger' ? 'alert' : 'status') . '">'
            . '<span class="notice-icon" aria-hidden="true">!</span>'
            . '<div>' . $this->esc($message) . '</div>'
            . '</div>';
    }

    /**
     * @param array{isAdmin: bool, requestedSabeel: string} $context
     */
    private function renderAdminLookup(array $context): string
    {
        if (!$context['isAdmin']) {
            return '';
        }

        return '<form method="get" class="admin-lookup">'
            . '<div class="field">'
            . '<label for="sabeel_no">Sabeel No.</label>'
            . '<input type="text" id="sabeel_no" name="sabeel_no" value="' . $this->esc($context['requestedSabeel']) . '" inputmode="numeric" autocomplete="off" enterkeyhint="search" required>'
            . '</div>'
            . '<button type="submit" class="btn btn-secondary">'
            . $this->icon('search')
            . '<span>Show statement</span>'
            . '</button>'
            . '</form>';
    }

    private function renderStatement(array $report, string $fiscalYearLabel, ?int $generatedAt): string
    {
        $hofName = trim((string) ($report['hof']['fullname'] ?? ''));
        $itsNo = trim((string) ($report['itsNo'] ?? ''));
        $sabeelNo = trim((string) ($report['sabeelNo'] ?? ''));
        $grandTotal = (float) $report['grandTotal'];

        $meta = '';
        if ($fiscalYearLabel !== '') {
            $meta .= '<span>' . $this->esc($fiscalYearLabel) . '</span>';
        }
        if ($itsNo !== '') {
            $meta .= '<span>ITS ' . $this->esc($itsNo) . '</span>';
        }

        $breakdown = [
            ['label' => 'Sabeel', 'hint' => 'by year-end', 'amount' => (float) $report['sabeelTotalTillYearEnd']],
            ['label' => 'Faiz', 'hint' => '', 'amount' => (float) $report['faizDue']],
        ];
        if (($report['hoobLines'] ?? []) !== [] || (float) $report['hoobTotal'] !== 0.0) {
            $breakdown[] = ['label' => 'Hoob', 'hint' => '', 'amount' => (float) $report['hoobTotal']];
        }
        if (($report['madresaLines'] ?? []) !== [] || (float) $report['madresaTotal'] !== 0.0) {
            $breakdown[] = ['label' => 'Madresa', 'hint' => '', 'amount' => (float) $report['madresaTotal']];
        }

        $breakdownHtml = '';
        foreach ($breakdown as $row) {
            $state = $this->state($row['amount']);
            $pill = $state === 'due' ? '' : $this->statusPill($row['amount'], true);
            $breakdownHtml .= '<div class="breakdown-row">'
                . '<span class="breakdown-label">' . $this->esc($row['label'])
                . ($row['hint'] !== '' ? ' <small>' . $this->esc($row['hint']) . '</small>' : '')
                . '</span>'
                . '<span class="breakdown-value"><span>' . $this->esc($this->money($row['amount'])) . '</span>' . $pill . '</span>'
                . '</div>';
        }

        $payButton = '';
        if ($this->paymentItems !== []) {
            $payButton = '<button type="button" class="btn btn-primary summary-pay" data-pay-open aria-haspopup="dialog" aria-controls="payDialog">'
                . '<span>Pay</span>'
                . $this->icon('arrow-right')
                . '</button>';
        }

        $updated = '';
        if ($generatedAt !== null) {
            $updated = '<footer class="summary-footer">'
                . '<span>Updated <time datetime="' . $this->esc(date('c', $generatedAt)) . '">' . $this->esc(date('d M Y, g:i a', $generatedAt)) . '</time></span>'
                . '</footer>';
        }

        $summary = '<aside class="summary-card" aria-labelledby="summaryTitle">'
            . '<div class="summary-body">'
            . '<p class="summary-eyebrow">Sabeel No. ' . $this->esc($sabeelNo) . '</p>'
            . '<h2 class="summary-name" id="summaryTitle">' . $this->esc($hofName !== '' ? $hofName : 'Statement of dues') . '</h2>'
            . ($meta !== '' ? '<p class="summary-meta">' . $meta . '</p>' : '')
            . '<div class="summary-total">'
            . '<span class="summary-total-label">Total by year-end</span>'
            . '<div class="summary-amount">'
            . '<span class="summary-amount-value">' . $this->esc($this->money($grandTotal)) . '</span>'
            . $this->statusPill($grandTotal)
            . '</div>'
            . '</div>'
            . $payButton
            . '<div class="breakdown" aria-label="Total breakdown">' . $breakdownHtml . '</div>'
            . '</div>'
            . $updated
            . '</aside>';

        $sections = $this->renderSabeelSection($report)
            . $this->renderFaizSection($report)
            . $this->renderHoobSection($report)
            . $this->renderMadresaSection($report);

        return '<div class="statement-layout">'
            . $summary
            . '<div class="statement-sections">' . $sections . '</div>'
            . '</div>';
    }

    private function renderSabeelSection(array $report): string
    {
        $rows = '';
        foreach ($report['sabeelLines'] as $line) {
            $grade = trim((string) $line['grade']);
            $rows .= $this->renderItemRow(
                (string) $line['sabeelType'],
                $grade !== '' ? 'Grade ' . $grade : '',
                $this->renderFigure('Now', (float) $line['outstanding'])
                . $this->renderFigure('By year-end', (float) $line['outstandingTillYearEnd'])
            );
        }

        $rows .= $this->renderTotalRow(
            'Sabeel total',
            $this->renderFigure('Now', (float) $report['sabeelTotal'])
            . $this->renderFigure('By year-end', (float) $report['sabeelTotalTillYearEnd'])
        );

        return $this->openSection(
            'sabeel',
            'Sabeel',
            'Now is billed to date; by year-end includes any remaining monthly dues.'
        ) . '<div class="item-list">' . $rows . '</div></section>';
    }

    private function renderFaizSection(array $report): string
    {
        $row = $this->renderItemRow(
            'Faiz dues',
            '',
            $this->renderFigure('Previous due', (float) $report['faizPreviousDue'])
            . $this->renderFigure('Current due', (float) $report['faizCurrentDue'])
            . $this->renderFigure('Total', (float) $report['faizDue'])
        );

        return $this->openSection('faiz', 'Faiz')
            . '<div class="item-list">' . $row . '</div></section>';
    }

    private function renderHoobSection(array $report): string
    {
        if (($report['hoobLines'] ?? []) === []) {
            return '';
        }

        $rows = '';
        foreach ($report['hoobLines'] as $line) {
            $rows .= $this->renderItemRow(
                (string) $line['hoobName'],
                'Year ' . self::formatHoobYear((string) $line['takhmeenYear']),
                $this->renderFigure('Due', (float) $line['due'])
            );
        }
        $rows .= $this->renderTotalRow(
            'Hoob total',
            $this->renderFigure('Due', (float) $report['hoobTotal'])
        );

        return $this->openSection('hoob', 'Hoob')
            . '<div class="item-list">' . $rows . '</div></section>';
    }

    private function renderMadresaSection(array $report): string
    {
        if (($report['madresaLines'] ?? []) === []) {
            return '';
        }

        $rows = '';
        foreach ($report['madresaLines'] as $line) {
            $rows .= $this->renderItemRow(
                (string) $line['studentName'],
                trim((string) $line['standard']),
                $this->renderFigure('Due', (float) $line['due'])
            );
        }
        $rows .= $this->renderTotalRow(
            'Madresa total',
            $this->renderFigure('Due', (float) $report['madresaTotal'])
        );

        return $this->openSection('madresa', 'Madresa')
            . '<div class="item-list">' . $rows . '</div></section>';
    }

    private function openSection(string $key, string $heading, string $note = ''): string
    {
        $payButton = '';
        if ($this->hasPaymentsFor($key)) {
            $payButton = '<button type="button" class="btn btn-outline btn-sm section-pay"'
                . ' data-pay-open data-section="' . $this->esc($key) . '" data-section-label="' . $this->esc($heading) . '"'
                . ' aria-haspopup="dialog" aria-controls="payDialog">Pay</button>';
        }

        return '<section class="section-card" aria-labelledby="section-' . $this->esc($key) . '">'
            . '<div class="section-head">'
            . '<div>'
            . '<h2 id="section-' . $this->esc($key) . '">' . $this->esc($heading) . '</h2>'
            . ($note !== '' ? '<p class="section-note">' . $this->esc($note) . '</p>' : '')
            . '</div>'
            . $payButton
            . '</div>';
    }

    private function renderItemRow(string $title, string $subtitle, string $figures): string
    {
        return '<div class="item-row">'
            . '<div class="item-main">'
            . '<span class="item-title">' . $this->esc($title) . '</span>'
            . ($subtitle !== '' ? '<span class="item-sub">' . $this->esc($subtitle) . '</span>' : '')
            . '</div>'
            . '<div class="item-figures">' . $figures . '</div>'
            . '</div>';
    }

    private function renderTotalRow(string $label, string $figures): string
    {
        return '<div class="item-row item-total">'
            . '<div class="item-main"><span class="item-title">' . $this->esc($label) . '</span></div>'
            . '<div class="item-figures">' . $figures . '</div>'
            . '</div>';
    }

    private function renderFigure(string $label, float $amount): string
    {
        $state = $this->state($amount);
        $pill = $state === 'due' ? '' : $this->statusPill($amount, true);

        return '<div class="figure">'
            . '<span class="figure-label">' . $this->esc($label) . '</span>'
            . '<span class="figure-value"><span class="figure-money">' . $this->esc($this->money($amount)) . '</span>' . $pill . '</span>'
            . '</div>';
    }

    private function renderEmptyCard(string $title, string $message, string $icon = 'journal'): string
    {
        return '<div class="empty-card">'
            . '<div class="empty-icon" aria-hidden="true">' . $this->icon($icon) . '</div>'
            . '<h2>' . $this->esc($title) . '</h2>'
            . '<p>' . $this->esc($message) . '</p>'
            . '</div>';
    }

    private function renderPaymentDialog(): string
    {
        if ($this->paymentItems === []) {
            return '';
        }

        $items = '';
        foreach ($this->paymentItems as $item) {
            $detail = $item['section_label'];
            if ($item['subtitle'] !== '') {
                $detail .= ' · ' . $item['subtitle'];
            }

            $items .= '<li class="pay-item" data-section="' . $this->esc($item['section']) . '">'
                . '<div class="pay-item-info">'
                . '<span class="pay-item-kind">' . $this->esc($item['section_label']) . '</span>'
                . '<span class="pay-item-title">' . $this->esc($item['title']) . '</span>'
                . ($item['subtitle'] !== '' ? '<span class="pay-item-sub">' . $this->esc($item['subtitle']) . '</span>' : '')
                . '</div>'
                . '<span class="pay-item-amount">' . $this->esc($item['amount_formatted']) . '</span>'
                . '<div class="pay-item-actions">'
                . '<a class="pay-action pay-action-upi" href="' . $this->esc($item['upi_link']) . '">Pay in UPI app</a>'
                . '<button type="button" class="pay-action pay-action-qr" data-qr-trigger'
                . ' data-upi="' . $this->esc($item['upi_link']) . '"'
                . ' data-payee="' . $this->esc($item['vpa']) . '"'
                . ' data-title="' . $this->esc($item['title']) . '"'
                . ' data-detail="' . $this->esc($detail) . '"'
                . ' data-amount="' . $this->esc($item['amount_formatted']) . '">Show QR</button>'
                . '</div>'
                . '</li>';
        }

        return '<dialog class="pay-dialog" id="payDialog" aria-labelledby="payDialogTitle">'
            . '<div class="pay-dialog-sheet">'
            . '<div class="pay-dialog-head">'
            . '<div><p class="eyebrow pay-eyebrow">Pay online</p><h2 class="pay-dialog-title" id="payDialogTitle">Choose what to pay</h2></div>'
            . '<button type="button" class="dialog-close" data-dialog-close aria-label="Close payment options"><span aria-hidden="true">&times;</span></button>'
            . '</div>'
            . '<div class="pay-dialog-body">'
            . '<div data-pay-view="list">'
            . '<p class="pay-intro">Choose an item to pay in your UPI app, or show its QR code.</p>'
            . '<ul class="pay-list">' . $items . '</ul>'
            . '<p class="pay-footnote">After paying, use <strong>Check for updates</strong> from the menu to see your latest balance. Payments can take a little while to appear.</p>'
            . '</div>'
            . '<div data-pay-view="qr" tabindex="-1" hidden>'
            . '<button type="button" class="pay-back" data-qr-back>' . $this->icon('arrow-left') . '<span>Back to items</span></button>'
            . '<div class="qr-panel">'
            . '<h3 class="qr-title" id="qrTitle"></h3>'
            . '<p class="qr-kind" id="qrKind"></p>'
            . '<div class="qr-amount" id="qrAmount"></div>'
            . '<div class="qr-code" id="qrCode"></div>'
            . '<p class="qr-payee" id="qrPayee"></p>'
            . '<p class="qr-hint">Open any UPI app on your phone and scan this code. Keep this screen open until the payment is complete.</p>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</dialog>';
    }

    private function renderPrintFrame(?string $printHtml): string
    {
        if ($printHtml === null) {
            return '';
        }

        return '<iframe id="printFrame" class="print-frame" title="Printable Sabeel statement" srcdoc="' . $this->esc($printHtml) . '" tabindex="-1" aria-hidden="true"></iframe>';
    }

    private function hasPaymentsFor(string $section): bool
    {
        foreach ($this->paymentItems as $item) {
            if ($item['section'] === $section) {
                return true;
            }
        }

        return false;
    }

    private function state(float $amount): string
    {
        if ($amount < 0) {
            return 'advance';
        }
        if ($amount > 0) {
            return 'due';
        }

        return 'paid';
    }

    private function statusPill(float $amount, bool $small = false): string
    {
        $state = $this->state($amount);
        $labels = [
            'due' => 'Due',
            'advance' => 'Advance',
            'paid' => 'Paid up',
        ];

        return '<span class="status-pill status-' . $state . ($small ? ' status-pill-sm' : '') . '">' . $labels[$state] . '</span>';
    }

    private function money(float $amount): string
    {
        return $this->currencySymbol . number_format($amount, 2);
    }

    private static function formatHoobYear(string $takhmeenYear): string
    {
        if (!ctype_digit($takhmeenYear)) {
            return $takhmeenYear;
        }

        return $takhmeenYear . ' - ' . ((int) $takhmeenYear + 1);
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private function icon(string $name): string
    {
        $paths = [
            'journal' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
            'chevron' => '<path d="m6 9 6 6 6-6"/>',
            'refresh' => '<path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/>',
            'print' => '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
            'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
            'arrow-right' => '<path d="M5 12h14"/><path d="m13 6 6 6-6 6"/>',
            'arrow-left' => '<path d="M19 12H5"/><path d="m11 18-6-6 6-6"/>',
            'search' => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
            'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        ];

        $body = $paths[$name] ?? '';
        if ($body === '') {
            return '';
        }

        return '<svg class="icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $body . '</svg>';
    }
}
