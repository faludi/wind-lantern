<?php
declare(strict_types=1);
require_once __DIR__ . '/../html/lantern_keys.php';
require_once __DIR__ . '/../html/admin_actions.php';

function expect_key($expected, $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE lanterns (
    id INTEGER PRIMARY KEY, mac_address TEXT UNIQUE, is_active INTEGER DEFAULT 1,
    key_download_allowed INTEGER DEFAULT 1,
    key_revoked INTEGER DEFAULT 0, key_hash TEXT, pending_key_nonce TEXT, revoked_pending_nonce TEXT,
    keyless_attempt_at TEXT
)');
$pdo->exec("INSERT INTO lanterns (id, mac_address) VALUES (1, 'AABBCCDDEEFF'), (2, '112233445566')");
$secret = str_repeat('s', 32);
$row = fn(string $mac) => lantern_lock($pdo, $mac);
$existing = 'AABBCCDDEEFF';
$new = '112233445566';
expect_key('denied', lantern_checkin_auth($row($existing) + ['legacy_mac_checkin' => 1], null), 'Old legacy flag cannot permit keyless access');
expect_key('denied', lantern_checkin_auth($row($new), null), 'New lantern requires key');
expect_key('denied', lantern_checkin_auth($row($existing), 'invalid'), 'Bad credentials are denied');

$key = lantern_request_key($pdo, $existing, $secret);
expect_key(64, strlen($key), 'Issued key length');
expect_key($key, lantern_request_key($pdo, $existing, $secret), 'Lost key response can be retried');
expect_key('denied', lantern_checkin_auth($row($existing), null), 'Pending enrollment does not allow keyless check-in');
expect_key('denied', lantern_checkin_auth($row($existing), $key), 'Unconfirmed key cannot check in');
expect_key('denied', lantern_confirm_key($pdo, $existing, str_repeat('0', 64), $secret), 'Wrong confirmation rejected');
expect_key('confirmed', lantern_confirm_key($pdo, $existing, $key, $secret), 'Confirm key');
expect_key('confirmed', lantern_confirm_key($pdo, $existing, $key, $secret), 'Lost confirmation response can be retried');
expect_key(null, lantern_request_key($pdo, $existing, $secret), 'Confirmed enrollment closes download');
if ($row($existing)['keyless_attempt_at'] === null) throw new RuntimeException('Denied key request should record warning');
expect_key('denied', lantern_checkin_auth($row($existing), null), 'Confirmed lantern requires a key');
expect_key('allowed', lantern_checkin_auth($row($existing), $key), 'Confirmed key authenticates');

$reset = handle_admin_post($pdo, true, ['action' => 'reset_enrollment', 'lantern_id' => '1']);
expect_key([], $reset['errors'], 'Reset succeeds');
expect_key(null, $row($existing)['keyless_attempt_at'], 'Reset clears warning');
expect_key('revoked', lantern_checkin_auth($row($existing), $key), 'Revoked key cannot check in');
expect_key('revoked', lantern_confirm_key($pdo, $existing, $key, $secret), 'Lost confirmation detects revocation');
expect_key('denied', lantern_checkin_auth($row($existing), null), 'Reset does not allow keyless check-ins');
lantern_record_keyless_attempt($pdo, $row($existing));
expect_key(null, $row($existing)['keyless_attempt_at'], 'Replacement enrollment does not warn');
$replacement = lantern_request_key($pdo, $existing, $secret);
if ($replacement === $key) throw new RuntimeException('Replacement key must differ');
expect_key('confirmed', lantern_confirm_key($pdo, $existing, $replacement, $secret), 'Confirm replacement');
expect_key('denied', lantern_checkin_auth($row($existing), $key), 'Old key invalid after replacement');
expect_key('allowed', lantern_checkin_auth($row($existing), $replacement), 'Replacement authenticates');
expect_key(null, lantern_request_key($pdo, $existing, $secret), 'Replacement closes download');
expect_key('confirmed', lantern_confirm_key($pdo, $existing, $replacement, $secret), 'Confirmed key can be retried');
expect_key(null, $row($existing)['keyless_attempt_at'], 'Authenticated confirmation clears warning');

$pending = lantern_request_key($pdo, $new, $secret);
handle_admin_post($pdo, true, ['action' => 'reset_enrollment', 'lantern_id' => '2']);
expect_key('revoked', lantern_confirm_key($pdo, $new, $pending, $secret), 'Reset invalidates interrupted enrollment');
$fresh = lantern_request_key($pdo, $new, $secret);
if ($fresh === $pending) throw new RuntimeException('Reset must rotate pending key');
expect_key('confirmed', lantern_confirm_key($pdo, $new, $fresh, $secret), 'New lantern confirms key');
expect_key('denied', lantern_checkin_auth($row($new), null), 'New lantern requires a key after confirmation');
$pdo->exec("UPDATE lanterns SET is_active = 0, key_download_allowed = 1 WHERE mac_address = '$new'");
expect_key(null, lantern_request_key($pdo, $new, $secret), 'Inactive lantern cannot request a key');
expect_key('denied', lantern_confirm_key($pdo, $new, $fresh, $secret), 'Inactive lantern cannot confirm');

echo "lantern_keys tests passed\n";
