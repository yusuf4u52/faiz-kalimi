<?php
include('connection.php');
include('_authCheck.php');
require_once __DIR__ . '/menu_state.php';

function getAllDates(string $startingDate, string $endingDate): array
{
    $datesArray = [];
    $currentDate = strtotime($startingDate);
    $endingTs = strtotime($endingDate);

    for (; $currentDate <= $endingTs; $currentDate += 86400) {
        $datesArray[] = date('Y-m-d', $currentDate);
    }

    return $datesArray;
}

function parsePostedDate(mixed $value): ?string
{
    $value = trim((string) $value);
    foreach (['Y-m-d', 'm/d/Y', 'd/m/Y'] as $format) {
        $date = DateTime::createFromFormat('!' . $format, $value);
        $errors = DateTime::getLastErrors();
        if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            return $date->format('Y-m-d');
        }
    }

    return null;
}

function change_thali_range(mysqli $link, string $thali, string $start, string $end, bool $stop): void
{
    $link->begin_transaction();
    try {
        // Lock published menus first, as in individual edits and republication.
        $menus = db_query($link, "SELECT menu_date, menu_item FROM menu_list
            WHERE menu_type='thaali' AND menu_date BETWEEN ? AND ? FOR UPDATE", 'ss', [$start, $end]);
        $range = [$thali, $start, $end];
        if ($stop) {
            $dates = getAllDates($start, $end);
            $values = implode(',', array_fill(0, count($dates), '(?, ?)'));
            $params = [];
            foreach ($dates as $date) {
                $params[] = $thali;
                $params[] = $date;
            }
            db_query($link, "INSERT INTO stop_thali (thali, stop_date) VALUES $values
                ON DUPLICATE KEY UPDATE stop_date=VALUES(stop_date)", str_repeat('ss', count($dates)), $params);
            db_query($link, "DELETE FROM user_menu WHERE thali=? AND menu_date BETWEEN ? AND ?", 'sss', $range);
        } else {
            $owner = db_query($link, "SELECT id, thalisize, extraRoti, lessRice FROM thalilist WHERE id=? FOR UPDATE",
                's', [$thali])->fetch_assoc();
            $rows = db_query($link, "SELECT stop_date FROM stop_thali
                WHERE thali=? AND stop_date BETWEEN ? AND ? FOR UPDATE", 'sss', $range);
            $stopped = array_column($rows->fetch_all(MYSQLI_ASSOC), 'stop_date', 'stop_date');
            db_query($link, "DELETE FROM stop_thali WHERE thali=? AND stop_date BETWEEN ? AND ?", 'sss', $range);
            while ($owner && ($menu = $menus->fetch_assoc())) {
                $date = $menu['menu_date'];
                if (!isset($stopped[$date])) continue;
                $base = decode_menu_item($menu['menu_item']);
                save_menu_choices($link, $date, $owner, $base, menu_choices($base, $owner));
            }
        }
        $link->commit();
    } catch (Throwable $error) {
        $link->rollback();
        throw $error;
    }
}

$action = $_POST['action'] ?? null;
$thali = $_POST['thali'] ?? null;
$startDate = parsePostedDate($_POST['start_date'] ?? null);
$endDate = parsePostedDate($_POST['end_date'] ?? null);

$selfServiceActions = ['stop_thali', 'start_thali', 'stop_date_thali'];
$adminActions = ['admin_stop_thali', 'admin_start_thali'];

if (!$action || !$thali || !$startDate || !$endDate || $startDate > $endDate) {
    header("Location: /fmb/users/index.php");
    exit;
}

// Self-service actions may only ever act on the caller's own thali — the
// `thali` field is a hidden form input, which is trivial to tamper with
// client-side. Without this check, any logged-in member could stop or
// start someone else's thali just by editing that field.
if (in_array($action, $selfServiceActions, true) && (string) $thali !== (string) ($_SESSION['thaliid'] ?? '')) {
    header("Location: /fmb/users/index.php");
    exit;
}

// Admin actions may target any thali, so only roles that can open
// thalisearch.php (where these forms live) may use them. $roles is set by
// _authCheck.php only for users found in the users table.
if (in_array($action, $adminActions, true) && !array_intersect($roles ?? [], ['superadmin', 'admin', 'staff'])) {
    header("Location: /fmb/users/index.php");
    exit;
}

date_default_timezone_set('Asia/Kolkata');

if (in_array($action, ['stop_thali', 'stop_date_thali', 'start_thali'], true)) {
    $GivenDate = new DateTime($startDate . ' 17:00:00');
    $GivenDate->modify('-1 day');
    $GivenDate = $GivenDate->format('Y-m-d H:i:s');
    $CurrentDate = date('Y-m-d H:i:s');
}

if (in_array($action, ['admin_stop_thali', 'admin_start_thali'], true)) {
    $GivenDate = (new DateTime($startDate . ' 00:00:00'))->format('Y-m-d H:i:s');
    $CurrentDate = date('Y-m-d H:i:s');
}

if (in_array($action, ['stop_thali', 'stop_date_thali', 'admin_stop_thali'], true)) {
    if ($CurrentDate < $GivenDate) {
        change_thali_range($link, $thali, $startDate, $endDate, true);
        $resultAction = 'srange';
    } else {
        $resultAction = 'srsvp';
    }

    $sdate = $startDate;
    $edate = $endDate;

    if ($action === 'stop_thali') {
        header("Location: /fmb/users/index.php?action=" . urlencode($resultAction) . "&sdate=" . urlencode($sdate) . "&edate=" . urlencode($edate));
        exit;
    }
    if ($action === 'admin_stop_thali') {
        header("Location: /fmb/users/thalisearch.php?thalino=" . urlencode($_POST['thalino'] ?? '')
            . "&tiffinno=" . urlencode($_POST['tiffinno'] ?? '')
            . "&general=" . urlencode($_POST['general'] ?? '')
            . "&year=" . urlencode($_POST['year'] ?? '')
            . "&action=" . urlencode($resultAction) . "&sdate=" . urlencode($sdate) . "&edate=" . urlencode($edate));
        exit;
    }
    if ($action === 'stop_date_thali') {
        header("Location: /fmb/users/stop_dates.php?action=" . urlencode($resultAction) . "&sdate=" . urlencode($sdate) . "&edate=" . urlencode($edate));
        exit;
    }
}

if (in_array($action, ['start_thali', 'admin_start_thali'], true)) {
    if ($CurrentDate < $GivenDate) {
        change_thali_range($link, $thali, $startDate, $endDate, false);
        $resultAction = 'start';
    } else {
        $resultAction = 'srsvp';
    }

    $sdate = $startDate;
    $edate = $endDate;

    if ($action === 'start_thali') {
        header("Location: /fmb/users/stop_dates.php?action=" . urlencode($resultAction) . "&sdate=" . urlencode($sdate) . "&edate=" . urlencode($edate));
        exit;
    }
    if ($action === 'admin_start_thali') {
        header("Location: /fmb/users/thalisearch.php?thalino=" . urlencode($_POST['thalino'] ?? '')
            . "&tiffinno=" . urlencode($_POST['tiffinno'] ?? '')
            . "&general=" . urlencode($_POST['general'] ?? '')
            . "&year=" . urlencode($_POST['year'] ?? '')
            . "&action=start&sdate=" . urlencode($sdate) . "&edate=" . urlencode($edate));
        exit;
    }
}

header("Location: /fmb/users/index.php");
exit;
