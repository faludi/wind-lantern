<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings_schema.php';
require_once __DIR__ . '/settings_actions.php';
require_once __DIR__ . '/fast_update.php';
require_once __DIR__ . '/lantern_keys.php';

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
    $key = lantern_authorization_key();
    if ($key !== null && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')) {
        http_response_code(403);
        echo json_encode(['error' => 'HTTPS required.']);
        exit;
    }
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed.']);
        exit;
    }
    $pdo->beginTransaction();
    $lantern = lantern_lock($pdo, $mac);
    if (!$lantern) {
        $pdo->commit();
        http_response_code(404);
        echo json_encode(['error' => 'Lantern not found.']);
        exit;
    }
    $auth = lantern_checkin_auth($lantern, $key);
    if ($auth !== 'allowed') {
        if ($auth === 'denied') lantern_record_keyless_attempt($pdo, $lantern);
        $pdo->commit();
        http_response_code(403);
        echo json_encode(['error' => $auth === 'revoked' ? 'key_revoked' : 'Unauthorized.']);
        exit;
    }
    if ($key !== null && $lantern['keyless_attempt_at'] !== null) {
        $statement = $pdo->prepare('UPDATE lanterns SET keyless_attempt_at = NULL WHERE mac_address = :mac');
        $statement->execute(['mac' => $mac]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) {
            $pdo->rollBack();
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
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['error' => $error->getMessage()]);
            exit;
        }
        $result = ['ok' => true];
        if (isset($expires)) {
            $result['fast_update_until'] = $expires;
            $result['fast_update_remaining'] = max(0, $expires - time());
        }
        $pdo->commit();
        echo json_encode($result);
        exit;
    }

    $now = time();
    if (should_reset_settings_update_interval($lantern, $now)) {
        $statement = $pdo->prepare(
            'UPDATE lanterns SET settings_update_interval = 15, settings_last_changed_at = :changed_at,
             settings_revision = settings_revision + 1 WHERE mac_address = :mac'
        );
        $statement->execute(['changed_at' => $now, 'mac' => $mac]);
        $lantern['settings_update_interval'] = 15;
        $lantern['settings_last_changed_at'] = $now;
        $lantern['settings_revision'] = (int)$lantern['settings_revision'] + 1;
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
    $pdo->commit();
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Lantern check-in failed: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Service unavailable.']);
}