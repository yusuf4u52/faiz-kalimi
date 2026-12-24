<?php
include('../connection.php');
include('../_authCheck.php');
require_once('helpers.php');

require_once __DIR__ . '/../menu_state.php';

$action = $_POST['action'] ?? '';
$menuDate = (string)($_POST['menu_date'] ?? '');
$menuId = (int)($_POST['menu_id'] ?? 0);
$parsed = DateTime::createFromFormat('!Y-m-d', $menuDate);
if (!$parsed || $parsed->format('Y-m-d') !== $menuDate ||
    !in_array($action, ['add_menu','edit_menu','delete_menu'], true) ||
    ($action !== 'delete_menu' && !in_array($_POST['menu_type'] ?? '', VALID_MENU_TYPES, true))) {
    header('Location: /fmb/users/menu/list.php?action=error');
    exit;
}

$link->begin_transaction();
if ($action !== 'add_menu') {
    $old = db_query($link, "SELECT * FROM menu_list WHERE id=? FOR UPDATE", 'i', [$menuId])->fetch_assoc();
    if (!$old || menu_revision($old) !== ($_POST['revision'] ?? null)) {
        $link->rollback();
        header('Location: /fmb/users/menu/list.php?action=stale');
        exit;
    }
    $oldDate = $old['menu_date'];
    if ($action === 'delete_menu') {
        db_query($link, "DELETE FROM user_menu WHERE menu_date=?", 's', [$oldDate]);
        db_query($link, "DELETE FROM menu_list WHERE id=?", 'i', [$menuId]);
        $link->commit();
        header('Location: /fmb/users/menu/list.php?action=delete&date=' . $oldDate);
        exit;
    }
}

$menuType = $_POST['menu_type'] ?? null;
$menuItemInput = $_POST['menu_item'] ?? [];

$menu_item = [];

if ($menuType === 'miqaat') {
    if (!empty($menuItemInput['miqaat'])) {
        $menu_item['miqaat'] = trim((string) $menuItemInput['miqaat']);
    }
} elseif ($menuType === 'thaali') {

    /**
     * Ensure a dish exists in food_list, inserting it if new — as a single
     * atomic upsert instead of SELECT-then-INSERT. Relies on the
     * UNIQUE KEY (dish_name, dish_type) added in schema-modernization.sql;
     * the ON DUPLICATE KEY UPDATE clause is a harmless no-op write that
     * exists only to make this a valid upsert (MySQL requires the clause
     * to do *something* — id=id is the standard idiom for "match and skip").
     */
    $ensureDish = function (string $dishName, string $dishType) use ($link): void {
        db_query(
            $link,
            "INSERT INTO food_list (`dish_name`, `dish_type`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `id` = `id`",
            "ss",
            [$dishName, $dishType]
        );
    };

    if (!empty($menuItemInput['sabji']['item'])) {
        $item = trim((string) $menuItemInput['sabji']['item']);
        $ensureDish($item, '1');
        $menu_item['sabji']['item'] = $item;
        $menu_item['sabji']['qty'] = (int) ($menuItemInput['sabji']['qty'] ?? 0);
    }

    if (!empty($menuItemInput['tarkari']['item'])) {
        $item = trim((string) $menuItemInput['tarkari']['item']);
        $ensureDish($item, '2');
        $menu_item['tarkari']['item'] = $item;
        $menu_item['tarkari']['qty'] = (int) ($menuItemInput['tarkari']['qty'] ?? 0);
    }

    if (!empty($menuItemInput['rice']['item'])) {
        $item = trim((string) $menuItemInput['rice']['item']);
        $ensureDish($item, '3');
        $menu_item['rice']['item'] = $item;
        $menu_item['rice']['qty'] = (int) ($menuItemInput['rice']['qty'] ?? 0);
    }

    if (!empty($menuItemInput['roti']['item'])) {
        $item = trim((string) $menuItemInput['roti']['item']);
        $ensureDish($item, '4');
        $menu_item['roti']['item'] = $item;
        $menu_item['roti']['tqty'] = (int) ($menuItemInput['roti']['tqty'] ?? 0);
        $menu_item['roti']['sqty'] = (int) ($menuItemInput['roti']['sqty'] ?? 0);
        $menu_item['roti']['mqty'] = (int) ($menuItemInput['roti']['mqty'] ?? 0);
        $menu_item['roti']['lqty'] = (int) ($menuItemInput['roti']['lqty'] ?? 0);
    }

    if (!empty($menuItemInput['extra']['item'])) {
        $item = trim((string) $menuItemInput['extra']['item']);
        // Preserved from the original: extras are stored under dish_type '1' too.
        $ensureDish($item, '5');
        $menu_item['extra']['item'] = $item;
        $menu_item['extra']['qty'] = (int) ($menuItemInput['extra']['qty'] ?? 0);
    }
}

try {
    if ($action === 'add_menu') {
        db_query($link, "INSERT INTO menu_list (menu_date, menu_type, menu_item) VALUES (?, ?, ?)",
            'sss', [$menuDate, $menuType, encode_menu_item($menu_item)]);
    } else {
        if ($oldDate !== $menuDate) {
            // Stops are calendar dates. Selections and feedback belong to the meal.
            foreach (['user_menu', 'user_feedmenu'] as $table) {
                if (db_query($link, "SELECT thali FROM $table WHERE menu_date=? FOR UPDATE", 's', [$menuDate])->num_rows) {
                    throw new DomainException('Destination has meal data');
                }
                db_query($link, "UPDATE $table SET menu_date=? WHERE menu_date=?", 'ss', [$menuDate, $oldDate]);
            }
        }
        db_query($link, "UPDATE menu_list SET menu_date=?, menu_type=?, menu_item=? WHERE id=?",
            'sssi', [$menuDate, $menuType, encode_menu_item($menu_item), $menuId]);
    }

    if ($menuType === 'miqaat') {
        db_query($link, "DELETE FROM user_menu WHERE menu_date=?", 's', [$menuDate]);
    } else {
        // Include both existing selections and households with automatic defaults.
        $rows = db_query($link, "SELECT t.id, t.thalisize, t.extraRoti, t.lessRice, u.menu_item
            FROM thalilist t LEFT JOIN user_menu u ON u.thali=t.id AND u.menu_date=?
            LEFT JOIN stop_thali s ON s.thali=t.id AND s.stop_date=?
            WHERE u.thali IS NOT NULL OR (s.thali IS NULL AND
                ((t.lessRice>0 AND ?=1) OR (t.extraRoti!=0 AND ?=1))) FOR UPDATE",
            'ssii', [$menuDate, $menuDate, isset($menu_item['rice']), isset($menu_item['roti'])]);
        $previous = decode_menu_item($old['menu_item'] ?? null);
        while ($owner = $rows->fetch_assoc()) {
            $saved = decode_menu_item($owner['menu_item']);
            $choices = republished_choices($previous, $menu_item, $owner, $saved);
            if ($owner['menu_item'] === null && $choices == menu_choices($menu_item, array_replace($owner, ['extraRoti'=>0,'lessRice'=>0]))) continue;
            db_query($link, "INSERT INTO user_menu (thali, menu_date, menu_item) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE menu_item=VALUES(menu_item)",
                'sss', [$owner['id'], $menuDate, encode_menu_item($choices)]);
        }
    }
    $link->commit();
    $status = $action === 'add_menu' ? 'add' : 'edit';
} catch (Throwable $error) {
    $duplicate = $error->getCode() === 1062 || $link->errno === 1062;
    $link->rollback();
    if (!$duplicate && !($error instanceof DomainException)) throw $error;
    $status = $action === 'add_menu' ? 'existed' : 'conflict';
}
header("Location: /fmb/users/menu/list.php?action=$status&date=$menuDate");
exit;
