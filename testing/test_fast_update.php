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
expect_value(['kind' => 'expected', 'time' => 1900], lantern_checkin_prediction($status, 1300), 'Remote activation does not change the last delivered interval');
expect_value('Waiting for Lantern', lantern_update_status($status, 1960), 'Overdue allowance includes its boundary');
expect_value('Check-in overdue', lantern_update_status($status, 2000), 'Overdue check-in does not claim the lantern is offline');
$status['last_poll_seconds'] = 5;
expect_value(['kind' => 'expected', 'time' => 1005], lantern_checkin_prediction($status, 1002), 'Fast polling predicts the next fast check-in');
expect_value(['kind' => 'overdue', 'time' => 1005], lantern_checkin_prediction($status, 1100), 'Active fast mode does not imply a regular interval');
$status['fast_update_until'] = 1100;
expect_value(['kind' => 'expected', 'time' => 1005], lantern_checkin_prediction($status, 1002), 'Fast interval remains the estimate before it is due');
expect_value(['kind' => 'possible', 'time' => 1900], lantern_checkin_prediction($status, 1100), 'Expired fast mode may have returned to regular polling');
expect_value('Waiting for Lantern', lantern_update_status($status, 1100), 'Possible regular polling avoids a premature overdue status');
expect_value(['kind' => 'overdue', 'time' => 1900], lantern_checkin_prediction($status, 1900), 'A possible regular check-in is not repeated into the future');
expect_value('Check-in overdue', lantern_update_status($status, 1961), 'Overdue after the possible regular interval and allowance');
$status['fast_update_until'] = 0;
expect_value(['kind' => 'possible', 'time' => 1900], lantern_checkin_prediction($status, 1100), 'Disabled fast mode may have returned to regular polling');
$status['last_poll_seconds'] = null;
expect_value(['kind' => 'expected', 'time' => 1900], lantern_checkin_prediction($status, 1100), 'Older firmware uses the regular interval');
$status['last_checkin'] = null;
expect_value(['kind' => 'unknown', 'time' => null], lantern_checkin_prediction($status, 1100), 'No check-in has no prediction');
expect_value('Check-in unknown', lantern_update_status($status, 1100), 'No check-in does not imply an overdue check-in');
$status['reported_revision'] = 2;
expect_value('Applied', lantern_update_status($status, 2000), 'Matching acknowledgment is applied');
$status['reported_status'] = 'failed';
expect_value('Failed', lantern_update_status($status, 2000), 'Matching failure is visible');
echo "fast_update tests passed\n";
