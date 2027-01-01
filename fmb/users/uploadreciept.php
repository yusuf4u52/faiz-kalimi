<?php
include('header.php');
include('navbar.php');
require_once('helpers.php');
require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;

$canImport = user_email_in(DATA_IMPORT_EMAILS);

/**
 * Lowercase a heading and collapse everything that is not a letter or digit, so
 * "Reference No.×" (the portal adds a trailing ×) and "reference no" both become
 * "reference no".
 */
function receipt_normalize_header($value): string
{
    return trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower((string) $value, 'UTF-8')));
}

/**
 * Turn a spreadsheet date cell into Y-m-d, or '' if it is not a believable date.
 * Handles "14 Dec 2026", 14-12-2026, 14/12/2026, 2026-12-14 and Excel serial
 * numbers. Years outside 2000-2100 are rejected, so a number from another column
 * (an ITS or Sabeel number) can never be mistaken for a date.
 */
function receipt_parse_date($value): string
{
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }

    // Excel serial number (days since 1899-12-30).
    if (preg_match('/^\d{5}(\.\d+)?$/', $value) && (int) $value > 30000 && (int) $value < 80000) {
        return gmdate('Y-m-d', ((int) $value - 25569) * 86400);
    }

    foreach (['j M Y', 'j F Y', 'd-m-Y', 'd/m/Y', 'Y-m-d', 'j-M-Y', 'j/M/Y', 'd.m.Y'] as $format) {
        $dt = DateTime::createFromFormat('!' . $format, $value);
        $errors = DateTime::getLastErrors();
        if ($dt !== false && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            $year = (int) $dt->format('Y');
            return ($year >= 2000 && $year <= 2100) ? $dt->format('Y-m-d') : '';
        }
    }
    return '';
}
?>

<div class="card">
    <div class="card-body">
        <div class="row align-items-center">
            <div class="col-6">
                <h2 class="mb-3">Upload FMB Reciept</h2>
            </div>
        </div>
        <div class="row">
            <div class="col-12">
                <?php if ($canImport) { ?>
                    <form id="uploadreciept" class="form-horizontal my-3" method="POST"
                        action="uploadreciept.php" enctype="multipart/form-data" autocomplete="off">
                        <div class="mb-3 row">
                            <label for="import_reciept" class="col-4 control-label">Import FMB Reciept</label>
                            <div class="col-4">
                                <input type="file" class="form-control" name="import_reciept" accept=".xls,.xlsx" id="import_reciept">
                            </div>
                            <div class="col-4">
                                <button class="btn btn-light" type="submit" name="import">Import</button>
                            </div>
                        </div>
                    </form>
                <?php } ?>
                <?php if ($canImport && isset($_POST['import']) && isset($_FILES['import_reciept'])
                    && $_FILES['import_reciept']['error'] !== UPLOAD_ERR_OK) {
                    echo "<p style='color:red;'>Upload failed (error code "
                        . (int) $_FILES['import_reciept']['error'] . "). Please choose a file and try again.</p>";
                } elseif ($canImport && isset($_POST['import']) && isset($_FILES['import_reciept'])) {
                    $filePath = $_FILES['import_reciept']['tmp_name'];

                    $spreadsheet = IOFactory::load($filePath);
                    $sheet = $spreadsheet->getActiveSheet();
                    $rows = $sheet->toArray();

                    // Reports have a title row above the real column headings. The heading row is
                    // the first row (in the first 20) that has a Date column together with an ITS /
                    // Sabeel column, or that has a Receipt No column.
                    $headerRowIndex = null;
                    $columns = [];
                    foreach (array_slice($rows, 0, 20, true) as $index => $row) {
                        $candidate = [];
                        foreach ($row as $columnIndex => $heading) {
                            $normalized = receipt_normalize_header($heading);
                            if ($normalized !== '' && !isset($candidate[$normalized])) {
                                $candidate[$normalized] = $columnIndex;
                            }
                        }

                        $hasDate = isset($candidate['date']);
                        $hasIdentity = isset($candidate['its no']) || isset($candidate['its'])
                            || isset($candidate['sabeel number']) || isset($candidate['sabeel no']) || isset($candidate['sabeel']);
                        $hasReceiptNo = isset($candidate['receiptno']) || isset($candidate['recieptno'])
                            || isset($candidate['reciept no']) || isset($candidate['receipt no']);

                        if (($hasDate && $hasIdentity) || $hasReceiptNo) {
                            $headerRowIndex = $index;
                            $columns = $candidate;
                            break;
                        }
                    }

                    // Only when there is no heading row at all (very old exports) fall back to fixed positions.
                    $legacyLayout = $headerRowIndex === null;

                    $columnIndex = function (array $names) use ($columns) {
                        foreach ($names as $name) {
                            if (isset($columns[$name])) {
                                return $columns[$name];
                            }
                        }
                        return null;
                    };

                    if ($legacyLayout) {
                        $receiptColumn = 0;
                        $dateColumn = 1;
                        $itsColumn = 2;
                        $nameColumn = 4;
                        $receiptNameColumn = null;
                        $sabeelColumn = 7;
                        $amountColumn = 6;
                        $paymentColumn = 9;
                        $transactionColumn = 14;
                        $yearColumn = 15;
                    } else {
                        $receiptColumn = $columnIndex(['receiptno', 'recieptno', 'reciept no', 'receipt no']);
                        $dateColumn = $columnIndex(['date']);
                        $itsColumn = $columnIndex(['its no', 'its']);
                        $nameColumn = $columnIndex(['full name']);
                        $receiptNameColumn = $columnIndex(['reciept name', 'receipt name']);
                        $sabeelColumn = $columnIndex(['sabeel number', 'sabeel no', 'sabeel']);
                        $amountColumn = $columnIndex(['amount']);
                        $paymentColumn = $columnIndex(['paytype', 'pay type', 'payment type']);
                        $transactionColumn = $columnIndex(['reference no']);
                        $yearColumn = $columnIndex(['takhmeen year', 'takmeen year']);
                    }

                    // Never guess a missing column from other data: the receipt number is the key
                    // the rows are saved under, so a wrong guess overwrites real receipts.
                    $missing = [];
                    if ($receiptColumn === null) $missing[] = 'Receipt No';
                    if ($dateColumn === null) $missing[] = 'Date';
                    if ($amountColumn === null) $missing[] = 'Amount';
                    if ($itsColumn === null && $sabeelColumn === null) $missing[] = 'ITS No or Sabeel Number';

                    $inserted = 0;
                    $updated = 0;
                    $unchanged = 0;
                    $notFound = 0;
                    $skipped = 0;

                    if ($missing !== []) {
                        echo "<p style='color:red;'>Nothing was imported. This file has no <strong>"
                            . e(implode(', ', $missing)) . "</strong> column. Columns found: "
                            . e(implode(', ', array_keys($columns))) . ". "
                            . "Export the report again including those columns and upload it again.</p>";
                    } else {
                        foreach ($rows as $rowIndex => $row) {
                            // Ignore everything above and including the heading row.
                            if (!$legacyLayout && $rowIndex <= $headerRowIndex) {
                                continue;
                            }

                            // Blank rows and the "Grand Total" row at the bottom are not receipts.
                            $rowText = strtolower(trim(implode(' ', array_map('strval', $row))));
                            if ($rowText === '' || strpos($rowText, 'grand total') !== false) {
                                $skipped++;
                                continue;
                            }

                            $Receipt_No = trim((string) ($row[$receiptColumn] ?? ''));
                            if (
                                $Receipt_No === '' ||
                                stripos($Receipt_No, 'receiptno') !== false ||
                                stripos($Receipt_No, 'reciept no') !== false ||
                                stripos($Receipt_No, 'receipt no') !== false
                            ) {
                                $skipped++;
                                continue;
                            }
                            if ($legacyLayout && !preg_match('/^\d{3,6}$/', $Receipt_No)) {
                                $skipped++;
                                echo "<p style='color:red;'>Skipped row " . ((int) $rowIndex + 1)
                                    . ": '" . e($Receipt_No) . "' is not a receipt number.</p>";
                                continue;
                            }

                            $its = $itsColumn === null ? '' : trim((string) ($row[$itsColumn] ?? ''));
                            $takhmeemYear = $yearColumn === null ? '' : trim((string) ($row[$yearColumn] ?? ''));
                            $receiptsTable = $takhmeemYear === '1447-1448' ? 'receipts' : 'receipts_1447';

                            $rawDate = (string) ($row[$dateColumn] ?? '');
                            $date = receipt_parse_date($rawDate);
                            if ($date === '') {
                                $skipped++;
                                echo "<p style='color:red;'>Skipped receipt " . e($Receipt_No)
                                    . ": invalid date '" . e($rawDate) . "'.</p>";
                                continue;
                            }

                            $sabeelNo = $sabeelColumn === null ? '' : trim((string) ($row[$sabeelColumn] ?? ''));
                            $thalilistResult = null;

                            if (preg_match('/^\d{8}$/', $its)) {
                                $thalilistResult = db_query($link, "SELECT id, Thali FROM thalilist WHERE `ITS_No` = ? LIMIT 1", "s", [$its]);
                            }
                            if (($thalilistResult === null || $thalilistResult->num_rows === 0) && $sabeelNo !== '') {
                                $thalilistResult = db_query($link, "SELECT id, Thali FROM thalilist WHERE `Thali` = ? LIMIT 1", "s", [$sabeelNo]);
                            }
                            if ($thalilistResult === null || $thalilistResult->num_rows === 0) {
                                $notFound++;
                                echo "<p style='color:red;'>Skipped receipt " . e($Receipt_No)
                                    . ": ITS " . e($its) . " / Sabeel " . e($sabeelNo) . " not found.</p>";
                                continue;
                            }
                            $thali = mysqli_fetch_assoc($thalilistResult);

                            $name = '';
                            if ($receiptNameColumn !== null) {
                                $name = trim((string) ($row[$receiptNameColumn] ?? ''));
                            }
                            if ($name === '' && $nameColumn !== null) {
                                $name = trim((string) ($row[$nameColumn] ?? ''));
                            }
                            $amount = (float) str_replace(',', '', (string) ($row[$amountColumn] ?? 0));
                            $paymentType = $paymentColumn === null ? '' : trim((string) ($row[$paymentColumn] ?? ''));
                            $transactionId = $transactionColumn === null ? '' : trim((string) ($row[$transactionColumn] ?? ''));

                            try {
                                // Single upsert instead of SELECT-then-branch.
                                db_query(
                                    $link,
                                    "INSERT INTO `$receiptsTable`
                                        (`Receipt_No`, `Thali_No`, `userid`, `name`, `Amount`, `Date`, `received_by`, `payment_type`, `transaction_id`, `takmeen_year`)
                                     VALUES (?, ?, ?, ?, ?, ?, 'saminabarnagarwala2812@gmail.com', ?, ?, ?)
                                     ON DUPLICATE KEY UPDATE
                                        `Thali_No` = VALUES(`Thali_No`),
                                        `userid` = VALUES(`userid`),
                                        `name` = VALUES(`name`),
                                        `Amount` = VALUES(`Amount`),
                                        `received_by` = VALUES(`received_by`),
                                        `payment_type` = VALUES(`payment_type`),
                                        `transaction_id` = VALUES(`transaction_id`),
                                        `takmeen_year` = VALUES(`takmeen_year`)",
                                    "ssisdssss",
                                    [
                                        $Receipt_No,
                                        (string) $thali['Thali'],
                                        (int) $thali['id'],
                                        $name,
                                        $amount,
                                        $date,
                                        $paymentType,
                                        $transactionId,
                                        $takhmeemYear,
                                    ]
                                );

                                // MySQL: 1 = new row, 2 = existing row changed, 0 = existing row identical.
                                $affected = mysqli_affected_rows($link);
                                if ($affected === 1) {
                                    $inserted++;
                                    $status = 'inserted';
                                } elseif ($affected === 2) {
                                    $updated++;
                                    $status = 'updated';
                                } else {
                                    $unchanged++;
                                    $status = 'already up to date';
                                }
                                echo '<h4>' . e($its !== '' ? $its : $sabeelNo) . ' receipt ' . e($Receipt_No) . ' ' . $status . '</h4>';
                            } catch (\Throwable $e) {
                                error_log('[uploadreciept.php] receipt ' . $Receipt_No . ' failed: ' . $e->getMessage());
                                echo "<p style='color:red;'>Could not import receipt " . e($Receipt_No) . ": " . e($e->getMessage()) . "</p>";
                            }
                        }

                        echo "<p style='color:green;'>Import complete. Inserted: " . (int) $inserted
                            . ", Updated: " . (int) $updated
                            . ", Unchanged: " . (int) $unchanged
                            . ", Not found: " . (int) $notFound
                            . ", Skipped: " . (int) $skipped . "</p>";
                    }
                } ?>
            </div>
        </div>
    </div>
</div>

<?php include('footer.php'); ?>