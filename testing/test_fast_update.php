<?php
declare(strict_types=1);
require_once __DIR__ . '/../html/fast_update.php';

function expect_value($expected, $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException("$message: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE lanterns (
    mac_address TEXT, is_active INTEGER, fast_update_until INTEGER, fast_update_request TEXT,
    settings_revision INTEGER, reported_revision INTEGER, reported_status TEXT
)');
$pdo->exec("INSERT INTO lanterns VALUES ('AABBCCDDEEFF', 1, 0, NULL, 2, 0, NULL)");
$row = fn() => $pdo->query('SELECT * FROM lanterns')->fetch(PDO::FETCH_ASSOC);
$id = '0123456789abcdef';
expect_value(2 * 60 * 60, FAST_UPDATE_DURATION_SECONDS, 'Fast mode duration is two hours');
activate_fast_update($pdo, 'AABBCCDDEEFF', $id, 1000);
expect_value(1000 + FAST_UPDATE_DURATION_SECONDS, (int)$row()['fast_update_until'], 'Button activates fast mode');
activate_fast_update($pdo, 'AABBCCDDEEFF', $id, 2000);
expect_value(1000 + FAST_UPDATE_DURATION_SECONDS, (int)$row()['fast_update_until'], 'Retry does not extend expiry');
activate_fast_update($pdo, 'AABBCCDDEEFF', 'abcdef0123456789', 2000);
expect_value(1000 + FAST_UPDATE_DURATION_SECONDS, (int)$row()['fast_update_until'], 'Press while active does not extend expiry');
activate_fast_update($pdo, 'AABBCCDDEEFF', 'abcdef0123456789', 1000 + FAST_UPDATE_DURATION_SECONDS);
expect_value(1000 + FAST_UPDATE_DURATION_SECONDS, (int)$row()['fast_update_until'], 'Late retry cannot reactivate');
activate_fast_update($pdo, 'AABBCCDDEEFF', '1111111111111111', 1000 + FAST_UPDATE_DURATION_SECONDS);
expect_value(1000 + 2 * FAST_UPDATE_DURATION_SECONDS, (int)$row()['fast_update_until'], 'New request activates after expiry');
$disableId = '2222222222222222';
deactivate_fast_update($pdo, 'AABBCCDDEEFF', $disableId);
expect_value(0, (int)$row()['fast_update_until'], 'Button deactivates fast mode');
deactivate_fast_update($pdo, 'AABBCCDDEEFF', $disableId);
expect_value(0, (int)$row()['fast_update_until'], 'Retried request keeps regular mode');
activate_fast_update($pdo, 'AABBCCDDEEFF', '3333333333333333', 3000);
expect_value(3000 + FAST_UPDATE_DURATION_SECONDS, (int)$row()['fast_update_until'], 'Fast mode can be reactivated after deactivation');
report_settings_result($pdo, 'AABBCCDDEEFF', 1, 'applied');
expect_value(0, (int)$row()['reported_revision'], 'Stale acknowledgment is ignored');
report_settings_result($pdo, 'AABBCCDDEEFF', 2, 'failed');
expect_value('failed', $row()['reported_status'], 'Current failure is recorded');
report_settings_result($pdo, 'AABBCCDDEEFF', 2, 'applied');
expect_value('applied', $row()['reported_status'], 'Successful retry is recorded');

$status = [
    'reported_revision' => 1, 'settings_revision' => 2, 'reported_status' => 'applied',
    'fast_update_until' => 3000, 'last_checkin' => date('Y-m-d H:i:s', 1000),
    'settings_update_interval' => 15, 'last_poll_seconds' => 900,
];
expect_value('Waiting for Lantern', lantern_update_status($status, 1300), 'Remote activation waits for normal check-in');
expect_value('Offline', lantern_update_status($status, 2000), 'Overdue check-in is offline');
$status['reported_revision'] = 2;
expect_value('Applied', lantern_update_status($status, 2000), 'Matching acknowledgment is applied');
$status['reported_status'] = 'failed';
expect_value('Failed', lantern_update_status($status, 2000), 'Matching failure is visible');
echo "fast_update tests passed\n";
