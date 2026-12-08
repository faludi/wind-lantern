<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/fast_update.php';

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();
$lastActivity = $_SESSION['last_activity'] ?? null;
enforce_session_timeout();
if ($lastActivity !== null && !empty($_SESSION['user_id'])) {
    $_SESSION['last_activity'] = $lastActivity;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Login required.']);
    exit;
}

try {
    $lanternId = filter_var($_GET['lantern'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($lanternId === false) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid lantern.']);
        exit;
    }
    $sql = 'SELECT last_checkin, settings_update_interval, fast_update_until, settings_revision, reported_revision, reported_status, last_poll_seconds FROM lanterns WHERE id = :id';
    $params = ['id' => $lanternId];
    if (empty($_SESSION['is_admin'])) {
        $sql .= ' AND user_id = :user_id';
        $params['user_id'] = (int)$_SESSION['user_id'];
    }
    $statement = db()->prepare($sql);
    $statement->execute($params);
    $lantern = $statement->fetch();
    if (!$lantern) {
        http_response_code(404);
        echo json_encode(['error' => 'Lantern not found.']);
        exit;
    }
    $now = time();
    echo json_encode([
        'status' => lantern_update_status($lantern, $now),
        'settings_revision' => (int)$lantern['settings_revision'],
        'last_checkin' => $lantern['last_checkin'] ? (int)strtotime((string)$lantern['last_checkin']) : 0,
        'interval' => (int)($lantern['last_poll_seconds'] ?: (int)$lantern['settings_update_interval'] * 60),
        'prediction' => lantern_checkin_prediction($lantern, $now),
        'fast_update_until' => (int)$lantern['fast_update_until'],
        'now' => $now,
    ]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Service unavailable.']);
}
