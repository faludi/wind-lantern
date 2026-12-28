<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

function send_settings_log_email(PHPMailer $mail, array $config, string $path, string $date): void {
    $mail->isSMTP();
    $mail->Host = $config['host'];
    $mail->Port = $config['port'];
    $mail->SMTPSecure = $config['encryption'];
    $mail->SMTPAuth = true;
    $mail->Username = $config['username'];
    $mail->Password = $config['password'];
    $mail->setFrom('windlantern@faludi.com', 'Wind Lantern');
    $mail->addAddress('rob@faludi.com');
    $mail->CharSet = 'UTF-8';
    $mail->Subject = "Wind Lantern settings log - $date";
    $size = filesize($path);
    if ($size === false) throw new RuntimeException('Unable to determine the settings log size.');
    if ($size > 1000000) {
        $mail->Body = "Attached is the settings change log for $date (Eastern Time).";
        $mail->addAttachment($path, basename($path));
    } else {
        $body = file_get_contents($path);
        if ($body === false) throw new RuntimeException('Unable to read the settings log.');
        $mail->Body = $body;
    }
    if (!$mail->send()) throw new RuntimeException('PHPMailer did not send the settings log.');
}

function load_settings_mail_config(): array {
    $configPath = dirname(__DIR__) . '/wind_lantern_mail_config.php';
    if (!is_readable($configPath)) throw new RuntimeException('Mail configuration is missing.');
    $config = require $configPath;
    if (!is_array($config)) throw new RuntimeException('Mail configuration must be an array.');
    foreach (['phpmailer_path', 'host', 'encryption', 'username', 'password'] as $key) {
        if (!isset($config[$key]) || !is_string($config[$key]) || $config[$key] === '') {
            throw new RuntimeException("Mail configuration is missing $key.");
        }
    }
    if (!isset($config['port']) || !is_int($config['port']) || $config['port'] < 1 || $config['port'] > 65535) {
        throw new RuntimeException('Mail configuration has an invalid port.');
    }
    foreach (['Exception.php', 'PHPMailer.php', 'SMTP.php'] as $file) {
        $path = rtrim($config['phpmailer_path'], '/') . '/' . $file;
        if (!is_readable($path)) throw new RuntimeException("PHPMailer file $file is missing or unreadable.");
        require_once $path;
    }
    return $config;
}

function email_pending_settings_logs(string $directory, DateTimeImmutable $now, callable $send): void {
    $previousMask = umask(0077);
    try {
        $lock = fopen($directory . '/.digest.lock', 'c');
    } finally {
        umask($previousMask);
    }
    if ($lock === false) throw new RuntimeException('Unable to open the settings digest lock.');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Unable to lock the settings digest.');
        $today = $now->setTimezone(new DateTimeZone('America/New_York'))->format('Y-m-d');
        $paths = glob($directory . '/settings-????-??-??.jsonl');
        if ($paths === false) throw new RuntimeException('Unable to list settings logs.');
        foreach ($paths as $path) {
            if (!preg_match('/^settings-(\d{4}-\d{2}-\d{2})\.jsonl$/', basename($path), $matches)) continue;
            $date = $matches[1];
            $marker = $path . '.sent';
            if ($date >= $today || is_file($marker)) continue;
            if (!is_readable($path)) throw new RuntimeException("Settings log $date is unreadable.");
            $send($path, $date);
            if (file_put_contents($marker, "Sent\n", LOCK_EX) === false) {
                throw new RuntimeException("Unable to mark the settings log $date as sent.");
            }
        }
    } finally {
        fclose($lock);
    }
}
