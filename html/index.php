<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings_schema.php';
require_once __DIR__ . '/settings_actions.php';
require_once __DIR__ . '/wind_data.php';
require_once __DIR__ . '/fast_update.php';

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();
enforce_session_timeout();

$errors = [];
$successMessage = null;
$currentUser = null;
$lantern = null;
$lanterns = [];
$fieldErrors = [];

$settingsFields = lantern_settings_schema();

$sliderFields = ['lantern_brightness', 'night_brightness', 'settings_update_interval', 'color_temperature', 'flicker_intensity'];
$autosaveFields = array_merge($sliderFields, ['night_start', 'night_end']);

if (($_POST['action'] ?? '') === 'autosave_settings' && empty($_SESSION['user_id'])) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Your session has expired. Please sign in again.']);
    exit;
}

$data = [];
foreach ($settingsFields as $key => $field) {
    $data[$key] = $field['default'];
}

$settingsColumns = 'id, mac_address, address, settings_endpoint, settings_update_interval, lantern_brightness, night_brightness, night_start, night_end, color_temperature, flicker_intensity, last_checkin, firmware_version, fast_update_until, settings_revision, reported_revision, reported_status, last_poll_seconds';

try {
    $pdo = db();

    if (isset($_GET['logout'])) {
        $_SESSION = [];
        session_destroy();
        redirect_to('index.php');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_SESSION['user_id'])) {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $statement = $pdo->prepare('SELECT id, username, password_hash, is_admin FROM users WHERE username = :username');
        $statement->execute(['username' => $username]);
        $user = $statement->fetch();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            $errors[] = 'Username or password is incorrect.';
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['is_admin'] = (bool)$user['is_admin'];
            $_SESSION['last_activity'] = time();
            redirect_to('index.php');
        }
    }

    if (!empty($_SESSION['user_id'])) {
        $currentUser = require_login();
        if ($currentUser['is_admin']) {
            $statement = $pdo->query("SELECT lanterns.*, users.username AS owner_username FROM lanterns JOIN users ON users.id = lanterns.user_id ORDER BY lanterns.id");
        } else {
            $statement = $pdo->prepare("SELECT $settingsColumns, (SELECT username FROM users WHERE id = lanterns.user_id) AS owner_username FROM lanterns WHERE user_id = :user_id ORDER BY id");
            $statement->execute(['user_id' => $currentUser['id']]);
        }
        $lanterns = $statement->fetchAll();
        $selectedId = (int)($_GET['lantern'] ?? ($lanterns[0]['id'] ?? 0));
        foreach ($lanterns as $candidate) {
            if ((int)$candidate['id'] === $selectedId) {
                $lantern = $candidate;
                break;
            }
        }
        if (!$lantern && $lanterns) {
            $lantern = $lanterns[0];
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verify_csrf();
            if (($_POST['action'] ?? '') === 'change_password') {
                $currentPassword = (string)($_POST['current_password'] ?? '');
                $newPassword = (string)($_POST['new_password'] ?? '');
                $confirmPassword = (string)($_POST['confirm_password'] ?? '');

                if ($newPassword === '' || strlen($newPassword) < 12) {
                    $errors[] = 'The new password must be at least 12 characters.';
                }
                if ($newPassword !== $confirmPassword) {
                    $errors[] = 'The new password and confirmation do not match.';
                }

                if (!$errors) {
                    $statement = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
                    $statement->execute(['id' => $currentUser['id']]);
                    $account = $statement->fetch();
                    if (!$account || !password_verify($currentPassword, (string)$account['password_hash'])) {
                        $errors[] = 'The current password is incorrect.';
                    } else {
                        $statement = $pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
                        $statement->execute([
                            'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                            'id' => $currentUser['id'],
                        ]);
                        session_regenerate_id(true);
                        $successMessage = 'Password changed successfully.';
                    }
                }
            } elseif (!$lantern || (int)($_POST['lantern_id'] ?? 0) !== (int)$lantern['id']) {
                $errors[] = 'Lantern not found.';
                if (($_POST['action'] ?? '') === 'autosave_settings') {
                    http_response_code(404);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['error' => 'Lantern not found.']);
                    exit;
                }
            } elseif (($_POST['action'] ?? '') === 'autosave_settings') {
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store, max-age=0');
                $values = $_POST['values'] ?? null;
                if (!is_array($values)) {
                    http_response_code(400);
                    echo json_encode(['error' => 'Invalid settings.']);
                    exit;
                }
                $validation = validate_autosave_submission($values, $settingsFields, $autosaveFields);
                if ($validation['errors']) {
                    http_response_code(422);
                    echo json_encode(['error' => implode(' ', $validation['errors'])]);
                    exit;
                }
                save_logged_settings($pdo, (int)$lantern['id'], function (array $current) use ($pdo, $validation, $autosaveFields, $settingsFields): array {
                    $changes = settings_changes($current, $validation['values'], $settingsFields);
                    persist_autosaved_settings($pdo, (int)$current['id'], $validation['values'], $autosaveFields);
                    return ['changes' => $changes];
                }, $settingsFields, settings_log_directory());
                $statement = $pdo->prepare('SELECT settings_revision, reported_revision, reported_status, last_checkin, last_poll_seconds, settings_update_interval, fast_update_until FROM lanterns WHERE id = :id');
                $statement->execute(['id' => $lantern['id']]);
                $updated = $statement->fetch();
                if (!$updated) throw new RuntimeException('Lantern not found after saving.');
                echo json_encode([
                    'settings_revision' => (int)$updated['settings_revision'],
                    'status' => lantern_update_status($updated, time()),
                ]);
                exit;
            } elseif (($_POST['action'] ?? '') === 'fast_update') {
                $enabled = ($_POST['enabled'] ?? '') === '1';
                $expires = $enabled ? time() + FAST_UPDATE_DURATION_SECONDS : 0;
                $statement = $pdo->prepare('UPDATE lanterns SET fast_update_until = :expires WHERE id = :id');
                $statement->execute(['expires' => $expires, 'id' => $lantern['id']]);
                $lantern['fast_update_until'] = $expires;
                if (($_POST['ajax'] ?? '') === '1') {
                    header('Content-Type: application/json; charset=utf-8');
                    header('Cache-Control: no-store, max-age=0');
                    echo json_encode(['fast_update_until' => $expires, 'now' => time()]);
                    exit;
                }
            } else {
                $validation = validate_lantern_settings_submission(
                    $_POST,
                    $settingsFields,
                    $lantern,
                    $currentUser['is_admin']
                );
                $address = $validation['address'];
                $settingValues = $validation['setting_values'];
                $data = array_merge($data, $validation['data']);
                $fieldErrors = $validation['field_errors'];

                if (!$fieldErrors) {
                    $persisted = save_logged_settings($pdo, (int)$lantern['id'], function (array $current) use ($pdo, $address, $settingValues, $settingsFields, $currentUser): array {
                        if (!$currentUser['is_admin']) $settingValues['settings_endpoint'] = $current['settings_endpoint'];
                        return persist_lantern_settings($pdo, $current, $address, $settingValues, $settingsFields);
                    }, $settingsFields, settings_log_directory());
                    $lantern = $persisted['lantern'];
                    $successMessage = 'Settings updated successfully.';
                } else {
                    $errors = array_values($fieldErrors);
                }
            }
        }
    }
} catch (Throwable $error) {
    error_log('Dashboard request failed: ' . $error->getMessage());
    if (($_POST['ajax'] ?? '') === '1') {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => ($_POST['action'] ?? '') === 'autosave_settings'
            ? ($error instanceof SettingsLogException
                ? 'Unable to write the settings change log. Please contact the administrator.'
                : 'Unable to save settings. Please try again.')
            : 'Unable to update fast mode.']);
        exit;
    }
    $errors[] = $error instanceof SettingsLogException
        ? 'Unable to write the settings change log. Please contact the administrator.'
        : 'Unable to save or load settings. Please try again later.';
}

$csrf_token = csrf_token();

if ($lantern && ($_SERVER['REQUEST_METHOD'] !== 'POST' || in_array(($_POST['action'] ?? ''), ['change_password', 'fast_update'], true))) {
    foreach ($settingsFields as $key => $field) {
        $data[$key] = $lantern[$key];
    }
}

// -----------------------------------------------------------
// ALWAYS SHOW CURRENT WIND CONDITIONS
// -----------------------------------------------------------
$windError = null;
$windResult = null;
$addr = trim($data['address']);
$windData = fetch_wind_data($addr);
$windError = $windData['error'];
$windResult = $windData['result'];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title> Wind Lantern </title>
<meta name="viewport" content="width=device-width, initial-scale=1">

<style>
/* ---- Overall tea house atmosphere ---- */
body {
    margin: 0;
    padding: 0;
    font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
    background:
        radial-gradient(circle at 0% 0%, rgba(255,255,255,0.5), transparent 55%),
        radial-gradient(circle at 100% 100%, rgba(255,255,255,0.35), transparent 55%),
        linear-gradient(180deg, #f4f0e7 0%, #e7e0d2 35%, #dacfb9 100%);
    color: #3d372f;
}

.page {
    min-height: 100vh;
    display: flex;
    align-items: flex-start;
    justify-content: center;
    padding: 32px 16px;
    box-sizing: border-box;
}

/* Main container: wood frame around shōji/paper interior */
.container {
    position: relative;
    max-width: 980px;
    width: 100%;
    background:
        linear-gradient(180deg, #f8f3e9 0%, #f3ecdd 55%, #ede3d0 100%);
    border-radius: 18px;
    border: 8px solid #8a6b45; /* wood frame */
    box-shadow:
        0 14px 40px rgba(0,0,0,0.25),
        inset 0 0 0 1px rgba(255,255,255,0.7);
    padding: 20px 22px 24px;
    box-sizing: border-box;
}

/* Top wood beam */
.container::before {
    content: "";
    position: absolute;
    left: -8px;
    right: -8px;
    top: -16px;
    height: 12px;
    background: linear-gradient(90deg, #7b5e3b, #a37848, #7b5e3b);
    box-shadow: 0 4px 8px rgba(0,0,0,0.25);
}

/* Shoji grid hint */
.shoji-grid {
    position: absolute;
    inset: 14px 14px auto 14px;
    height: 90px;
    pointer-events: none;
    opacity: 0.35;
}
.shoji-grid::before,
.shoji-grid::after {
    content: "";
    position: absolute;
    inset: 0;
    border-radius: 12px;
    border: 1px solid rgba(184,150,105,0.5);
}
.shoji-grid::after {
    background-image:
        linear-gradient(90deg, rgba(185,152,108,0.55) 1px, transparent 1px),
        linear-gradient(180deg, rgba(185,152,108,0.55) 1px, transparent 1px);
    background-size: 72px 52px;
    border-radius: 11px;
}

/* Header */
.header {
    position: relative;
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 6px;
    z-index: 1;
}

.header-title-jp {
    font-size: 1.6rem;
    font-family: "Hiragino Mincho ProN", "Yu Mincho", "MS Mincho", serif;
    font-weight: bold;
    color: #5b432a;
}

.header-title-main {
    font-size: 1.4rem;
    font-weight: bold;
    letter-spacing: 0.14em;
    text-transform: uppercase;
    color: #6c5840;
}

.header-subtitle {
    margin-top: 4px;
    margin-bottom: 48px;
    font-size: 0.9rem;
    color: #756750;
}

/* Layout columns */
.columns {
    display: flex;
    flex-wrap: wrap;
    gap: 22px;
    margin-top: 16px;
    position: relative;
    z-index: 1;
}

.col {
    flex: 1 1 280px;
    min-width: 0;
}

/* Sections: paper panels with very subtle texture */
.section {
    background:
        linear-gradient(135deg, rgba(255,255,255,0.8), rgba(246,239,227,0.9)),
        repeating-linear-gradient(180deg, rgba(255,255,255,0.25) 0px, rgba(255,255,255,0.25) 1px, transparent 2px, transparent 4px);
    border-radius: 14px;
    border: 1px solid rgba(188,164,124,0.6);
    box-shadow:
        0 4px 12px rgba(0,0,0,0.08),
        inset 0 0 0 1px rgba(255,255,255,0.5);
    padding: 14px 14px 16px;
}

/* Thin vertical wooden slats between sections */
.section + .section {
    border-left: 3px solid rgba(149,117,78,0.2);
}

/* Section titles */
.section-title {
    font-size: 1.0rem;
    margin: 0 0 6px 0;
    color: #5a4631;
    letter-spacing: 0.06em;
    text-transform: uppercase;
}

.login-form {
    display: flex;
    flex-direction: column;
    align-items: stretch;
}

.login-form label {
    margin: 8px 0 4px;
    font-weight: 600;
    color: #5a4631;
}

.login-form input {
    width: 50%;
    box-sizing: border-box;
    padding: 8px 10px;
    border: 1px solid rgba(176,150,110,0.7);
    border-radius: 8px;
    background: #fff;
    color: #4b3f33;
    font-size: 0.95rem;
}

.section-caption {
    font-size: 0.84rem;
    color: #857664;
    margin-bottom: 8px;
}

.account-controls {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    align-items: center;
    gap: 4px 10px;
    margin-bottom: 8px;
    position: relative;
    text-align: right;
    z-index: 2;
}

.account-controls details {
    position: relative;
}

.account-controls summary {
    cursor: pointer;
    list-style: none;
    text-decoration: underline;
    text-underline-offset: 2px;
}

.account-controls summary::-webkit-details-marker {
    display: none;
}

.password-change-form {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    position: absolute;
    top: calc(100% + 8px);
    right: 0;
    width: min(320px, calc(100vw - 48px));
    padding: 14px;
    box-sizing: border-box;
    background: #f8f3e9;
    border: 1px solid rgba(188,164,124,0.6);
    border-radius: 8px;
    box-shadow: 0 4px 12px rgba(0,0,0,0.16);
    text-align: left;
    z-index: 3;
}

.password-change-form label {
    display: block;
    margin: 8px 0 4px;
    color: #5a4631;
    font-size: 0.84rem;
    font-weight: 600;
}

.password-change-form input[type="password"] {
    width: 100%;
    box-sizing: border-box;
    padding: 8px 10px;
    border: 1px solid rgba(176,150,110,0.7);
    border-radius: 8px;
    background: #fff;
    color: #4b3f33;
    font-size: 0.95rem;
}

/* Address textarea */
.settings-form textarea {
    width: 100%;
    min-height: 120px;
    padding: 9px 10px;
    box-sizing: border-box;
    background:
        radial-gradient(circle at 0% 0%, rgba(255,255,255,0.8), rgba(250,243,232,0.9)),
        repeating-linear-gradient(180deg, rgba(220,205,180,0.25) 0px, rgba(220,205,180,0.25) 1px, transparent 2px, transparent 4px);
    color: #4b3f33;
    border-radius: 10px;
    border: 1px solid rgba(90,70,49,0.75);
    outline: none;
    resize: vertical;
    font-size: 0.95rem;
    line-height: 1.4;
}
.settings-form textarea:focus {
    border-color: #7aa25f;
    box-shadow:
        0 0 0 1px rgba(112,149,83,0.4),
        0 0 0 4px rgba(170,200,145,0.3);
}

/* Settings form fields */
.settings-form label {
    display: block;
    margin-top: 12px;
    font-weight: 600;
    color: #5a4631;
    font-size: 0.9rem;
}
.settings-form .field-hint {
    font-size: 0.78rem;
    color: #8b7a67;
    margin: 2px 0 6px;
}
.settings-form .address-default-note {
    margin: 0 auto 0 0;
    color: #857664;
    font-size: 0.76rem;
    font-weight: 500;
    letter-spacing: 0;
    text-transform: none;
    text-align: left;
}
.settings-form .field-error {
    font-size: 0.82rem;
    color: #8b2020;
    margin: 2px 0 8px;
}
.settings-form input[type="number"],
.settings-form input[type="url"],
.settings-form select {
    width: 100%;
    box-sizing: border-box;
    padding: 8px 10px;
    border-radius: 10px;
    border: 1px solid rgba(176,150,110,0.7);
    background:
        radial-gradient(circle at 0% 0%, rgba(255,255,255,0.8), rgba(250,243,232,0.9));
    color: #4b3f33;
    font-size: 0.95rem;
}
.settings-form .night-hours-controls {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}
.settings-form .night-hours-controls select {
    width: 100%;
}
.settings-form .range-controls {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 5.5rem;
    align-items: center;
    gap: 12px;
}
.settings-form .temperature-control {
    display: grid;
    gap: 4px;
}
.settings-form .temperature-labels {
    display: flex;
    justify-content: space-between;
    position: relative;
    color: #8b7a67;
    font-size: 0.78rem;
}
.settings-form .temperature-labels span:nth-child(2) {
    position: absolute;
    left: 50%;
    transform: translateX(-50%);
}
.settings-form .flicker-control {
    display: grid;
    gap: 4px;
}
.settings-form .flicker-labels {
    display: flex;
    justify-content: space-between;
    position: relative;
    color: #8b7a67;
    font-size: 0.78rem;
}
.settings-form .flicker-labels span:nth-child(2) {
    position: absolute;
    left: 50%;
    transform: translateX(-50%);
}
.settings-form input[type="range"] {
    -webkit-appearance: none;
    appearance: none;
    display: block;
    width: 100%;
    height: 32px;
    margin: 0;
    background: transparent;
}
.settings-form .default-range {
    position: relative;
    min-width: 0;
}
.settings-form .default-range-markers {
    position: absolute;
    inset: 0 10px;
    pointer-events: none;
}
.settings-form .default-range-marker {
    position: absolute;
    z-index: 1;
    top: 50%;
    width: 3px;
    height: 14px;
    border-radius: 2px;
    background: #5a4631;
    box-shadow: 0 0 0 1px #f8f3e9;
    transform: translate(-50%, -50%);
    pointer-events: none;
}
.settings-form .default-range-marker-inline {
    position: relative;
    top: auto;
    display: inline-block;
    margin-left: 4px;
    vertical-align: middle;
    transform: none;
}
.settings-form input[type="range"]::-webkit-slider-runnable-track {
    height: 6px;
    border-radius: 999px;
    background: #d8cdb9;
}
.settings-form input[type="range"]::-webkit-slider-thumb {
    -webkit-appearance: none;
    box-sizing: border-box;
    width: 20px;
    height: 20px;
    margin-top: -7px;
    border: 2px solid #6e8a47;
    border-radius: 50%;
    background: #f8f3e9;
    box-shadow: 0 1px 3px rgba(0,0,0,0.2);
}
.settings-form input[type="range"]::-moz-range-track {
    height: 6px;
    border-radius: 999px;
    background: #d8cdb9;
}
.settings-form input[type="range"]::-moz-range-thumb {
    box-sizing: border-box;
    width: 20px;
    height: 20px;
    border: 2px solid #6e8a47;
    border-radius: 50%;
    background: #f8f3e9;
    box-shadow: 0 1px 3px rgba(0,0,0,0.2);
}
.settings-form input[type="range"]:focus-visible::-webkit-slider-thumb {
    box-shadow: 0 0 0 3px rgba(170,200,145,0.55), 0 1px 3px rgba(0,0,0,0.2);
}
.settings-form input[type="range"]:focus-visible::-moz-range-thumb {
    box-shadow: 0 0 0 3px rgba(170,200,145,0.55), 0 1px 3px rgba(0,0,0,0.2);
}
.settings-form .range-controls input[type="number"] {
    width: 100%;
}
.settings-form input[type="number"]:focus,
.settings-form input[type="url"]:focus,
.settings-form select:focus {
    outline: none;
    border-color: #7aa25f;
    box-shadow:
        0 0 0 1px rgba(112,149,83,0.4),
        0 0 0 4px rgba(170,200,145,0.3);
}

/* Buttons */
.slider-save-indicator {
    position: fixed;
    top: 50%;
    left: 50%;
    z-index: 1000;
    display: grid;
    place-items: center;
    width: 80px;
    height: 80px;
    border-radius: 12px;
    background: rgba(255, 255, 255, 0.9);
    box-shadow: 0 2px 12px rgba(0, 0, 0, 0.18);
    transform: translate(-50%, -50%);
    pointer-events: none;
}
.slider-save-indicator[hidden] {
    display: none;
}
.slider-save-indicator svg {
    width: 58px;
    height: 58px;
    animation: slider-save-spin 1s steps(12) infinite;
}
@keyframes slider-save-spin {
    to { transform: rotate(360deg); }
}
@media (prefers-reduced-motion: reduce) {
    .slider-save-indicator svg {
        animation: none;
    }
}

.btn-row {
    margin-top: 10px;
}

.settings-form .btn-row {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 16px;
}

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 7px 16px;
    border-radius: 999px;
    border: 1px solid transparent;
    cursor: pointer;
    font-weight: 600;
    font-size: 0.88rem;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    transition: all 0.16s ease-out;
    text-decoration: none;
    white-space: nowrap;
}

/* Update = matcha green, like tea in a ceramic bowl */
.btn-update {
    color: #233017;
    background: linear-gradient(135deg, #c8de9b, #95b76a);
    border-color: #6e8a47;
    box-shadow:
        0 4px 10px rgba(138,168,98,0.45),
        0 1px 0 rgba(255,255,255,0.7) inset;
}
.btn-update:hover {
    transform: translateY(-1px);
    box-shadow:
        0 6px 14px rgba(138,168,98,0.6),
        0 1px 0 rgba(255,255,255,0.7) inset;
}
.btn-default-settings {
    display: block;
    margin-left: 0;
    padding: 5px 0;
    border: 0;
    border-radius: 0;
    color: #857664;
    background: transparent;
    box-shadow: none;
    font-size: 0.76rem;
    font-weight: 500;
    letter-spacing: 0;
    text-transform: none;
}
.btn-default-settings:hover {
    color: #5a4631;
    text-decoration: underline;
}

/* Refresh = cool stream water */
.btn-refresh {
    color: #294248;
    background: linear-gradient(135deg, #bcdfe2, #88b6c0);
    border-color: #6c9daa;
    box-shadow:
        0 4px 10px rgba(131,170,185,0.45),
        0 1px 0 rgba(255,255,255,0.7) inset;
}
.btn-refresh:hover {
    transform: translateY(-1px);
    box-shadow:
        0 6px 14px rgba(131,170,185,0.6),
        0 1px 0 rgba(255,255,255,0.7) inset;
}

/* Messages */
.msg {
    border-radius: 10px;
    padding: 9px 11px;
    font-size: 0.9rem;
    margin-bottom: 10px;
}
.msg.err {
    background: #fbe5df;
    border: 1px solid #d68a70;
    color: #7b3b2b;
}
.msg.ok {
    background: #e6f4dd;
    border: 1px solid #90b77a;
    color: #355027;
}

/* Wind section details */
.wind-section {
    position: relative;
}

/* A faint vertical division like tatami seams */
.wind-section::before {
    content: "";
    position: absolute;
    inset: 12px 50% 12px auto;
    width: 1px;
    background: linear-gradient(180deg, rgba(150,133,105,0.35), transparent 40%, transparent 60%, rgba(150,133,105,0.35));
    opacity: 0.5;
    pointer-events: none;
}

/* Data rows */
.label {
    display: inline-block;
    width: 130px;
    font-weight: 600;
    color: #5a4631;
    font-size: 0.9rem;
}
.value {
    font-size: 0.9rem;
    color: #4a4337;
}
.wind-unit {
    appearance: none;
    border: 0;
    padding: 0;
    background: transparent;
    color: #3e697d;
    font: inherit;
    text-decoration: underline;
    cursor: pointer;
    width: 4.5em;
}
.wind-unit:focus-visible {
    outline: 2px solid #3e697d;
    outline-offset: 2px;
}
.row {
    margin: 4px 0;
}

/* Map container = small wooden frame window */
.map-container {
    margin-top: 12px;
    border-radius: 10px;
    overflow: hidden;
    border: 3px solid #a77b4b;
    box-shadow:
        0 2px 8px rgba(0,0,0,0.2),
        0 0 0 1px rgba(255,255,255,0.65) inset;
}
.map-footer {
    font-size: 0.8rem;
    text-align: right;
    margin-top: 6px;
    color: #84735e;
}
.map-footer a {
    color: #567f92;
    text-decoration: none;
}
.map-footer a:hover {
    text-decoration: underline;
}

/* Small note text */
.wind-note {
    font-size: 0.8rem;
    color: #8b7a67;
    margin-top: 4px;
}

/* Last check-in timestamp, styled like settings field hints */
.checkin-note {
    font-size: 0.78rem;
    color: #8b7a67;
    text-align: right;
    margin-top: 16px;
    position: relative;
    z-index: 1;
}

.checkin-note + .checkin-note {
    margin-top: 4px;
}

/* Responsive tweaks */
@media (max-width: 720px) {
    .login-form input {
        width: 100%;
    }
    .container {
        padding: 16px 14px 18px;
        border-width: 6px;
    }
    .columns {
        gap: 16px;
    }
    .wind-section::before {
        display: none;
    }
    /* --- Tatami stripes at bottom of page --- */
	.tatami-stripes {
		position: fixed;
		left: 0;
		right: 0;
		bottom: 0;
		height: 110px;
		background:
			/* woven texture */
			repeating-linear-gradient(
				45deg,
				rgba(205, 188, 150, 0.45) 0px,
				rgba(205, 188, 150, 0.45) 3px,
				rgba(222, 206, 173, 0.55) 3px,
				rgba(222, 206, 173, 0.55) 6px
			),
			repeating-linear-gradient(
				-45deg,
				rgba(205, 188, 150, 0.28) 0px,
				rgba(205, 188, 150, 0.28) 3px,
				rgba(222, 206, 173, 0.35) 3px,
				rgba(222, 206, 173, 0.35) 6px
			),
			linear-gradient(
				180deg,
				#d8cba6 0%,
				#d3c29b 40%,
				#cab890 100%
			);
		border-top: 3px solid #a48b59;
		box-shadow:
			0 -2px 6px rgba(0,0,0,0.2),
			inset 0 2px 6px rgba(255,255,255,0.45);
		pointer-events: none;
		z-index: 0;
	}
	
	/* Lift the main content slightly above the tatami */
	.page {
		position: relative;
		z-index: 1;
	}
}
</style>
</head>
<body>
<div class="page">
    <div class="container">
        <div class="shoji-grid" aria-hidden="true"></div>

        <header class="header">
            <!-- <div class="header-title-jp">風灯</div> -->
            <div class="header-title-main">Wind Lantern</div>
        </header>
        <div class="header-subtitle">
            Connect with places that matter to you.
        </div>

        <?php if (!$currentUser): ?>
            <?php if ($errors): ?>
                <div class="msg err">
                    <strong>There was a problem:</strong>
                    <ul>
                        <?php foreach ($errors as $e): ?>
                            <li><?= htmlspecialchars($e) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <section class="section">
                <h2 class="section-title">Wind Lantern Login</h2>
                <form method="post" class="login-form">
                    <label for="username">Username</label>
                    <input id="username" name="username" type="text" autocomplete="username" required>
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                    <div class="btn-row">
                        <button class="btn btn-update" type="submit">Log In</button>
                    </div>
                </form>
                <p><a href="mailto:rob@faludi.com?subject=Wind%20Lantern%20forgot%20password">Forgot Password?</a></p>
            </section>
        <?php else: ?>
        <?php if ($errors): ?>
            <div class="msg err">
                <strong>There was a problem:</strong>
                <ul>
                    <?php foreach ($errors as $e): ?>
                        <li><?= htmlspecialchars($e) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($successMessage): ?>
            <div class="msg ok">
                <?= htmlspecialchars($successMessage) ?>
            </div>
        <?php endif; ?>

        <div class="account-controls section-caption">
            Signed in as <?= htmlspecialchars($currentUser['username']) ?>.
            <a href="index.php?logout=1">Log out</a>
            <?php if ($currentUser['is_admin']): ?>
                <span aria-hidden="true">|</span>
                <a href="admin.php">Admin setup</a>
            <?php endif; ?>
            <span aria-hidden="true">|</span>
            <details>
                <summary>Change Password</summary>
                <form method="post" class="password-change-form">
                    <input type="hidden" name="action" value="change_password">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <label for="current_password">Current password</label>
                    <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
                    <label for="new_password">New password</label>
                    <input id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="12" required>
                    <label for="confirm_password">Confirm new password</label>
                    <input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="12" required>
                    <div class="btn-row">
                        <button class="btn btn-update" type="submit">Change Password</button>
                    </div>
                </form>
            </details>
            <span aria-hidden="true">|</span>
            <a href="../docs/Wind%20Lantern%20User%20Guide.pdf">User Guide</a>
        </div>

        <?php if (count($lanterns) > 1): ?>
            <form method="get" class="section-caption">
                <label for="lantern">Lantern</label>
                <select id="lantern" name="lantern" onchange="this.form.submit()">
                    <?php foreach ($lanterns as $option): ?>
                        <option value="<?= (int)$option['id'] ?>" <?= $lantern && (int)$lantern['id'] === (int)$option['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($option['mac_address'] . ($currentUser['is_admin'] ? ' - ' . $option['owner_username'] : '')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        <?php endif; ?>

        <div class="columns">
            <!-- LEFT: Lantern settings -->
            <div class="col">
                <section class="section">
                    <h2 class="section-title">Lantern Settings</h2>
                    <div class="section-caption">
                        Wind Lanterns update their settings at regular intervals.
                    </div>
                    <?php if ($lantern): ?>
                    <?php $prediction = lantern_checkin_prediction($lantern, time()); ?>
                    <form method="post" id="fast-update-form" class="fast-update-form"
                        data-fast-until="<?= (int)$lantern['fast_update_until'] ?>"
                        data-prediction-kind="<?= htmlspecialchars($prediction['kind']) ?>"
                        data-prediction-time="<?= (int)($prediction['time'] ?? 0) ?>"
                        data-server-now="<?= time() ?>"
                        data-duration="<?= FAST_UPDATE_DURATION_SECONDS ?>">
                        <input type="hidden" name="action" value="fast_update">
                        <input type="hidden" name="lantern_id" value="<?= (int)$lantern['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                        <input type="hidden" name="enabled" value="<?= fast_update_active($lantern, time()) ? '0' : '1' ?>">
                    </form>
                    <?php endif; ?>

                    <form method="post" class="settings-form"<?php if ($currentUser['is_admin']): ?> data-original-settings-endpoint="<?= htmlspecialchars((string)$data['settings_endpoint'], ENT_QUOTES, 'UTF-8') ?>"<?php endif; ?>>
                        <input type="hidden" name="lantern_id" value="<?= $lantern ? (int)$lantern['id'] : 0 ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">

                        <?php foreach ($settingsFields as $key => $field): ?>
                            <?php if ($key === 'settings_endpoint' && !$currentUser['is_admin']) continue; ?>
                            <?php if ($key === 'night_end') continue; ?>
                            <?php if ($key === 'night_start'): ?>
                                <div class="night-hours-controls">
                                    <?php foreach (['night_start', 'night_end'] as $hourKey): ?>
                                        <div>
                                            <label for="<?= htmlspecialchars($hourKey) ?>"><?= htmlspecialchars($settingsFields[$hourKey]['label']) ?></label>
                                            <div class="field-hint"><?= htmlspecialchars($settingsFields[$hourKey]['hint']) ?></div>
                                            <select
                                                id="<?= htmlspecialchars($hourKey) ?>"
                                                name="<?= htmlspecialchars($hourKey) ?>"
                                                data-autosave-setting
                                                data-default="<?= htmlspecialchars((string)$settingsFields[$hourKey]['default'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?php for ($hour = 0; $hour <= 23; $hour++): ?>
                                                    <option value="<?= $hour ?>" <?= (int)$data[$hourKey] === $hour ? 'selected' : '' ?>><?= sprintf('%02d:00', $hour) ?></option>
                                                <?php endfor; ?>
                                            </select>
                                            <?php if (!empty($fieldErrors[$settingsFields[$hourKey]['label']])): ?>
                                                <div class="field-error"><?= htmlspecialchars($fieldErrors[$settingsFields[$hourKey]['label']]) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php continue; ?>
                            <?php endif; ?>
                            <label for="<?= htmlspecialchars($key === 'flicker_intensity' ? $key . '_slider' : $key) ?>"><?= htmlspecialchars($field['label']) ?></label>
                            <?php if ($field['hint'] !== ''): ?>
                                <div class="field-hint"><?= htmlspecialchars($field['hint']) ?></div>
                            <?php endif; ?>
                            <?php if ($key === 'address'): ?>
                                <textarea id="address" name="address"><?= htmlspecialchars((string)$data['address']) ?></textarea>
                                <div class="btn-row">
                                    <button class="btn btn-update" type="submit">Update Address</button>
                                </div>
                            <?php elseif ($field['type'] === 'url'): ?>
                                <input
                                    id="<?= htmlspecialchars($key) ?>"
                                    name="<?= htmlspecialchars($key) ?>"
                                    type="url"
                                    maxlength="1024"
                                    data-default="<?= htmlspecialchars((string)$field['default'], ENT_QUOTES, 'UTF-8') ?>"
                                    value="<?= htmlspecialchars((string)$data[$key]) ?>">
                            <?php elseif (in_array($key, $sliderFields, true)): ?>
                                <?php
                                $sliderMin = $field['ui_min'] ?? $field['min'];
                                $sliderMax = $field['ui_max'] ?? $field['max'];
                                $defaultValue = (float)$field['default'];
                                $defaultPosition = $key === 'flicker_intensity'
                                    ? ($defaultValue <= 1
                                        ? (($defaultValue - 0.1) / 0.9) * 50
                                        : 50 + (($defaultValue - 1) / 4) * 50)
                                    : (($defaultValue - (float)$sliderMin) / ((float)$sliderMax - (float)$sliderMin)) * 100;
                                ?>
                                <?php if ($key === 'color_temperature'): ?>
                                    <div class="temperature-control">
                                        <div class="default-range">
                                        <input
                                            id="<?= htmlspecialchars($key) ?>"
                                            name="<?= htmlspecialchars($key) ?>"
                                            type="range"
                                            min="<?= htmlspecialchars((string)$sliderMin) ?>"
                                            max="<?= htmlspecialchars((string)$sliderMax) ?>"
                                            step="1"
                                            data-default="<?= htmlspecialchars((string)$field['default'], ENT_QUOTES, 'UTF-8') ?>"
                                            value="<?= htmlspecialchars((string)$data[$key]) ?>"
                                            aria-label="<?= htmlspecialchars($field['label']) ?>">
                                            <span class="default-range-markers"><span class="default-range-marker" style="left: <?= number_format($defaultPosition, 4, '.', '') ?>%" title="Default setting" aria-hidden="true"></span></span>
                                        </div>
                                        <div class="temperature-labels" aria-hidden="true">
                                            <span>Yellower</span>
                                            <span>Normal</span>
                                            <span>Redder</span>
                                        </div>
                                    </div>
                                <?php elseif ($key === 'flicker_intensity'): ?>
                                    <?php
                                    $flickerValue = (float)$data[$key];
                                    $flickerPosition = $flickerValue <= 1
                                        ? (($flickerValue - 0.1) / 0.9) * 50
                                        : 50 + (($flickerValue - 1) / 4) * 50;
                                    ?>
                                    <div class="flicker-control">
                                        <div class="default-range">
                                        <input
                                            id="<?= htmlspecialchars($key) ?>_slider"
                                            type="range"
                                            min="0"
                                            max="100"
                                            step="1"
                                            value="<?= (int)round($flickerPosition) ?>"
                                            data-flicker-slider
                                            aria-label="<?= htmlspecialchars($field['label']) ?>">
                                            <span class="default-range-markers"><span class="default-range-marker" style="left: <?= number_format($defaultPosition, 4, '.', '') ?>%" title="Default setting" aria-hidden="true"></span></span>
                                        </div>
                                        <div class="flicker-labels" aria-hidden="true">
                                            <span>Low</span>
                                            <span>Normal</span>
                                            <span>High</span>
                                        </div>
                                        <input
                                            id="<?= htmlspecialchars($key) ?>"
                                            name="<?= htmlspecialchars($key) ?>"
                                            type="hidden"
                                            data-default="<?= htmlspecialchars((string)$field['default'], ENT_QUOTES, 'UTF-8') ?>"
                                            value="<?= htmlspecialchars((string)$data[$key]) ?>">
                                    </div>
                                <?php else: ?>
                                <div class="range-controls">
                                    <div class="default-range">
                                    <input
                                        id="<?= htmlspecialchars($key) ?>_slider"
                                        data-slider-for="<?= htmlspecialchars($key) ?>"
                                        type="range"
                                        min="<?= htmlspecialchars((string)$sliderMin) ?>"
                                        max="<?= htmlspecialchars((string)$sliderMax) ?>"
                                        step="1"
                                        value="<?= htmlspecialchars((string)$data[$key]) ?>"
                                        aria-label="<?= htmlspecialchars($field['label']) ?> slider">
                                        <span class="default-range-markers"><span class="default-range-marker" style="left: <?= number_format($defaultPosition, 4, '.', '') ?>%" title="Default setting" aria-hidden="true"></span></span>
                                    </div>
                                    <input
                                        id="<?= htmlspecialchars($key) ?>"
                                        name="<?= htmlspecialchars($key) ?>"
                                        type="number"
                                        step="1"
                                        min="<?= htmlspecialchars((string)$sliderMin) ?>"
                                        max="<?= htmlspecialchars((string)$sliderMax) ?>"
                                        data-default="<?= htmlspecialchars((string)$field['default'], ENT_QUOTES, 'UTF-8') ?>"
                                        value="<?= htmlspecialchars((string)$data[$key]) ?>">
                                </div>
                                    <?php endif; ?>
                            <?php else: ?>
                                <input
                                    id="<?= htmlspecialchars($key) ?>"
                                    name="<?= htmlspecialchars($key) ?>"
                                    type="number"
                                    step="<?= $field['type'] === 'float' ? '0.1' : '1' ?>"
                                    min="<?= htmlspecialchars((string)$field['min']) ?>"
                                    max="<?= htmlspecialchars((string)$field['max']) ?>"
                                    data-default="<?= htmlspecialchars((string)$field['default'], ENT_QUOTES, 'UTF-8') ?>"
                                    value="<?= htmlspecialchars((string)$data[$key]) ?>">
                            <?php endif; ?>
                            <?php if (!empty($fieldErrors[$field['label']])): ?>
                                <div class="field-error"><?= htmlspecialchars($fieldErrors[$field['label']]) ?></div>
                            <?php endif; ?>
                            <?php if ($key === 'settings_update_interval' && $lantern): ?>
                                <div class="fast-update-controls">
                                    <label for="fast-update-switch">
                                        <input type="checkbox" id="fast-update-switch" form="fast-update-form" role="switch" <?= fast_update_active($lantern, time()) ? 'checked' : '' ?>>
                                        Fast update mode
                                    </label>
                                    <div class="field-hint">Settings updates will be implemented immediately. Expires after <?= (int)(FAST_UPDATE_DURATION_SECONDS / 3600) ?> hours.</div>
                                    <div id="fast-update-message" role="status" aria-live="polite"></div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>

                        <div class="btn-row">
                            <div class="field-hint address-default-note">Default settings =<span class="default-range-marker default-range-marker-inline" aria-hidden="true"></span></div>
                            <span id="slider-save-status" role="status" aria-live="polite"></span>
                            <button type="button" id="slider-save-retry" hidden>Retry saving settings</button>
                            <button class="btn btn-default-settings" type="button" data-reset-defaults>
                                Use Default Settings
                            </button>
                        </div>
                    </form>
                </section>
            </div>

            <!-- RIGHT: Wind + map -->
            <div class="col">
                <section class="section wind-section">
                    <h2 class="section-title">Current Wind</h2>

                    <?php if ($windError): ?>
                        <div class="msg err">
                            <?= htmlspecialchars($windError) ?>
                        </div>
                        <div class="wind-note">
                            You can use street addresses, city names, or countries.
                        </div>
                    <?php elseif ($windResult): ?>
                        <div class="row">
                            <span class="label">Address</span>
                            <span class="value"><?= htmlspecialchars($windResult['address']) ?></span>
                        </div>
                        <div class="row">
                            <span class="label">Latitude</span>
                            <span class="value"><?= htmlspecialchars((string)$windResult['lat']) ?></span>
                        </div>
                        <div class="row">
                            <span class="label">Longitude</span>
                            <span class="value"><?= htmlspecialchars((string)$windResult['lon']) ?></span>
                        </div>
                        <?php foreach (['Wind Speed' => 'ws', 'Wind Gusts' => 'wg'] as $label => $prefix): ?>
                            <div class="row">
                                <span class="label"><?= $label ?></span>
                                <span class="value">
                                    <span data-wind-kph="<?= htmlspecialchars((string)$windResult[$prefix . '_kmh'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$windResult[$prefix . '_mph'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <select class="wind-unit" data-wind-unit aria-label="<?= $label ?> units" disabled>
                                        <option value="mph">mph</option>
                                        <option value="kph">kph</option>
                                        <option value="knots">knots</option>
                                        <option value="m/s">m/s</option>
                                    </select>
                                </span>
                            </div>
                        <?php endforeach; ?>

                        <div class="btn-row" style="margin-top:10px;">
                            <button class="btn btn-refresh" type="button" onclick="window.location.href='index.php'">
                                Refresh Wind
                            </button>
                        </div>

                        <div class="map-container">
                            <iframe
                                width="100%"
                                height="250"
                                frameborder="0"
                                scrolling="no"
                                marginheight="0"
                                marginwidth="0"
                                src="<?= htmlspecialchars($windResult['map_src'], ENT_QUOTES | ENT_SUBSTITUTE) ?>">
                            </iframe>
                        </div>
                        <div class="map-footer">
                            <a href="<?= htmlspecialchars($windResult['map_link'], ENT_QUOTES | ENT_SUBSTITUTE) ?>" target="_blank" rel="noopener">
                                View larger map
                            </a>
                        </div>
                    <?php else: ?>
                        <div class="wind-note">
                            The tea house is waiting for its first address so it knows where to listen.
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </div>

        <?php if ($lantern): ?>
            <div class="checkin-note">
                Last settings check-in:
                <span id="last-checkin"<?php if ($lantern['last_checkin']): ?> data-checkin-timestamp="<?= strtotime((string)$lantern['last_checkin']) ?>"<?php endif; ?>>
                <?php if ($lantern['last_checkin']): ?>
                        <?= htmlspecialchars(date('M j, Y g:i A', strtotime((string)$lantern['last_checkin']))) ?>
                <?php else: ?>
                    never
                <?php endif; ?>
                </span>
            </div>
            <div class="checkin-note">
                Firmware version:
                <?= $lantern['firmware_version'] ? htmlspecialchars((string)$lantern['firmware_version']) : 'unknown' ?>
            </div>
            <div class="checkin-note" id="settings-status" role="status" aria-live="polite"><?= htmlspecialchars(lantern_update_status($lantern, time())) ?></div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<div class="tatami-stripes"></div>
<div id="slider-save-indicator" class="slider-save-indicator" role="status" aria-label="Saving settings" hidden>
    <svg viewBox="0 0 64 64" aria-hidden="true">
        <g fill="currentColor">
            <rect x="29" y="2" width="6" height="14" rx="3" opacity="1"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".92" transform="rotate(-30 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".84" transform="rotate(-60 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".76" transform="rotate(-90 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".68" transform="rotate(-120 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".60" transform="rotate(-150 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".52" transform="rotate(-180 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".44" transform="rotate(-210 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".36" transform="rotate(-240 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".28" transform="rotate(-270 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".20" transform="rotate(-300 32 32)"/>
            <rect x="29" y="2" width="6" height="14" rx="3" opacity=".12" transform="rotate(-330 32 32)"/>
        </g>
    </svg>
</div>
<script>
const windUnits = document.querySelectorAll('[data-wind-unit]');
if (windUnits.length) {
    const factors = {mph: 0.62137119, kph: 1, knots: 1 / 1.852, 'm/s': 1 / 3.6};
    const readings = document.querySelectorAll('[data-wind-kph]');
    const setWindUnit = (unit) => {
        if (!Object.prototype.hasOwnProperty.call(factors, unit)) return;
        readings.forEach((reading) => {
            reading.textContent = String(Math.round(Number(reading.dataset.windKph) * factors[unit] * 100) / 100);
        });
        windUnits.forEach((select) => { select.value = unit; });
    };
    let savedUnit = 'mph';
    try {
        savedUnit = window.localStorage.getItem('wind-lantern-wind-unit') || 'mph';
    } catch (error) {
        console.error('Unable to read wind unit preference:', error);
    }
    setWindUnit(savedUnit);
    windUnits.forEach((select) => {
        select.disabled = false;
        select.addEventListener('change', () => {
            setWindUnit(select.value);
            try {
                window.localStorage.setItem('wind-lantern-wind-unit', select.value);
            } catch (error) {
                console.error('Unable to save wind unit preference:', error);
            }
        });
    });
}

const fastForm = document.querySelector('.fast-update-form');
const fastSwitch = document.getElementById('fast-update-switch');
if (fastForm && fastSwitch) {
    fastForm.dataset.clockReading = performance.now();
    fastSwitch.addEventListener('change', async () => {
        const enabled = fastSwitch.checked;
        const now = Number(fastForm.dataset.serverNow) + (performance.now() - Number(fastForm.dataset.clockReading)) / 1000;
        const nextCheckin = Number(fastForm.dataset.predictionTime);
        const predictionKind = fastForm.dataset.predictionKind;
        let start = 'the next check-in (time uncertain)';
        if (nextCheckin > now && predictionKind === 'expected') {
            start = `approximately ${new Date(nextCheckin * 1000).toLocaleString()}`;
        } else if (nextCheckin > now && predictionKind === 'possible') {
            start = `the next check-in (possibly around ${new Date(nextCheckin * 1000).toLocaleString()} if the lantern is using its regular interval)`;
        }
        const expires = new Date((now + Number(fastForm.dataset.duration)) * 1000).toLocaleString();
        const message = enabled
            ? `Fast update should start at ${start}. It expires at approximately ${expires}, even if the lantern has not checked in. Continue?`
            : 'Disable fast update mode? The lantern will stop fast polling at its next check-in.';
        if (!window.confirm(message)) {
            fastSwitch.checked = !enabled;
            return;
        }
        fastForm.querySelector('[name="enabled"]').value = enabled ? '1' : '0';
        const messageNode = document.getElementById('fast-update-message');
        const data = new FormData(fastForm);
        data.set('ajax', '1');
        fastSwitch.disabled = true;
        try {
            const response = await fetch(window.location.href, {method: 'POST', body: data});
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const result = await response.json();
            fastForm.dataset.fastUntil = result.fast_update_until;
            fastForm.dataset.serverNow = result.now;
            fastForm.dataset.clockReading = performance.now();
        } catch (error) {
            fastSwitch.checked = !enabled;
            messageNode.textContent = 'Could not update fast mode. Please try again.';
            console.error('Unable to update fast mode:', error);
        } finally {
            fastSwitch.disabled = false;
        }
    });
}

const settingsStatus = document.getElementById('settings-status');
let latestSavedRevision = 0;
if (settingsStatus && fastForm) {
    const refreshStatus = async () => {
        if (document.hidden) return;
        try {
            const response = await fetch(`lantern_status.php?lantern=${encodeURIComponent(fastForm.querySelector('[name="lantern_id"]').value)}`, {cache: 'no-store'});
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const status = await response.json();
            if (status.settings_revision >= latestSavedRevision) settingsStatus.textContent = status.status;
            fastForm.dataset.predictionKind = status.prediction.kind;
            fastForm.dataset.predictionTime = status.prediction.time ?? 0;
            fastForm.dataset.fastUntil = status.fast_update_until;
            fastForm.dataset.serverNow = status.now;
            fastForm.dataset.clockReading = performance.now();
            const lastCheckin = document.getElementById('last-checkin');
            if (lastCheckin) lastCheckin.textContent = status.last_checkin
                ? formatCheckinTime(status.last_checkin) : 'never';
            if (!fastSwitch.disabled) fastSwitch.checked = status.fast_update_until > status.now;
        } catch (error) {
            settingsStatus.textContent = 'Status unavailable';
            console.error('Unable to refresh lantern status:', error);
        }
    };
    setInterval(refreshStatus, 5000);
}

const flickerIntensityAtPosition = (position) => {
    const intensity = position <= 50
        ? 0.1 + (position / 50) * 0.9
        : 1 + ((position - 50) / 50) * 4;
    return Math.round(intensity * 10) / 10;
};

const flickerPositionForIntensity = (intensity) => intensity <= 1
    ? ((intensity - 0.1) / 0.9) * 50
    : 50 + ((intensity - 1) / 4) * 50;

function formatCheckinTime(unixSeconds) {
    return new Date(unixSeconds * 1000).toLocaleString(undefined, {
        year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
    });
}

document.querySelectorAll('[data-checkin-timestamp]').forEach((el) => {
    const unixSeconds = Number(el.dataset.checkinTimestamp);
    if (!Number.isFinite(unixSeconds)) return;
    el.textContent = formatCheckinTime(unixSeconds);
});

document.querySelectorAll('[data-flicker-slider]').forEach((slider) => {
    const valueField = document.getElementById('flicker_intensity');
    if (!valueField) return;

    slider.addEventListener('input', () => {
        valueField.value = flickerIntensityAtPosition(Number(slider.value)).toFixed(1);
    });
});

document.querySelectorAll('[data-slider-for]').forEach((slider) => {
    const numberField = document.getElementById(slider.dataset.sliderFor);
    if (!numberField) return;

    slider.addEventListener('input', () => {
        numberField.value = slider.value;
    });
    numberField.addEventListener('input', () => {
        if (numberField.value !== '' && numberField.checkValidity()) {
            slider.value = numberField.value;
        }
    });
});

const settingsForm = document.querySelector('.settings-form');
const sliderSaveStatus = document.getElementById('slider-save-status');
const sliderSaveRetry = document.getElementById('slider-save-retry');
const sliderSaveIndicator = document.getElementById('slider-save-indicator');
if (settingsForm && sliderSaveStatus && sliderSaveRetry && sliderSaveIndicator) {
    const SLIDER_SAVE_DEBOUNCE_MS = 700;
    const pending = new Map();
    const invalidFields = new Set();
    const buttons = settingsForm.querySelectorAll('.btn-row button');
    let timer = null;
    let saving = false;

    const setBusy = (busy) => {
        buttons.forEach((button) => { button.disabled = busy; });
        sliderSaveIndicator.hidden = !busy;
    };

    const scheduleSave = () => {
        clearTimeout(timer);
        sliderSaveRetry.hidden = true;
        sliderSaveStatus.textContent = invalidFields.size ? 'Enter a valid setting value.' : '';
        setBusy(true);
        timer = setTimeout(savePending, SLIDER_SAVE_DEBOUNCE_MS);
    };

    async function savePending() {
        timer = null;
        if (saving || !pending.size) return;
        const values = new Map(pending);
        pending.clear();
        saving = true;
        const data = new FormData();
        data.set('action', 'autosave_settings');
        data.set('ajax', '1');
        data.set('lantern_id', settingsForm.querySelector('[name="lantern_id"]').value);
        data.set('csrf_token', settingsForm.querySelector('[name="csrf_token"]').value);
        values.forEach((value, key) => data.set(`values[${key}]`, value));
        try {
            const response = await fetch(window.location.href, {method: 'POST', body: data});
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || `HTTP ${response.status}`);
            if (!Number.isInteger(result.settings_revision) || typeof result.status !== 'string') {
                throw new Error('Invalid response from server.');
            }
            latestSavedRevision = Math.max(latestSavedRevision, result.settings_revision);
            if (settingsStatus) settingsStatus.textContent = result.status;
            if (!pending.size) sliderSaveStatus.textContent = invalidFields.size
                ? 'Enter a valid setting value.' : '';
        } catch (error) {
            values.forEach((value, key) => {
                if (!pending.has(key)) pending.set(key, value);
            });
            sliderSaveStatus.textContent = `Settings save failed: ${error.message}`;
            sliderSaveRetry.hidden = false;
            clearTimeout(timer);
            timer = null;
            console.error('Unable to save settings:', error);
        } finally {
            saving = false;
            if (pending.size && sliderSaveRetry.hidden && timer === null) {
                scheduleSave();
            } else if (timer === null) {
                setBusy(false);
            }
        }
    }

    const queueSetting = (key, field) => {
        if (field.type === 'number' && (!field.value || !field.checkValidity())) {
            invalidFields.add(key);
            pending.delete(key);
            sliderSaveStatus.textContent = 'Enter a valid setting value.';
            if (!pending.size && !saving) {
                clearTimeout(timer);
                timer = null;
                setBusy(false);
            }
            return;
        }
        invalidFields.delete(key);
        pending.set(key, field.value);
        scheduleSave();
    };

    settingsForm.querySelectorAll('[data-slider-for]').forEach((slider) => {
        const field = document.getElementById(slider.dataset.sliderFor);
        if (!field) return;
        slider.addEventListener('input', () => queueSetting(field.name, field));
        field.addEventListener('input', () => queueSetting(field.name, field));
    });
    const colorSlider = settingsForm.querySelector('[name="color_temperature"]');
    if (colorSlider) colorSlider.addEventListener('input', () => queueSetting(colorSlider.name, colorSlider));
    const flickerSlider = settingsForm.querySelector('[data-flicker-slider]');
    const flickerField = settingsForm.querySelector('[name="flicker_intensity"]');
    if (flickerSlider && flickerField) {
        flickerSlider.addEventListener('input', () => queueSetting(flickerField.name, flickerField));
    }
    settingsForm.querySelectorAll('[data-autosave-setting]').forEach((field) => {
        field.addEventListener('change', () => queueSetting(field.name, field));
    });
    sliderSaveRetry.addEventListener('click', scheduleSave);
    settingsForm.addEventListener('submit', (event) => {
        if (saving || timer !== null) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
}

document.querySelectorAll('.settings-form [data-reset-defaults]').forEach((button) => {
    const form = button.closest('form');
    if (!form) return;

    button.addEventListener('click', () => {
        const resetFields = [...form.querySelectorAll('[data-default]')];
        const originalValues = new Map(
            [...form.querySelectorAll('input, textarea, select')].map((field) => [field, field.value])
        );

        resetFields.forEach((field) => {
            field.value = field.dataset.default;
            const slider = form.querySelector(`[data-slider-for="${field.id}"]`);
            if (slider) slider.value = field.value;
        });

        const flickerSlider = form.querySelector('[data-flicker-slider]');
        const flickerValue = form.querySelector('[name="flicker_intensity"]');
        if (flickerSlider && flickerValue) {
            flickerSlider.value = String(Math.round(flickerPositionForIntensity(Number(flickerValue.value))));
        }

        const summary = resetFields.map((field) => {
            const label = field.id === 'flicker_intensity'
                ? form.querySelector('label[for="flicker_intensity_slider"]')
                : form.querySelector(`label[for="${field.id}"]`);
            return `${label ? label.textContent.trim() : field.name}: ${field.value}`;
        });
        const address = form.querySelector('[name="address"]');
        if (address) summary.push(`Address (unchanged): ${address.value}`);

        const confirmed = window.confirm(
            `Save these default settings?\n\n${summary.join('\n')}\n\nChoose OK to save, or Cancel to restore the current settings.`
        );

        if (!confirmed) {
            originalValues.forEach((value, field) => {
                field.value = value;
            });
            return;
        }

        form.dataset.defaultSettingsConfirmed = 'true';
        form.requestSubmit();
    });
});

document.querySelectorAll('.settings-form[data-original-settings-endpoint]').forEach((form) => {
    const endpointField = form.querySelector('[name="settings_endpoint"]');
    if (!endpointField) return;

    form.addEventListener('submit', (event) => {
        if (form.dataset.defaultSettingsConfirmed === 'true') {
            delete form.dataset.defaultSettingsConfirmed;
            return;
        }
        const originalEndpoint = form.dataset.originalSettingsEndpoint;
        if (endpointField.value !== originalEndpoint && !window.confirm(
            `Change the Settings Endpoint to:\n\n${endpointField.value}\n\nContinue?`
        )) {
            event.preventDefault();
        }
    });
});
</script>
</body>
</html>