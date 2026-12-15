<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

function send_settings_update_email(PHPMailer $mail, array $config, array $email): void {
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
    $mail->Subject = $email['subject'];
    $mail->Body = $email['body'];
    if (!$mail->send()) {
        throw new RuntimeException('PHPMailer did not send the settings notification.');
    }
}

function notify_settings_update(array $lantern, array $changes): void {
    try {
        $configPath = dirname(__DIR__) . '/wind_lantern_mail_config.php';
        if (!is_readable($configPath)) {
            throw new RuntimeException('Mail configuration is missing.');
        }
        $config = require $configPath;
        if (!is_array($config)) {
            throw new RuntimeException('Mail configuration must be an array.');
        }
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
            if (!is_readable($path)) {
                throw new RuntimeException("PHPMailer file $file is missing or unreadable.");
            }
            require_once $path;
        }
        send_settings_update_email(new PHPMailer(true), $config, settings_update_email($lantern, $changes));
    } catch (Throwable $error) {
        error_log('Settings saved, but notification email failed: ' . $error->getMessage());
    }
}
