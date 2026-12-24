<?php
require_once __DIR__ . '/helpers.php';

function menu_owner(mysqli $link): ?array
{
    $email = $_SESSION['email'] ?? '';
    if ($email === '' || empty($_SESSION['thaliid'])) return null;
    $owner = db_query($link, "SELECT id, Thali, yearly_hub, thalisize, extraRoti, lessRice
        FROM thalilist WHERE id = ? AND (Email_ID = ? OR SEmail_ID = ?)
        AND Active IS NOT NULL AND hardstop != 1
        AND thalisize IN ('Mini','Small','Medium','Large','Friday')",
        'sss', [$_SESSION['thaliid'], $email, $email])->fetch_assoc();
    return !empty($owner['Thali']) && !empty($owner['yearly_hub']) ? $owner : null;
}

function menu_revision(array $row): string
{
    return hash('sha256', serialize([(string)$row['id'], $row['menu_date'], $row['menu_type'], $row['menu_item']]));
}

function roti_limit(array $base, array $owner): int
{
    $key = match (strtolower(trim($owner['thalisize'] ?? ''))) {
        'mini' => 'tqty', 'medium' => 'mqty', 'large' => 'lqty', default => 'sqty'
    };
    $extra = strcasecmp(trim($base['roti']['item'] ?? ''), 'Roti') === 0 ? (int)$owner['extraRoti'] : 0;
    return max(0, (int)($base['roti'][$key] ?? 0) + max(0, $extra));
}

// The published menu owns dish names and limits. A saved row only selects quantities.
function menu_choices(array $base, array $owner, array $saved = []): array
{
    $items = [];
    foreach (['sabji','tarkari','rice','roti','extra'] as $key) {
        $name = trim($base[$key]['item'] ?? '');
        if ($name === '') continue;
        $limit = $key === 'roti' ? roti_limit($base, $owner) : max(0, (float)($base[$key]['qty'] ?? 0));
        $qty = $limit;
        if ($key === 'rice' && preg_match('/biryani|chawal|rice|pulav|pulao|khichdi/i', $name)) {
            $qty -= (int)$owner['lessRice'];
        }
        if ($key === 'roti' && strcasecmp($name, 'Roti') === 0) {
            $qty += min(0, (int)$owner['extraRoti']);
        }
        if (($saved[$key]['item'] ?? null) === $name && is_numeric($saved[$key]['qty'] ?? null)) {
            $qty = (float)$saved[$key]['qty'];
        }
        $items[$key] = ['item' => $name, 'qty' => max(0, min($limit, $key === 'roti' ? (int)$qty : $qty))];
    }
    return $items;
}

function menu_save_action(array $before, array $after, array $defaults): string
{
    if ($before == $after) return 'nochange';
    if ($after == $defaults) return 'restored';
    foreach ($after as $key => $dish) {
        if ($dish != $before[$key] && $dish != $defaults[$key]) return 'edit';
    }
    return 'partial_restore';
}

// Only carry edits forward for unchanged dishes and published portions.
function republished_choices(array $previous, array $next, array $owner, array $saved): array
{
    foreach ($saved as $key => $choice) {
        $before = $previous[$key] ?? [];
        $after = $next[$key] ?? [];
        $quantityChanged = $key === 'roti'
            ? roti_limit($previous, $owner) !== roti_limit($next, $owner)
            : (float)($before['qty'] ?? 0) !== (float)($after['qty'] ?? 0);
        if ($quantityChanged || ($before['item'] ?? null) !== ($after['item'] ?? null)) {
            unset($saved[$key]);
        }
    }
    return menu_choices($next, $owner, $saved);
}

function menu_schedule(mysqli $link, array $owner, ?int $id = null, bool $lock = false, bool $upcomingOnly = false): array
{
    $sql = "SELECT m.id, m.menu_date, m.menu_type, m.menu_item, u.menu_item AS choices,
            s.stop_date, f.menu_feed, f.feedback FROM menu_list m
        LEFT JOIN user_menu u ON u.menu_date=m.menu_date AND u.thali=?
        LEFT JOIN stop_thali s ON s.stop_date=m.menu_date AND s.thali=?
        LEFT JOIN user_feedmenu f ON f.menu_date=m.menu_date AND f.thali=?";
    $params = array_fill(0, 3, (string)$owner['id']);
    if ($id !== null) {
        $sql .= ' WHERE m.id=?';
        $params[] = $id;
    }
    if ($upcomingOnly) {
        $sql .= " WHERE m.menu_type='thaali' AND m.menu_date >= ?";
        $params[] = date('Y-m-d');
    }
    $sql .= $lock ? ' FOR UPDATE' : ' ORDER BY m.menu_date DESC';
    $result = db_query($link, $sql, $upcomingOnly ? 'ssss' : ($id === null ? 'sss' : 'sssi'), $params);
    $events = [];
    while ($row = $result->fetch_assoc()) {
        $row['revision'] = hash('sha256', serialize([menu_revision($row), $row['choices'], $row['stop_date'],
            (string)$owner['id'], $owner['thalisize'], (int)$owner['extraRoti'], (int)$owner['lessRice']]));
        $base = decode_menu_item($row['menu_item']);
        $row['max_item'] = $base;
        $row['menu_item'] = $row['menu_type'] === 'thaali'
            ? menu_choices($base, $owner, decode_menu_item($row['choices'])) : $base;
        $row['rotiMaxQty'] = roti_limit($base, $owner);
        $row['status'] = $row['stop_date'] === null ? 'start' : 'stop';
        $row['menu_feed'] = decode_menu_item($row['menu_feed']);
        $row['thalisize'] = $owner['thalisize'];
        $row['extraRoti'] = $owner['extraRoti'];
        unset($row['choices'], $row['stop_date']);
        $events[$row['id']] = $row;
    }
    return $events;
}
