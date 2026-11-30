<?php
declare(strict_types=1);

require_once __DIR__ . '/../html/admin_actions.php';

function assert_same($expected, $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

function create_test_database(): PDO {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL UNIQUE,
        email TEXT DEFAULT NULL,
        password_hash TEXT NOT NULL,
        is_admin INTEGER NOT NULL DEFAULT 0
    )');
    $pdo->exec('CREATE TABLE lanterns (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        mac_address TEXT NOT NULL UNIQUE,
        user_id INTEGER NOT NULL,
        address TEXT NOT NULL,
        update_firmware INTEGER NOT NULL DEFAULT 0
    )');
    return $pdo;
}

$pdo = create_test_database();
$invalidFirstAdmin = handle_admin_post($pdo, false, ['admin_username' => '', 'admin_password' => 'short']);
assert_same(1, count($invalidFirstAdmin['errors']), 'Invalid first-admin errors');
assert_same(0, (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'Invalid first admin is not inserted');

$invalidAdminEmail = handle_admin_post($pdo, false, [
    'admin_username' => 'root', 'admin_password' => 'long-secure-password', 'admin_email' => 'invalid',
]);
assert_same(['Enter a valid email address up to 254 characters.'], $invalidAdminEmail['errors'], 'Invalid admin email rejected');
assert_same(0, (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'Invalid admin email is not inserted');

$firstAdmin = handle_admin_post($pdo, false, [
    'admin_username' => 'root', 'admin_password' => 'long-secure-password', 'admin_email' => ' root@example.com ',
]);
assert_same(['id' => 1, 'username' => 'root'], $firstAdmin['created_admin'], 'First-admin session data');
$adminRow = $pdo->query('SELECT * FROM users WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
assert_same(1, (int)$adminRow['is_admin'], 'First account has admin role');
assert_same('root@example.com', $adminRow['email'], 'First-admin email is trimmed and saved');
if (!password_verify('long-secure-password', $adminRow['password_hash'])) {
    throw new RuntimeException('First-admin password was not hashed correctly');
}

$lanternPost = [
    'action' => 'create_lantern',
    'mac_address' => 'aa:bb:cc:dd:ee:ff',
    'address' => 'Test Address',
    'username' => 'owner',
    'password' => 'owner-secure-password',
    'email' => 'owner@example.com',
];
$invalidLanternEmail = handle_admin_post($pdo, true, array_replace($lanternPost, ['email' => 'not-an-email']));
assert_same(['Enter a valid email address up to 254 characters.'], $invalidLanternEmail['errors'], 'Invalid owner email rejected');
assert_same(1, (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'Invalid owner email does not create user');
assert_same(0, (int)$pdo->query('SELECT COUNT(*) FROM lanterns')->fetchColumn(), 'Invalid owner email does not create lantern');

$createdLantern = handle_admin_post($pdo, true, $lanternPost);
assert_same('Lantern account created.', $createdLantern['success'], 'Create-lantern success');
$owner = $pdo->query("SELECT * FROM users WHERE username = 'owner'")->fetch(PDO::FETCH_ASSOC);
assert_same('owner@example.com', $owner['email'], 'Owner email saved');
$lantern = $pdo->query('SELECT * FROM lanterns WHERE user_id = ' . (int)$owner['id'])->fetch(PDO::FETCH_ASSOC);
assert_same('AABBCCDDEEFF', $lantern['mac_address'], 'Normalized lantern MAC');
assert_same('Test Address', $lantern['address'], 'Created lantern address');

$updatePost = [
    'action' => 'update_user',
    'user_id' => (string)$owner['id'],
    'username' => 'owner-renamed',
    'password' => '',
    'email' => 'new@example.com',
];
$invalidUpdate = handle_admin_post($pdo, true, array_replace($updatePost, ['email' => 'bad@']));
assert_same(['Enter a valid email address up to 254 characters.'], $invalidUpdate['errors'], 'Invalid update email rejected');
assert_same('owner@example.com', $pdo->query('SELECT email FROM users WHERE id = ' . (int)$owner['id'])->fetchColumn(), 'Invalid update preserves email');

$updateUser = handle_admin_post($pdo, true, $updatePost);
assert_same(['id' => (int)$owner['id'], 'username' => 'owner-renamed'], $updateUser['updated_user'], 'Updated user session data');
$updatedOwner = $pdo->query('SELECT * FROM users WHERE id = ' . (int)$owner['id'])->fetch(PDO::FETCH_ASSOC);
assert_same('new@example.com', $updatedOwner['email'], 'Updated email saved');
if (!password_verify('owner-secure-password', $updatedOwner['password_hash'])) {
    throw new RuntimeException('Username-only update should preserve the password hash');
}

$clearedEmail = handle_admin_post($pdo, true, array_replace($updatePost, ['email' => ' ', 'password' => 'new-secure-password']));
assert_same([], $clearedEmail['errors'], 'Email can be cleared while replacing password');
$updatedOwner = $pdo->query('SELECT * FROM users WHERE id = ' . (int)$owner['id'])->fetch(PDO::FETCH_ASSOC);
assert_same(null, $updatedOwner['email'], 'Blank email stored as null');
if (!password_verify('new-secure-password', $updatedOwner['password_hash'])) {
    throw new RuntimeException('Password replacement should still work when updating email');
}

$longEmail = str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 61);
$boundaryUpdate = handle_admin_post($pdo, true, array_replace($updatePost, ['email' => $longEmail]));
assert_same([], $boundaryUpdate['errors'], 'A valid 254-character email is accepted');
assert_same($longEmail, $pdo->query('SELECT email FROM users WHERE id = ' . (int)$owner['id'])->fetchColumn(), 'Maximum-length email saved');
$tooLongUpdate = handle_admin_post($pdo, true, array_replace($updatePost, ['email' => $longEmail . 'd']));
assert_same(['Enter a valid email address up to 254 characters.'], $tooLongUpdate['errors'], 'Email over 254 characters rejected');
assert_same($longEmail, $pdo->query('SELECT email FROM users WHERE id = ' . (int)$owner['id'])->fetchColumn(), 'Oversized update preserves email');

$optionalPdo = create_test_database();
$optionalAdmin = handle_admin_post($optionalPdo, false, [
    'admin_username' => 'optional', 'admin_password' => 'long-secure-password',
]);
assert_same([], $optionalAdmin['errors'], 'Email is optional for first administrator');
$optionalOwnerPost = $lanternPost;
unset($optionalOwnerPost['email']);
$optionalOwner = handle_admin_post($optionalPdo, true, $optionalOwnerPost);
assert_same([], $optionalOwner['errors'], 'Email is optional for lantern owner');
assert_same(null, $optionalPdo->query("SELECT email FROM users WHERE username = 'owner'")->fetchColumn(), 'Omitted email stored as null');

$queueUpdate = handle_admin_post($pdo, true, [
    'action' => 'set_firmware_update',
    'lantern_id' => (string)$lantern['id'],
    'update_firmware' => '1',
]);
assert_same('Firmware update queued for next check-in.', $queueUpdate['success'], 'Firmware queue message');
assert_same(1, (int)$pdo->query('SELECT update_firmware FROM lanterns WHERE id = ' . (int)$lantern['id'])->fetchColumn(), 'Firmware flag');

$unknownAction = handle_admin_post($pdo, true, ['action' => 'unknown']);
assert_same(['Unknown administration action.'], $unknownAction['errors'], 'Unknown action error');

echo "admin_actions tests passed\n";