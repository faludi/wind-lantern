<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings_schema.php';
require_once __DIR__ . '/fast_update.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$mac = normalize_mac((string)($_GET['mac'] ?? ''));
if ($mac === null) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid MAC address.']);
    exit;
}

try {
    $pdo = db();
    $settingsFields = lantern_settings_schema();
    $settingsColumns = implode(', ', array_keys($settingsFields));
    $statement = $pdo->prepare(
        'SELECT ' . $settingsColumns . ', fast_update_until, settings_revision' .
        ' FROM lanterns WHERE mac_address = :mac AND is_active = 1'
    );
    $statement->execute(['mac' => $mac]);
    $lantern = $statement->fetch();
    if (!$lantern) {
        http_response_code(404);
        echo json_encode(['error' => 'Lantern not found.']);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid request.']);
            exit;
        }
        try {
            if (($body['action'] ?? '') === 'activate_fast') {
                activate_fast_update($pdo, $mac, (string)($body['request_id'] ?? ''), time());
                $statement = $pdo->prepare('SELECT fast_update_until FROM lanterns WHERE mac_address = :mac AND is_active = 1');
                $statement->execute(['mac' => $mac]);
                $expires = (int)$statement->fetchColumn();
            } elseif (($body['action'] ?? '') === 'deactivate_fast') {
                deactivate_fast_update($pdo, $mac, (string)($body['request_id'] ?? ''));
                $statement = $pdo->prepare('SELECT fast_update_until FROM lanterns WHERE mac_address = :mac AND is_active = 1');
                $statement->execute(['mac' => $mac]);
                $expires = (int)$statement->fetchColumn();
            } elseif (($body['action'] ?? '') === 'report_settings') {
                $revision = filter_var($body['revision'] ?? null, FILTER_VALIDATE_INT);
                if ($revision === false) throw new InvalidArgumentException('Invalid revision.');
                report_settings_result($pdo, $mac, $revision, (string)($body['status'] ?? ''));
            } else {
                throw new InvalidArgumentException('Unknown action.');
            }
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            echo json_encode(['error' => $error->getMessage()]);
            exit;
        }
        $result = ['ok' => true];
        if (isset($expires)) {
            $result['fast_update_until'] = $expires;
            $result['fast_update_remaining'] = max(0, $expires - time());
        }
        echo json_encode($result);
        exit;
    }

    $version = substr(trim((string)($_GET['version'] ?? '')), 0, 32);
    $fastInterval = filter_var($_GET['fast_interval'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3600]]);
    $pollSeconds = $fastInterval !== false && fast_update_active($lantern, time())
        ? $fastInterval : (int)$lantern['settings_update_interval'] * 60;
    $statement = $pdo->prepare('UPDATE lanterns SET last_checkin = NOW(), firmware_version = COALESCE(:version, firmware_version), last_poll_seconds = :poll_seconds WHERE mac_address = :mac');
    $statement->execute(['mac' => $mac, 'version' => $version !== '' ? $version : null, 'poll_seconds' => $pollSeconds]);

    // Atomic claim so the one-time trigger is delivered once and then cleared.
    $statement = $pdo->prepare('UPDATE lanterns SET update_firmware = 0 WHERE mac_address = :mac AND update_firmware = 1');
    $statement->execute(['mac' => $mac]);
    $updateFirmware = $statement->rowCount() === 1;

    $response = [
        'update_firmware' => $updateFirmware,
        'settings_revision' => (int)$lantern['settings_revision'],
        'fast_update_until' => (int)$lantern['fast_update_until'],
        'fast_update_remaining' => max(0, (int)$lantern['fast_update_until'] - time()),
    ] + lantern_settings_payload($lantern);
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Service unavailable.']);
}