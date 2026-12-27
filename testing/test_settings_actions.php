<?php
declare(strict_types=1);

require_once __DIR__ . '/../html/settings_schema.php';
require_once __DIR__ . '/../html/settings_actions.php';

function test_settings_update_interval_expiry_boundary(): void {
    $settings = ['settings_update_interval' => 5, 'settings_last_changed_at' => 1700000000];
    $threshold = 15 * 24 * 60 * 60;

    assert_same(false, should_reset_settings_update_interval($settings, 1700000000 + $threshold), 'Exactly 15 days is not expired');
    assert_same(true, should_reset_settings_update_interval($settings, 1700000000 + $threshold + 1), 'More than 15 days is expired');

    $settings['settings_update_interval'] = 15;
    assert_same(false, should_reset_settings_update_interval($settings, 1700000000 + $threshold + 1), 'Intervals at 15 minutes do not expire');
    $settings['settings_update_interval'] = 30;
    assert_same(false, should_reset_settings_update_interval($settings, 1700000000 + $threshold + 1), 'Longer intervals do not expire');
}

function assert_same($expected, $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

test_settings_update_interval_expiry_boundary();

$fields = lantern_settings_schema();
$lantern = [
    'address' => 'Current Place',
    'settings_endpoint' => 'https://example.test/checkin.php',
];
$post = [
    'address' => "  350 5th Ave\nNew York; NY ",
    'lantern_brightness' => '75',
    'night_start' => '21',
    'night_end' => '7',
    'night_brightness' => '25',
    'color_temperature' => '-3',
    'flicker_intensity' => '1.5',
    'settings_update_interval' => '500',
    'settings_endpoint' => 'https://example.test/new.php',
];

$admin = validate_lantern_settings_submission($post, $fields, $lantern, true);
assert_same('350 5th Ave New York NY', $admin['address'], 'Address sanitization');
assert_same(75, $admin['setting_values']['lantern_brightness'], 'Integer setting coercion');
assert_same(1.5, $admin['setting_values']['flicker_intensity'], 'Float setting coercion');
assert_same(500, $admin['setting_values']['settings_update_interval'], 'Server interval range');
assert_same('https://example.test/new.php', $admin['setting_values']['settings_endpoint'], 'Admin endpoint update');
assert_same([], $admin['field_errors'], 'Valid admin submission');

$minimumTemperature = validate_lantern_settings_submission(
    array_merge($post, ['color_temperature' => '-20']),
    $fields,
    $lantern,
    true
);
assert_same(-20, $minimumTemperature['setting_values']['color_temperature'], 'Minimum color temperature');
assert_same([], $minimumTemperature['field_errors'], 'Minimum color temperature validation');

$maximumTemperature = validate_lantern_settings_submission(
    array_merge($post, ['color_temperature' => '20']),
    $fields,
    $lantern,
    true
);
assert_same(20, $maximumTemperature['setting_values']['color_temperature'], 'Maximum color temperature');
assert_same([], $maximumTemperature['field_errors'], 'Maximum color temperature validation');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
$pdo->exec("INSERT INTO users VALUES (1, 'lantern-owner')");
$pdo->exec('CREATE TABLE lanterns (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL,
    mac_address TEXT,
    address TEXT,
    settings_endpoint TEXT,
    settings_update_interval INTEGER,
    lantern_brightness INTEGER,
    night_brightness INTEGER,
    night_start INTEGER,
    night_end INTEGER,
    color_temperature INTEGER,
    flicker_intensity REAL,
    settings_last_changed_at INTEGER NOT NULL DEFAULT 0,
    settings_revision INTEGER NOT NULL DEFAULT 1
)');
$pdo->exec("INSERT INTO lanterns VALUES (1, 1, 'AABBCCDDEEFF', 'Old Place', 'https://example.test/checkin.php', 15, 75, 25, 21, 7, -3, 1.5, 0, 1)");
$storedLantern = $pdo->query('SELECT * FROM lanterns WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$persisted = persist_lantern_settings($pdo, $storedLantern, $admin['address'], $admin['setting_values'], $fields);
assert_same($admin['address'], $persisted['lantern']['address'], 'Persisted address');
assert_same(500, $persisted['lantern']['settings_update_interval'], 'Persisted server interval');
assert_same(3, count($persisted['changes']), 'Changed-field summary');
assert_same(2, $persisted['lantern']['settings_revision'], 'Changed settings increment revision');
$unchanged = persist_lantern_settings($pdo, $persisted['lantern'], $admin['address'], $admin['setting_values'], $fields);
assert_same([], $unchanged['changes'], 'Unchanged-field summary');
assert_same(2, $unchanged['lantern']['settings_revision'], 'Unchanged settings retain revision');

$pdo->exec('UPDATE lanterns SET settings_update_interval = 5, settings_last_changed_at = 100 WHERE id = 1');
$lowSettings = $pdo->query('SELECT * FROM lanterns WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$lowValues = $admin['setting_values'];
$lowValues['settings_update_interval'] = 5;
$lowValues['lantern_brightness'] = 76;
persist_lantern_settings($pdo, $lowSettings, $lowSettings['address'], $lowValues, $fields);
$lowSaved = $pdo->query('SELECT lantern_brightness, settings_revision FROM lanterns WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
assert_same(76, (int)$lowSaved['lantern_brightness'], 'Full save applies the changed setting');
assert_same(3, (int)$lowSaved['settings_revision'], 'Full save recognizes the changed setting');
$changedAt = (int)$pdo->query('SELECT settings_last_changed_at FROM lanterns WHERE id = 1')->fetchColumn();
assert_same(true, $changedAt > 100, 'A full save changing another setting refreshes the settings timestamp (' . $changedAt . ')');
assert_same(5, (int)$pdo->query('SELECT settings_update_interval FROM lanterns WHERE id = 1')->fetchColumn(), 'Changing another setting preserves the low interval');
$pdo->exec('UPDATE lanterns SET settings_last_changed_at = 200 WHERE id = 1');
$unchangedLowSettings = $pdo->query('SELECT * FROM lanterns WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
persist_lantern_settings($pdo, $unchangedLowSettings, $unchangedLowSettings['address'], $lowValues, $fields);
assert_same(200, (int)$pdo->query('SELECT settings_last_changed_at FROM lanterns WHERE id = 1')->fetchColumn(), 'An unchanged full save preserves the settings timestamp');

$autosaveFields = ['lantern_brightness', 'night_brightness', 'settings_update_interval', 'color_temperature', 'flicker_intensity', 'night_start', 'night_end'];
$partial = validate_autosave_submission([
    'lantern_brightness' => '42',
    'flicker_intensity' => '2.5',
    'night_start' => '20',
    'night_end' => '9',
], $fields, $autosaveFields);
assert_same([], $partial['errors'], 'Valid partial settings');
$pdo->exec('UPDATE lanterns SET settings_last_changed_at = 300 WHERE id = 1');
persist_autosaved_settings($pdo, 1, $partial['values'], $autosaveFields);
$afterSlider = $pdo->query('SELECT * FROM lanterns WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
assert_same(42, (int)$afterSlider['lantern_brightness'], 'Brightness value saved');
assert_same(2.5, (float)$afterSlider['flicker_intensity'], 'Flicker value saved');
assert_same(20, (int)$afterSlider['night_start'], 'Night start saved');
assert_same(9, (int)$afterSlider['night_end'], 'Night end saved');
assert_same($admin['address'], $afterSlider['address'], 'Partial save preserves address');
assert_same('https://example.test/new.php', $afterSlider['settings_endpoint'], 'Partial save preserves endpoint');
$afterSliderRevision = (int)$afterSlider['settings_revision'];
assert_same(4, $afterSliderRevision, 'Partial save increments revision');
assert_same(true, (int)$afterSlider['settings_last_changed_at'] > 300, 'An autosave changing a setting refreshes the settings timestamp');
$pdo->exec('UPDATE lanterns SET settings_last_changed_at = 400 WHERE id = 1');
persist_autosaved_settings($pdo, 1, $partial['values'], $autosaveFields);
assert_same($afterSliderRevision, (int)$pdo->query('SELECT settings_revision FROM lanterns WHERE id = 1')->fetchColumn(), 'Unchanged partial save retains revision');
assert_same(400, (int)$pdo->query('SELECT settings_last_changed_at FROM lanterns WHERE id = 1')->fetchColumn(), 'An unchanged autosave preserves the settings timestamp');
assert_same([], validate_autosave_submission(['settings_update_interval' => '5'], $fields, $autosaveFields)['errors'], 'Minimum UI interval accepted');
assert_same([], validate_autosave_submission(['settings_update_interval' => '180'], $fields, $autosaveFields)['errors'], 'Maximum UI interval accepted');
assert_same(true, (bool)validate_autosave_submission(['settings_update_interval' => '181'], $fields, $autosaveFields)['errors'], 'Invalid UI interval rejected');
assert_same([], validate_autosave_submission(['night_start' => '23'], $fields, $autosaveFields)['errors'], 'Night start range accepted');
assert_same(true, (bool)validate_autosave_submission(['night_start' => '24'], $fields, $autosaveFields)['errors'], 'Invalid night start rejected');
assert_same(true, (bool)validate_autosave_submission(['settings_endpoint' => 'https://other.test'], $fields, $autosaveFields)['errors'], 'Sensitive field cannot be autosaved');
assert_same(true, (bool)validate_autosave_submission(['lantern_brightness' => ['42']], $fields, $autosaveFields)['errors'], 'Array setting value rejected');
assert_same(true, (bool)validate_autosave_submission([], $fields, $autosaveFields)['errors'], 'Empty settings update rejected');

$logDirectory = sys_get_temp_dir() . '/wind-lantern-settings-' . bin2hex(random_bytes(8));
try {
    $save = function (array $current) use ($pdo, $fields, $autosaveFields): array {
        $values = ['lantern_brightness' => 60];
        $changes = settings_changes($current, $values, $fields);
        persist_autosaved_settings($pdo, (int)$current['id'], $values, $autosaveFields);
        return ['changes' => $changes];
    };
    save_logged_settings($pdo, 1, $save, $fields, $logDirectory);
    assert_same(true, is_dir($logDirectory), 'First settings save creates log directory');
    assert_same(0700, fileperms($logDirectory) & 0777, 'Created log directory is private');
    save_logged_settings($pdo, 1, $save, $fields, $logDirectory);
    $paths = glob($logDirectory . '/*.jsonl');
    assert_same(1, count($paths), 'One daily settings log');
    $lines = file($paths[0], FILE_IGNORE_NEW_LINES);
    assert_same(1, count($lines), 'Unchanged autosave produces no entry');
    $entry = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
    assert_same('lantern-owner', $entry['owner'], 'Log identifies owner');
    assert_same('AABBCCDDEEFF', $entry['mac'], 'Log identifies MAC');
    assert_same('Lantern Brightness', $entry['setting'], 'Log identifies setting');
    assert_same(42, (int)$entry['old_value'], 'Log records old value');
    assert_same(60, $entry['new_value'], 'Log records new value');
    assert_same(true, (bool)preg_match('/T\d\d:\d\d:\d\d-0[45]:00$/', $entry['timestamp']), 'Log timestamp has Eastern offset');

    $failedSave = function (array $current) use ($pdo, $fields, $autosaveFields): array {
        $values = ['lantern_brightness' => 61];
        $changes = settings_changes($current, $values, $fields);
        persist_autosaved_settings($pdo, (int)$current['id'], $values, $autosaveFields);
        return ['changes' => $changes];
    };
    try {
        save_logged_settings($pdo, 1, $failedSave, $fields, $logDirectory . '/missing/logs');
        throw new RuntimeException('A log failure must fail the save.');
    } catch (SettingsLogException $error) {
        assert_same('Unable to create the settings log directory: ' . $logDirectory . '/missing/logs', $error->getMessage(), 'Log failure reported');
    }
    assert_same(60, (int)$pdo->query('SELECT lantern_brightness FROM lanterns WHERE id = 1')->fetchColumn(), 'Log failure rolls back settings');

    $fullSave = function (array $current) use ($pdo, $fields): array {
        $values = [];
        foreach ($fields as $key => $field) {
            if ($key !== 'address') $values[$key] = $current[$key];
        }
        $values['night_start'] = 19;
        return persist_lantern_settings($pdo, $current, 'New Place', $values, $fields);
    };
    save_logged_settings($pdo, 1, $fullSave, $fields, $logDirectory);
    $lines = file($paths[0], FILE_IGNORE_NEW_LINES);
    assert_same(3, count($lines), 'Full settings save logs each changed field');
    $addressEntry = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
    assert_same('Address or Place to be Monitored', $addressEntry['setting'], 'Full save logs address');
    assert_same($admin['address'], $addressEntry['old_value'], 'Full save logs previous address');
    assert_same('New Place', $addressEntry['new_value'], 'Full save logs new address');
    $nightEntry = json_decode($lines[2], true, 512, JSON_THROW_ON_ERROR);
    assert_same('Night Start', $nightEntry['setting'], 'Full save logs numeric field');

    $pdo->exec('CREATE TRIGGER round_flicker AFTER UPDATE OF flicker_intensity ON lanterns
        BEGIN UPDATE lanterns SET flicker_intensity = ROUND(NEW.flicker_intensity, 2) WHERE id = NEW.id; END');
    $saveFlicker = function (float $value) use ($pdo, $fields, $autosaveFields): callable {
        return function (array $current) use ($pdo, $fields, $autosaveFields, $value): array {
            $values = ['flicker_intensity' => $value];
            $changes = settings_changes($current, $values, $fields);
            persist_autosaved_settings($pdo, (int)$current['id'], $values, $autosaveFields);
            return ['changes' => $changes];
        };
    };
    save_logged_settings($pdo, 1, $saveFlicker(2.556), $fields, $logDirectory);
    save_logged_settings($pdo, 1, $saveFlicker(2.561), $fields, $logDirectory);
    $lines = file($paths[0], FILE_IGNORE_NEW_LINES);
    assert_same(4, count($lines), 'Database-rounded no-op is not logged');
    $roundedEntry = json_decode($lines[3], true, 512, JSON_THROW_ON_ERROR);
    assert_same(2.56, (float)$roundedEntry['new_value'], 'Log records the value stored by the database');

    $testLantern = ['owner_username' => "Owner\nName", 'mac_address' => 'AABBCCDDEEFF'];
    $testChanges = [['setting' => 'Address', 'old_value' => 'Old', 'new_value' => "New\nPlace"]];
    $dstDirectory = $logDirectory . '/dst';
    mkdir($dstDirectory, 0700);
    append_settings_log($dstDirectory, $testLantern, $testChanges, new DateTimeImmutable('2026-03-08T06:59:59Z'));
    append_settings_log($dstDirectory, $testLantern, $testChanges, new DateTimeImmutable('2026-03-08T07:00:00Z'));
    $dstPath = $dstDirectory . '/settings-2026-03-08.jsonl';
    $dstLines = file($dstPath, FILE_IGNORE_NEW_LINES);
    assert_same(2, count($dstLines), 'Newlines in values do not create extra entries');
    assert_same('2026-03-08T01:59:59-05:00', json_decode($dstLines[0], true)['timestamp'], 'Eastern time before DST');
    assert_same('2026-03-08T03:00:00-04:00', json_decode($dstLines[1], true)['timestamp'], 'Eastern time after DST');
    try {
        append_settings_log($dstDirectory, $testLantern, $testChanges, new DateTimeImmutable('2026-03-08T07:00:01Z'), function (): void {
            throw new RuntimeException('commit failed');
        });
        throw new RuntimeException('Commit failure must be reported.');
    } catch (RuntimeException $error) {
        assert_same('commit failed', $error->getMessage(), 'Commit failure reported');
    }
    assert_same($dstLines, file($dstPath, FILE_IGNORE_NEW_LINES), 'Failed commit removes only the new entry');
} finally {
    if (isset($dstPath) && file_exists($dstPath)) unlink($dstPath);
    if (isset($dstDirectory) && is_dir($dstDirectory)) rmdir($dstDirectory);
    if (is_dir($logDirectory)) {
        foreach (glob($logDirectory . '/*.jsonl') as $path) unlink($path);
        rmdir($logDirectory);
    }
}

$nonAdmin = validate_lantern_settings_submission($post, $fields, $lantern, false);
assert_same($lantern['settings_endpoint'], $nonAdmin['setting_values']['settings_endpoint'], 'Non-admin endpoint protection');

$invalid = $post;
$invalid['address'] = '   ';
$invalid['lantern_brightness'] = '101';
$invalid['settings_endpoint'] = 'ftp://example.test/file';
$result = validate_lantern_settings_submission($invalid, $fields, $lantern, true);
assert_same('Address cannot be empty.', $result['field_errors']['Address'], 'Address validation');
assert_same('Lantern Brightness must be between 0 and 100.', $result['field_errors']['Lantern Brightness'], 'Brightness validation');
assert_same('Settings Endpoint must be an HTTPS URL without credentials, query, or fragment.', $result['field_errors']['Settings Endpoint'], 'Endpoint validation');

$invalid['color_temperature'] = '21';
$result = validate_lantern_settings_submission($invalid, $fields, $lantern, true);
assert_same('Color Temperature must be between -20 and 20.', $result['field_errors']['Color Temperature'], 'Color temperature validation');

echo "settings_actions tests passed\n";