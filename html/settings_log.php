<?php
declare(strict_types=1);

class SettingsLogException extends RuntimeException {}

function settings_log_directory(): string {
    return dirname(__DIR__) . '/settings-change-logs';
}

function append_settings_log(string $directory, array $lantern, array $changes, ?DateTimeImmutable $time = null, ?callable $afterWrite = null): void {
    if (!$changes) return;
    $time = ($time ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('America/New_York'));
    $entries = '';
    foreach ($changes as $change) {
        $entries .= json_encode([
            'timestamp' => $time->format(DateTimeInterface::ATOM),
            'owner' => $lantern['owner_username'],
            'mac' => $lantern['mac_address'],
            'setting' => $change['setting'],
            'old_value' => $change['old_value'],
            'new_value' => $change['new_value'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    $previousMask = umask(0077);
    try {
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new SettingsLogException('Unable to create the settings log directory: ' . $directory);
        }
        $file = @fopen($directory . '/settings-' . $time->format('Y-m-d') . '.jsonl', 'ab');
    } finally {
        umask($previousMask);
    }
    if ($file === false) throw new SettingsLogException('Unable to open the settings log in: ' . $directory);
    try {
        if (!flock($file, LOCK_EX)) throw new SettingsLogException('Unable to lock the settings log.');
        if (fseek($file, 0, SEEK_END) !== 0) throw new SettingsLogException('Unable to seek to the end of the settings log.');
        $position = ftell($file);
        if ($position === false) throw new SettingsLogException('Unable to determine the settings log size.');
        try {
            if (fwrite($file, $entries) !== strlen($entries) || !fflush($file)) {
                throw new SettingsLogException('Unable to write the settings log.');
            }
            if ($afterWrite !== null) $afterWrite();
        } catch (Throwable $error) {
            if (!ftruncate($file, $position) || !fflush($file)) {
                error_log('Unable to remove settings log entries after a failed save.');
            }
            throw $error;
        }
    } finally {
        fclose($file);
    }
}
