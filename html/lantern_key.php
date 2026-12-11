<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lantern_keys.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403);
    echo json_encode(['error' => 'HTTPS required.']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST required.']);
    exit;
}
$body = json_decode((string)file_get_contents('php://input'), true);
$mac = is_array($body) ? normalize_mac((string)($body['mac'] ?? '')) : null;
if ($mac === null) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request.']);
    exit;
}

try {
    $secret = lantern_key_secret();
    if (($body['action'] ?? '') === 'request') {
        $key = lantern_request_key(db(), $mac, $secret);
        if ($key !== null) {
            echo json_encode(['key' => $key]);
            exit;
        }
    } elseif (($body['action'] ?? '') === 'confirm') {
        $key = lantern_authorization_key();
        $result = $key !== null ? lantern_confirm_key(db(), $mac, $key, $secret) : 'denied';
        if ($result === 'confirmed') {
            echo json_encode(['ok' => true]);
            exit;
        }
        if ($result === 'revoked') {
            http_response_code(403);
            echo json_encode(['error' => 'key_revoked']);
            exit;
        }
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid request.']);
        exit;
    }
    http_response_code(403);
    echo json_encode(['error' => 'Enrollment denied.']);
} catch (Throwable $error) {
    error_log('Lantern enrollment failed: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Service unavailable.']);
}
