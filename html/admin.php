<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/admin_actions.php';
require_once __DIR__ . '/fast_update.php';

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();
enforce_session_timeout();

$errors = [];
$success = null;
$pdo = null;
$hasUsers = true;
$users = [];
$lanterns = [];
$selectedUser = null;
$showLanternCreation = false;

try {
    $pdo = db();
    $hasUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
    if ($hasUsers && (empty($_SESSION['user_id']) || empty($_SESSION['is_admin']))) {
        redirect_to('index.php');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($hasUsers) {
            verify_csrf();
        }

        $actionResult = handle_admin_post($pdo, $hasUsers, $_POST);
        $errors = array_merge($errors, $actionResult['errors']);
        $success = $actionResult['success'];

        if ($actionResult['created_admin'] !== null) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $actionResult['created_admin']['id'];
            $_SESSION['username'] = $actionResult['created_admin']['username'];
            $_SESSION['is_admin'] = true;
            $_SESSION['last_activity'] = time();
            redirect_to('admin.php');
        }
        if ($actionResult['updated_user'] !== null
            && (int)($_SESSION['user_id'] ?? 0) === $actionResult['updated_user']['id']) {
            $_SESSION['username'] = $actionResult['updated_user']['username'];
        }
    }

    if ($hasUsers) {
        $users = $pdo->query('SELECT id, username, email, is_admin, created_at FROM users ORDER BY is_admin DESC, id')->fetchAll();
        $lanterns = $pdo->query(
            'SELECT lanterns.id, lanterns.mac_address, lanterns.user_id, lanterns.address, lanterns.created_at, lanterns.update_firmware, lanterns.firmware_version, lanterns.last_checkin, lanterns.last_poll_seconds, lanterns.settings_update_interval, lanterns.fast_update_until, lanterns.key_hash, lanterns.key_download_allowed, lanterns.key_revoked, lanterns.keyless_attempt_at, users.username AS owner_username
             FROM lanterns JOIN users ON users.id = lanterns.user_id ORDER BY lanterns.id'
        )->fetchAll();
        $selectedUserId = filter_var($_GET['user'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($selectedUserId !== false) {
            foreach ($users as $user) {
                if ((int)$user['id'] === $selectedUserId) {
                    $selectedUser = $user;
                    break;
                }
            }
            if ($selectedUser === null) $errors[] = 'User not found.';
        }
        $showLanternCreation = ($_GET['create_lantern'] ?? '') === '1';
    }
} catch (Throwable $error) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if ($error instanceof PDOException && $error->getCode() === '23000') {
        $errors[] = 'That username or MAC address is already registered.';
    } else {
        $errors[] = 'The database is unavailable or the setup could not be completed.';
    }
}

$csrf = csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Wind Lantern Administration</title>
<style>
body { font-family: system-ui, sans-serif; max-width: 720px; margin: 3rem auto; padding: 0 1rem; color: #302a24; background: #eee7db; }
body.admin-listing { max-width: 1200px; }
main { background: #fffaf1; padding: 2rem; border: 1px solid #cbbda8; border-radius: 8px; }
label { display: block; margin-top: 1rem; font-weight: 600; }
input { width: 100%; box-sizing: border-box; padding: .7rem; margin-top: .35rem; }
select { width: 100%; box-sizing: border-box; padding: .7rem; margin-top: .35rem; }
button { margin-top: 1.25rem; padding: .7rem 1rem; cursor: pointer; }
.error { color: #8b2020; }.success { color: #176b3a; }
a { color: #155d70; }
table { width: 100%; border-collapse: collapse; margin-top: 1rem; }
th, td { padding: .75rem 0; border-bottom: 1px solid #cbbda8; text-align: left; vertical-align: top; }
.lantern-table-container { overflow-x: auto; }
.lantern-table { min-width: 900px; }
.lantern-table th, .lantern-table td { padding-right: 1rem; }
.lantern-table th:last-child, .lantern-table td:last-child { padding-right: 0; }
.lantern-table td:nth-child(2) { overflow-wrap: anywhere; }
small { color: #645a50; }
.admin-nav { display: flex; justify-content: space-between; align-items: center; gap: 1rem; }
.admin-nav p, .admin-nav button { margin: 0; }
</style>
</head>
<body<?= $hasUsers && !$selectedUser && !$showLanternCreation ? ' class="admin-listing"' : '' ?>>
<main>
<h1>Wind Lantern Administration</h1>
<?php foreach ($errors as $error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endforeach; ?>
<?php if ($success): ?><p class="success"><?= htmlspecialchars($success) ?></p><?php endif; ?>
<?php if (!$hasUsers): ?>
<p>Create the first administrator account. This form is available only while the users table is empty.</p>
<form method="post">
<label for="admin_username">Administrator username</label>
<input id="admin_username" name="admin_username" required autocomplete="username">
<label for="admin_email">Administrator email <small>(optional)</small></label>
<input id="admin_email" name="admin_email" type="email" maxlength="254" autocomplete="email">
<label for="admin_password">Administrator password</label>
<input id="admin_password" name="admin_password" type="password" required minlength="12" autocomplete="new-password">
<button type="submit">Create administrator</button>
</form>
<?php else: ?>
<div class="admin-nav">
<p><a href="index.php">Back to dashboard</a> | <a href="index.php?logout=1">Log out</a></p>
<button type="button" onclick="window.location.replace(window.location.pathname + window.location.search)">Refresh</button>
</div>
<?php if ($selectedUser): ?>
<p><a href="admin.php">Back to users and lanterns</a></p>
<h2>Edit user</h2>
<form method="post" action="admin.php?user=<?= (int)$selectedUser['id'] ?>">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
<input type="hidden" name="action" value="update_user">
<input type="hidden" name="user_id" value="<?= (int)$selectedUser['id'] ?>">
<label for="username">Username</label>
<input id="username" name="username" value="<?= htmlspecialchars($selectedUser['username']) ?>" maxlength="100" required autocomplete="username">
<label for="email">Email <small>(optional)</small></label>
<input id="email" name="email" type="email" value="<?= htmlspecialchars((string)($selectedUser['email'] ?? '')) ?>" maxlength="254" autocomplete="email">
<label for="password">Replacement password <small>(leave blank to keep current password)</small></label>
<input id="password" name="password" type="password" minlength="12" autocomplete="new-password">
<button type="submit">Update user</button>
</form>
<?php elseif ($showLanternCreation): ?>
<p><a href="admin.php">Back to users and lanterns</a></p>
<h2>Add a wind lantern</h2>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
<input type="hidden" name="action" value="create_lantern">
<label for="mac_address">Lantern MAC address</label>
<input id="mac_address" name="mac_address" placeholder="590E72AC9387" required>
<label for="address">Initial location address</label>
<input id="address" name="address" maxlength="1024" required>
<label for="username">Owner username</label>
<input id="username" name="username" required autocomplete="username">
<label for="email">Owner email <small>(optional)</small></label>
<input id="email" name="email" type="email" maxlength="254" autocomplete="email">
<label for="password">Owner password</label>
<input id="password" name="password" type="password" minlength="12" required autocomplete="new-password">
<button type="submit">Create lantern account</button>
</form>
<?php else: ?>
<p><a href="admin.php?create_lantern=1">Add a wind lantern</a></p>
<h2>Lanterns</h2>
<?php if (!$lanterns): ?>
<p>No lanterns found.</p>
<?php else: ?>
<div class="lantern-table-container" role="region" aria-label="Lanterns" tabindex="0">
<table class="lantern-table">
<thead><tr><th>MAC address</th><th>Owner</th><th>Firmware</th><th>Firmware update</th><th>Key enrollment</th><th>Next check-in</th></tr></thead>
<tbody>
<?php foreach ($lanterns as $lantern): ?>
<tr>
<td><a href="index.php?lantern=<?= (int)$lantern['id'] ?>"><?= htmlspecialchars($lantern['mac_address']) ?></a></td>
<td><?= htmlspecialchars($lantern['owner_username']) ?></td>
<td><?= htmlspecialchars((string)($lantern['firmware_version'] ?? 'unknown')) ?></td>
<td>
<form method="post" action="admin.php">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
<input type="hidden" name="action" value="set_firmware_update">
<input type="hidden" name="lantern_id" value="<?= (int)$lantern['id'] ?>">
<input type="hidden" name="update_firmware" value="<?= $lantern['update_firmware'] ? '0' : '1' ?>">
<button type="submit" style="margin-top:0"><?= $lantern['update_firmware'] ? 'Pending - cancel' : 'Queue update' ?></button>
</form>
</td>
<td>
<form method="post" action="admin.php" onsubmit="return confirm('Revoke the current key and enable replacement enrollment?');">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
<input type="hidden" name="action" value="reset_enrollment">
<input type="hidden" name="lantern_id" value="<?= (int)$lantern['id'] ?>">
<button type="submit" style="margin-top:0">Reset enrollment</button>
</form>
<?= $lantern['key_revoked'] ? 'Replacement enabled' : ($lantern['key_hash'] !== null ? 'Enrolled' : 'Awaiting key') ?>
<?php if ($lantern['keyless_attempt_at'] !== null): ?>
<p class="error">Possible key problem: a request with a missing or incorrect key was denied. Verify the lantern before resetting enrollment.</p>
<?php endif; ?>
</td>
<?php $now = time(); $prediction = lantern_checkin_prediction($lantern, $now); ?>
<td data-lantern-checkin="<?= (int)$lantern['id'] ?>">
<?php if (fast_update_active($lantern, $now)): ?>
Fast update mode ending <span data-checkin-timestamp="<?= (int)$lantern['fast_update_until'] ?>"><?= htmlspecialchars(date('M j, Y g:i A', (int)$lantern['fast_update_until'])) ?></span>
<?php elseif ($prediction['kind'] === 'expected' || $prediction['kind'] === 'possible'): ?>
<?= $prediction['kind'] === 'possible' ? 'Possibly around ' : 'Expected ' ?><span data-checkin-timestamp="<?= $prediction['time'] ?>"><?= htmlspecialchars(date('M j, Y g:i A', $prediction['time'])) ?></span><?= $prediction['kind'] === 'possible' ? ' (if using the regular interval)' : '' ?>
<?php elseif ($prediction['kind'] === 'unknown'): ?>
Not yet checked in
<?php else: ?>
Time uncertain
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>

<h2>Users</h2>
<?php if (!$users): ?>
<p>No users found.</p>
<?php else: ?>
<table>
<thead><tr><th>User</th><th>Email</th><th>Role</th><th>Created</th></tr></thead>
<tbody>
<?php foreach ($users as $user): ?>
<tr>
<td><a href="admin.php?user=<?= (int)$user['id'] ?>"><?= htmlspecialchars($user['username']) ?></a></td>
<td><?= htmlspecialchars((string)($user['email'] ?? '')) ?></td>
<td><?= $user['is_admin'] ? 'Superuser' : 'Lantern owner' ?></td>
<td><?= htmlspecialchars($user['created_at']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
</main>
<script>
const formatCheckinTime = (seconds) => new Date(seconds * 1000).toLocaleString(undefined, {
    year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
});
document.querySelectorAll('[data-checkin-timestamp]').forEach((el) => {
    const unixSeconds = Number(el.dataset.checkinTimestamp);
    if (!Number.isFinite(unixSeconds)) return;
    el.textContent = formatCheckinTime(unixSeconds);
});
document.querySelectorAll('[data-lantern-checkin]').forEach((cell) => {
    let refreshing = false;
    const refreshCheckin = async () => {
        if (document.hidden || refreshing) return;
        refreshing = true;
        try {
            const response = await fetch(`lantern_status.php?lantern=${encodeURIComponent(cell.dataset.lanternCheckin)}`, {cache: 'no-store'});
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const status = await response.json();
            if (status.fast_update_until > status.now) {
                cell.textContent = `Fast update mode ending ${formatCheckinTime(status.fast_update_until)}`;
            } else if (status.prediction.kind === 'expected' || status.prediction.kind === 'possible') {
                const possible = status.prediction.kind === 'possible';
                cell.textContent = `${possible ? 'Possibly around ' : 'Expected '}${formatCheckinTime(status.prediction.time)}${possible ? ' (if using the regular interval)' : ''}`;
            } else {
                cell.textContent = status.prediction.kind === 'unknown' ? 'Not yet checked in' : 'Time uncertain';
            }
        } catch (error) {
            cell.textContent = 'Status unavailable';
            console.error('Unable to refresh lantern check-in:', error);
        } finally {
            refreshing = false;
        }
    };
    setInterval(refreshCheckin, 5000);
});
</script>
</body>
</html>
