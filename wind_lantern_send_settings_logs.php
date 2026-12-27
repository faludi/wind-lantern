<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/windlantern.wabitronics.com/settings_log.php';
require_once __DIR__ . '/windlantern.wabitronics.com/settings_mail.php';

try {
    email_pending_settings_logs(settings_log_directory(), new DateTimeImmutable(), function (string $path, string $date): void {
        $config = load_settings_mail_config();
        send_settings_log_email(new \PHPMailer\PHPMailer\PHPMailer(true), $config, $path, $date);
    });
} catch (Throwable $error) {
    fwrite(STDERR, 'Settings digest failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
