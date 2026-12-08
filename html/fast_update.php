<?php
declare(strict_types=1);

const FAST_UPDATE_DURATION_SECONDS = 2 * 60 * 60;
function fast_update_active(array $lantern, int $now): bool {
    return (int)$lantern['fast_update_until'] > $now;
}

function lantern_checkin_prediction(array $lantern, int $now): array {
    $lastCheckin = !empty($lantern['last_checkin']) ? strtotime((string)$lantern['last_checkin']) : false;
    if ($lastCheckin === false) return ['kind' => 'unknown', 'time' => null];

    $regularInterval = (int)$lantern['settings_update_interval'] * 60;
    $interval = (int)($lantern['last_poll_seconds'] ?? 0);
    if ($interval < 1) $interval = $regularInterval;
    $next = $lastCheckin + $interval;

    // The device may have switched to regular polling after the last recorded fast response.
    if ($next <= $now && $interval < $regularInterval && !fast_update_active($lantern, $now)) {
        $next = $lastCheckin + $regularInterval;
        return ['kind' => $next > $now ? 'possible' : 'overdue', 'time' => $next];
    }
    return ['kind' => $next > $now ? 'expected' : 'overdue', 'time' => $next];
}

function lantern_update_status(array $lantern, int $now): string {
    if ((int)$lantern['reported_revision'] === (int)$lantern['settings_revision']) {
        if ($lantern['reported_status'] === 'applied') return 'Applied';
        if ($lantern['reported_status'] === 'failed') return 'Failed';
    }
    $prediction = lantern_checkin_prediction($lantern, $now);
    if ($prediction['time'] === null) return 'Check-in unknown';
    if ($now > $prediction['time'] + 60) return 'Check-in overdue';
    return 'Waiting for Lantern';
}

function report_settings_result(PDO $pdo, string $mac, int $revision, string $status): void {
    if ($revision < 1 || !in_array($status, ['applied', 'failed'], true)) {
        throw new InvalidArgumentException('Invalid settings acknowledgment.');
    }
    $statement = $pdo->prepare(
        'UPDATE lanterns SET reported_revision = :revision, reported_status = :status
         WHERE mac_address = :mac AND is_active = 1
           AND settings_revision = :current_revision AND reported_revision <= :minimum_revision'
    );
    $statement->execute([
        'revision' => $revision, 'status' => $status, 'mac' => $mac,
        'current_revision' => $revision, 'minimum_revision' => $revision,
    ]);
}

function activate_fast_update(PDO $pdo, string $mac, string $requestId, int $now): void {
    if (!preg_match('/^[a-f0-9]{16,64}$/', $requestId)) {
        throw new InvalidArgumentException('Invalid fast update request.');
    }
    $statement = $pdo->prepare(
        'UPDATE lanterns SET fast_update_until = CASE WHEN fast_update_until <= :now THEN :expires ELSE fast_update_until END,
         fast_update_request = :request
         WHERE mac_address = :mac AND is_active = 1
           AND (fast_update_request IS NULL OR fast_update_request <> :previous_request)'
    );
    $statement->execute([
        'expires' => $now + FAST_UPDATE_DURATION_SECONDS, 'request' => $requestId,
        'mac' => $mac, 'now' => $now, 'previous_request' => $requestId,
    ]);
}

function deactivate_fast_update(PDO $pdo, string $mac, string $requestId): void {
    if (!preg_match('/^[a-f0-9]{16,64}$/', $requestId)) {
        throw new InvalidArgumentException('Invalid fast update request.');
    }
    $statement = $pdo->prepare(
        'UPDATE lanterns SET fast_update_until = 0, fast_update_request = :request
         WHERE mac_address = :mac AND is_active = 1
           AND (fast_update_request IS NULL OR fast_update_request <> :previous_request)'
    );
    $statement->execute([
        'request' => $requestId, 'mac' => $mac, 'previous_request' => $requestId,
    ]);
}
