<?php
declare(strict_types=1);

require_once __DIR__ . '/../html/settings_schema.php';
require_once __DIR__ . '/../html/settings_actions.php';

function assert_same($expected, $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

$email = settings_update_email(
    ['owner_username' => 'lantern-owner', 'mac_address' => 'AABBCCDDEEFF'],
    ['Brightness: 10 -> 20', 'Address: Old -> New']
);
assert_same('Wind Lantern Settigns Update - lantern-owner', $email['subject'], 'Settings email subject identifies owner');
assert_same("Owner: lantern-owner\nLantern: AABBCCDDEEFF\nBrightness: 10 -> 20\nAddress: Old -> New", $email['body'], 'Settings email body identifies owner before lantern');
$email = settings_update_email(['owner_username' => "owner\r\nname", 'mac_address' => 'AABBCCDDEEFF'], ['Change']);
assert_same('Wind Lantern Settigns Update - owner  name', $email['subject'], 'Owner cannot introduce email headers');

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
$pdo->exec('CREATE TABLE lanterns (
    id INTEGER PRIMARY KEY,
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
    settings_revision INTEGER NOT NULL DEFAULT 1
)');
$pdo->exec("INSERT INTO lanterns VALUES (1, 'AABBCCDDEEFF', 'Old Place', 'https://example.test/checkin.php', 15, 75, 25, 21, 7, -3, 1.5, 1)");
$storedLantern = $pdo->query('SELECT * FROM lanterns WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$persisted = persist_lantern_settings($pdo, $storedLantern, $admin['address'], $admin['setting_values'], $fields);
assert_same($admin['address'], $persisted['lantern']['address'], 'Persisted address');
assert_same(500, $persisted['lantern']['settings_update_interval'], 'Persisted server interval');
assert_same(3, count($persisted['changes']), 'Changed-field summary');
assert_same(2, $persisted['lantern']['settings_revision'], 'Changed settings increment revision');
$unchanged = persist_lantern_settings($pdo, $persisted['lantern'], $admin['address'], $admin['setting_values'], $fields);
assert_same([], $unchanged['changes'], 'Unchanged-field summary');
assert_same(2, $unchanged['lantern']['settings_revision'], 'Unchanged settings retain revision');

$autosaveFields = ['lantern_brightness', 'night_brightness', 'settings_update_interval', 'color_temperature', 'flicker_intensity', 'night_start', 'night_end'];
$partial = validate_autosave_submission([
    'lantern_brightness' => '42',
    'flicker_intensity' => '2.5',
    'night_start' => '20',
    'night_end' => '9',
], $fields, $autosaveFields);
assert_same([], $partial['errors'], 'Valid partial settings');
persist_autosaved_settings($pdo, 1, $partial['values'], $autosaveFields);
$afterSlider = $pdo->query('SELECT * FROM lanterns WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
assert_same(42, (int)$afterSlider['lantern_brightness'], 'Brightness value saved');
assert_same(2.5, (float)$afterSlider['flicker_intensity'], 'Flicker value saved');
assert_same(20, (int)$afterSlider['night_start'], 'Night start saved');
assert_same(9, (int)$afterSlider['night_end'], 'Night end saved');
assert_same($admin['address'], $afterSlider['address'], 'Partial save preserves address');
assert_same('https://example.test/new.php', $afterSlider['settings_endpoint'], 'Partial save preserves endpoint');
assert_same(3, (int)$afterSlider['settings_revision'], 'Partial save increments revision');
persist_autosaved_settings($pdo, 1, $partial['values'], $autosaveFields);
assert_same(3, (int)$pdo->query('SELECT settings_revision FROM lanterns WHERE id = 1')->fetchColumn(), 'Unchanged partial save retains revision');
assert_same([], validate_autosave_submission(['settings_update_interval' => '5'], $fields, $autosaveFields)['errors'], 'Minimum UI interval accepted');
assert_same([], validate_autosave_submission(['settings_update_interval' => '180'], $fields, $autosaveFields)['errors'], 'Maximum UI interval accepted');
assert_same(true, (bool)validate_autosave_submission(['settings_update_interval' => '181'], $fields, $autosaveFields)['errors'], 'Invalid UI interval rejected');
assert_same([], validate_autosave_submission(['night_start' => '23'], $fields, $autosaveFields)['errors'], 'Night start range accepted');
assert_same(true, (bool)validate_autosave_submission(['night_start' => '24'], $fields, $autosaveFields)['errors'], 'Invalid night start rejected');
assert_same(true, (bool)validate_autosave_submission(['settings_endpoint' => 'https://other.test'], $fields, $autosaveFields)['errors'], 'Sensitive field cannot be autosaved');
assert_same(true, (bool)validate_autosave_submission(['lantern_brightness' => ['42']], $fields, $autosaveFields)['errors'], 'Array setting value rejected');
assert_same(true, (bool)validate_autosave_submission([], $fields, $autosaveFields)['errors'], 'Empty settings update rejected');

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