<?php
require_once __DIR__ . '/_authCheck.php';
require_once __DIR__ . '/menu_state.php';
header('Content-Type: application/json; charset=utf-8');
$owner = menu_owner($link);
session_write_close();
if (!$owner) {
    http_response_code(403);
    exit('{}');
}
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false) {
    http_response_code(400);
    exit('{}');
}
$events = menu_schedule($link, $owner, $id);
if ($id !== null && !$events) http_response_code(404);
echo json_encode(['owner' => (string)$owner['id'], 'events' => (object)$events], JSON_THROW_ON_ERROR);
