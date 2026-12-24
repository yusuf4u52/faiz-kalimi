<?php
include('connection.php');
include('_authCheck.php');
require_once('helpers.php');

if (!isset($_POST['menu_id'], $_POST['thali']) || !ctype_digit((string) $_POST['menu_id'])) {
    header("Location: /fmb/users/index.php");
    exit;
}

$action = $_POST['action'] ?? null;
$thali = (string) $_POST['thali'];

// Self-service actions may only ever act on the caller's own thali.
if (in_array($action, ['change_menu', 'feedback_menu'], true) && $thali !== (string) ($_SESSION['thaliid'] ?? '')) {
    header("Location: /fmb/users/index.php");
    exit;
}

// The admin action edits an arbitrary thali by design, so it needs its own
// privilege check rather than relying on ownership. This matches the role
// gate for thalisearch.php in _authCheck.php.
if ($action === 'admin_change_menu' && !in_array($_SESSION['role'] ?? '', ['admin', 'superadmin'], true)) {
    header("Location: /fmb/users/index.php");
    exit;
}

require_once __DIR__ . '/menu_state.php';
$menuId = (int)$_POST['menu_id'];
$admin = $action === 'admin_change_menu';
$link->begin_transaction();
// Lock the published row first, in the same order as admin publication.
db_query($link, 'SELECT id FROM menu_list WHERE id=? FOR UPDATE', 'i', [$menuId]);
$owner = $admin
    ? db_query($link, 'SELECT id, thalisize, extraRoti, lessRice FROM thalilist WHERE id=?', 's', [$thali])->fetch_assoc()
    : menu_owner($link);
$current = $owner ? (menu_schedule($link, $owner, $menuId, true)[$menuId] ?? null) : null;
if (!$current || $current['menu_type'] !== 'thaali' || $current['revision'] !== ($_POST['revision'] ?? null)) {
    $link->rollback();
    $target = $admin ? 'thalisearch.php?' . http_build_query([
        'thalino' => $_POST['thalino'] ?? '', 'tiffinno' => $_POST['tiffinno'] ?? '',
        'general' => $_POST['general'] ?? '', 'year' => $_POST['year'] ?? ''
    ]) . '&' : 'index.php?';
    header('Location: /fmb/users/' . $target . 'action=stale');
    exit;
}
$menu_date = $current['menu_date'];

date_default_timezone_set('Asia/Kolkata');

if ($action === 'change_menu') {
    $GivenDate = new DateTime($menu_date . ' 17:00:00');
    $GivenDate->modify('-1 day');
    $GivenDate = $GivenDate->format('Y-m-d H:i:s');
    $CurrentDate = date('Y-m-d H:i:s');
}

if ($action === 'admin_change_menu') {
    $GivenDate = (new DateTime($menu_date . ' 23:00:00'))->format('Y-m-d H:i:s');
    $CurrentDate = date('Y-m-d H:i:s');
}

if (in_array($action, ['change_menu', 'admin_change_menu'], true) && !empty($CurrentDate) && !empty($GivenDate) && $CurrentDate < $GivenDate) {
    $stopped = $current['status'] === 'stop';
    $items = $current['menu_item'];
    $start = isset($_POST['status']);
    if ($start) {
        $posted = $_POST['menu_item'] ?? [];
        foreach ($items as $course => $item) {
            if (!is_numeric($posted[$course]['qty'] ?? null)) {
                $link->rollback();
                http_response_code(422);
                exit('Incomplete menu. Reopen the date and try again.');
            }
            $items[$course]['qty'] = $posted[$course]['qty'];
        }
        $items = menu_choices($current['max_item'], $owner, $items);
        $start = !empty($items['sabji']['qty']) || !empty($items['tarkari']['qty']) || !empty($items['rice']['qty']);
    }
    if (!$start) {
        db_query($link, "INSERT INTO stop_thali (thali, stop_date) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE stop_date=VALUES(stop_date)", 'ss', [$thali, $menu_date]);
        db_query($link, "DELETE FROM user_menu WHERE menu_date=? AND thali=?", 'ss', [$menu_date, $thali]);
        $resultAction = $stopped ? 'astop' : 'stop';
    } else {
        if ($stopped) {
            db_query($link, "DELETE FROM stop_thali WHERE stop_date=? AND thali=?", 'ss', [$menu_date, $thali]);
        }
        $defaults = menu_choices($current['max_item'], $owner);
        $outcome = menu_save_action($current['menu_item'], $items, $defaults);
        // Keep rows needed by kitchen reports for standing rice and roti preferences.
        $standard = menu_choices($current['max_item'], array_replace($owner, ['lessRice' => 0, 'extraRoti' => 0]));
        if ($items == $defaults && $defaults == $standard) {
            db_query($link, "DELETE FROM user_menu WHERE menu_date=? AND thali=?", 'ss', [$menu_date, $thali]);
        } elseif ($stopped || $outcome !== 'nochange') {
            db_query($link, "INSERT INTO user_menu (thali, menu_date, menu_item) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE menu_item=VALUES(menu_item)",
                'sss', [$thali, $menu_date, encode_menu_item($items)]);
        }
        $resultAction = ($stopped ? 's' : '') . $outcome;
    }
} else {
    $resultAction = 'rsvp';
}

if ($action !== 'feedback_menu') $link->commit();

if ($action === 'change_menu') {
    header("Location: /fmb/users/index.php?action=" . urlencode($resultAction) . "&date=" . urlencode($menu_date));
    exit;
}

if ($action === 'admin_change_menu') {
    header("Location: /fmb/users/thalisearch.php?thalino=" . urlencode($_POST['thalino'] ?? '')
        . "&tiffinno=" . urlencode($_POST['tiffinno'] ?? '')
        . "&general=" . urlencode($_POST['general'] ?? '')
        . "&year=" . urlencode($_POST['year'] ?? '')
        . "&action=" . urlencode($resultAction) . "&date=" . urlencode($menu_date));
    exit;
}

if ($action === 'feedback_menu') {
    $user_feedmenu = db_query($link, "SELECT id FROM user_feedmenu WHERE `menu_date` = ? AND `thali` = ?", "ss", [$menu_date, $thali]);
    $feedbackAction = $user_feedmenu->num_rows > 0 ? 'editfeed' : 'addfeed';

    db_query(
        $link,
        "INSERT INTO `user_feedmenu` (`thali`, `menu_date`, `menu_feed`, `feedback`) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE `menu_feed` = VALUES(`menu_feed`), `feedback` = VALUES(`feedback`)",
        "ssss",
        [$thali, $menu_date, encode_menu_item($_POST['menu_item'] ?? []), (string) ($_POST['feedback'] ?? '')]
    );

    $link->commit();
    header("Location: /fmb/users/index.php?action=" . urlencode($feedbackAction) . "&date=" . urlencode($menu_date));
    exit;
}

header("Location: /fmb/users/index.php");
exit;
