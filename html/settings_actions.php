<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings_log.php';

function should_reset_settings_update_interval(array $settings, int $now): bool {
    return (int)$settings['settings_update_interval'] < 15
        && $now - (int)$settings['settings_last_changed_at'] > 15 * 24 * 60 * 60;
}

function settings_changes(array $lantern, array $values, array $fields): array {
    $changes = [];
    foreach ($values as $key => $value) {
        $type = $fields[$key]['type'];
        $changed = $type === 'float' ? (float)$value !== (float)$lantern[$key]
            : ($type === 'int' ? (int)$value !== (int)$lantern[$key] : (string)$value !== (string)$lantern[$key]);
        if ($changed) {
            $changes[] = ['key' => $key, 'setting' => $fields[$key]['label'], 'old_value' => $lantern[$key], 'new_value' => $value];
        }
    }
    return $changes;
}

function save_logged_settings(PDO $pdo, int $lanternId, callable $save, array $fields, string $logDirectory): array {
    $pdo->beginTransaction();
    try {
        $sql = 'SELECT lanterns.*, users.username AS owner_username FROM lanterns JOIN users ON users.id = lanterns.user_id WHERE lanterns.id = :id';
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';
        $statement = $pdo->prepare($sql);
        $statement->execute(['id' => $lanternId]);
        $lantern = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$lantern) throw new RuntimeException('Lantern not found while saving settings.');
        $result = $save($lantern);
        if ($result['changes']) {
            $statement = $pdo->prepare('SELECT * FROM lanterns WHERE id = :id');
            $statement->execute(['id' => $lanternId]);
            $updated = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$updated) throw new RuntimeException('Lantern not found after saving settings.');
            $values = [];
            foreach ($result['changes'] as $change) $values[$change['key']] = $updated[$change['key']];
            $result['changes'] = settings_changes($lantern, $values, $fields);
        }
        if ($result['changes']) {
            append_settings_log($logDirectory, $lantern, $result['changes'], null, static function () use ($pdo): void {
                $pdo->commit();
            });
        } else {
            $pdo->commit();
        }
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function validate_autosave_submission(array $values, array $settingsFields, array $autosaveFields): array {
    $errors = [];
    $validated = [];
    if (!$values) {
        return ['values' => [], 'errors' => ['Settings' => 'No settings were submitted.']];
    }
    foreach ($values as $key => $raw) {
        if (!is_string($key) || !in_array($key, $autosaveFields, true) || !is_scalar($raw)) {
            $errors['Settings'] = 'Invalid setting.';
            continue;
        }
        $field = $settingsFields[$key];
        $min = $field['ui_min'] ?? $field['min'];
        $max = $field['ui_max'] ?? $field['max'];
        $validated[$key] = $field['type'] === 'float'
            ? validate_float_range((string)$raw, (float)$min, (float)$max, $field['label'], $errors)
            : validate_int_range((string)$raw, (int)$min, (int)$max, $field['label'], $errors);
    }
    return ['values' => $validated, 'errors' => $errors];
}

function persist_autosaved_settings(PDO $pdo, int $lanternId, array $values, array $autosaveFields): void {
    if (!$values) throw new InvalidArgumentException('No settings were submitted.');
    $assignments = [];
    $comparisons = [];
    $timestampComparisons = [];
    $parameters = ['id' => $lanternId];
    foreach ($values as $key => $value) {
        if (!in_array($key, $autosaveFields, true) || !is_numeric($value)) {
            throw new InvalidArgumentException('Invalid setting.');
        }
        $assignments[] = "$key = :value_$key";
        $comparisons[] = "$key <> :compare_$key";
        $timestampComparisons[] = "$key <> :timestamp_compare_$key";
        $parameters["value_$key"] = $value;
        $parameters["compare_$key"] = $value;
        $parameters["timestamp_compare_$key"] = $value;
    }
    $sql = 'UPDATE lanterns SET settings_revision = settings_revision + CASE WHEN ('
        . implode(' OR ', $comparisons) . ') THEN 1 ELSE 0 END, '
        . 'settings_last_changed_at = CASE WHEN (' . implode(' OR ', $timestampComparisons)
        . ') THEN :settings_last_changed_at ELSE settings_last_changed_at END, '
        . implode(', ', $assignments) . ' WHERE id = :id';
    $parameters['settings_last_changed_at'] = time();
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
}

function validate_lantern_settings_submission(array $post, array $settingsFields, array $lantern, bool $isAdmin): array {
    $fieldErrors = [];
    $data = [];
    $rawAddress = (string)($post['address'] ?? '');
    $address = trim(preg_replace('/[\r\n\/"\'\\\\;]+/m', ' ', $rawAddress) ?? '');
    $address = preg_replace('/\s+/', ' ', $address) ?? '';
    $data['address'] = $address;
    if ($address === '') {
        $fieldErrors['Address'] = 'Address cannot be empty.';
    } elseif (strlen($address) > 1024) {
        $fieldErrors['Address'] = 'Address must be 1024 characters or fewer.';
    }

    $settingValues = [];
    foreach ($settingsFields as $key => $field) {
        if ($key === 'address') {
            continue;
        }
        if ($key === 'settings_endpoint' && !$isAdmin) {
            $settingValues[$key] = $lantern[$key];
            continue;
        }
        $raw = (string)($post[$key] ?? '');
        $data[$key] = $raw;
        if ($field['type'] === 'url') {
            $url = trim($raw);
            $parts = filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
            if ($parts === false || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
                || empty($parts['host']) || empty($parts['path'])
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
                $fieldErrors[$field['label']] = 'Settings Endpoint must be an HTTPS URL without credentials, query, or fragment.';
                $settingValues[$key] = null;
            } else {
                $settingValues[$key] = $url;
                $data[$key] = $url;
            }
        } else {
            $settingValues[$key] = $field['type'] === 'float'
                ? validate_float_range($raw, $field['min'], $field['max'], $field['label'], $fieldErrors)
                : validate_int_range($raw, (int)$field['min'], (int)$field['max'], $field['label'], $fieldErrors);
        }
    }

    return [
        'address' => $address,
        'setting_values' => $settingValues,
        'data' => $data,
        'field_errors' => $fieldErrors,
    ];
}

function persist_lantern_settings(PDO $pdo, array $lantern, string $address, array $settingValues, array $settingsFields): array {
    $changes = settings_changes($lantern, array_merge(['address' => $address], $settingValues), $settingsFields);

    $statement = $pdo->prepare(
        'UPDATE lanterns SET address = :address, settings_endpoint = :settings_endpoint,
         settings_update_interval = :settings_update_interval, lantern_brightness = :lantern_brightness,
         night_brightness = :night_brightness, night_start = :night_start, night_end = :night_end,
         color_temperature = :color_temperature, flicker_intensity = :flicker_intensity,
         settings_last_changed_at = CASE WHEN :settings_changed THEN :settings_last_changed_at ELSE settings_last_changed_at END,
         settings_revision = settings_revision + :changed
         WHERE id = :id'
    );
    $statement->execute([
        'address' => $address,
        'settings_endpoint' => $settingValues['settings_endpoint'],
        'settings_update_interval' => $settingValues['settings_update_interval'],
        'lantern_brightness' => $settingValues['lantern_brightness'],
        'night_brightness' => $settingValues['night_brightness'],
        'night_start' => $settingValues['night_start'],
        'night_end' => $settingValues['night_end'],
        'color_temperature' => $settingValues['color_temperature'],
        'flicker_intensity' => $settingValues['flicker_intensity'],
        'settings_last_changed_at' => time(),
        'settings_changed' => $changes ? 1 : 0,
        'changed' => $changes ? 1 : 0,
        'id' => $lantern['id'],
    ]);

    return [
        'lantern' => array_merge($lantern, ['address' => $address, 'settings_revision' => (int)$lantern['settings_revision'] + ($changes ? 1 : 0)], $settingValues),
        'changes' => $changes,
    ];
}