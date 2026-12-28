<?php
declare(strict_types=1);

namespace PHPMailer\PHPMailer {
    class PHPMailer {
        public string $Host = '';
        public int $Port = 0;
        public string $SMTPSecure = '';
        public bool $SMTPAuth = false;
        public string $Username = '';
        public string $Password = '';
        public string $CharSet = '';
        public string $Subject = '';
        public string $Body = '';
        public bool $smtp = false;
        public bool $sent = false;
        public bool $sendResult = true;
        public array $from = [];
        public array $recipients = [];
        public array $attachments = [];

        public function isSMTP(): void { $this->smtp = true; }
        public function setFrom(string $address, string $name): void { $this->from = [$address, $name]; }
        public function addAddress(string $address): void { $this->recipients[] = $address; }
        public function addAttachment(string $path, string $name): void { $this->attachments[] = [$path, $name]; }
        public function send(): bool { $this->sent = true; return $this->sendResult; }
    }
}

namespace {
    require_once __DIR__ . '/../html/settings_mail.php';

    $mail = new \PHPMailer\PHPMailer\PHPMailer();
    $config = [
        'host' => 'smtp.example.test',
        'port' => 465,
        'encryption' => 'ssl',
        'username' => 'test-user',
        'password' => 'test-password',
    ];
    $dir = sys_get_temp_dir() . '/wind-lantern-mail-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $path = "$dir/settings-2026-12-19.jsonl";
    file_put_contents($path, '{"setting":"Brightness","new_value":75}' . "\n");
    try {
        send_settings_log_email($mail, $config, $path, '2026-12-19');

        if (!$mail->smtp || !$mail->SMTPAuth || !$mail->sent
            || $mail->Host !== $config['host'] || $mail->Port !== $config['port']
            || $mail->SMTPSecure !== $config['encryption']
            || $mail->Username !== $config['username'] || $mail->Password !== $config['password']
            || $mail->from !== ['windlantern@faludi.com', 'Wind Lantern']
            || $mail->recipients !== ['rob@faludi.com']
            || $mail->CharSet !== 'UTF-8' || $mail->Subject !== 'Wind Lantern settings log - 2026-12-19'
            || $mail->Body !== file_get_contents($path)
            || $mail->attachments !== []) {
            throw new \RuntimeException('Small settings log was not included in the email body.');
        }

        file_put_contents($path, str_repeat('x', 1000000));
        $boundaryMail = new \PHPMailer\PHPMailer\PHPMailer();
        send_settings_log_email($boundaryMail, $config, $path, '2026-12-19');
        if (strlen($boundaryMail->Body) !== 1000000 || $boundaryMail->attachments !== []) {
            throw new \RuntimeException('A 1 MB settings log must be included in the email body.');
        }

        file_put_contents($path, str_repeat('x', 1000001));
        $largeMail = new \PHPMailer\PHPMailer\PHPMailer();
        send_settings_log_email($largeMail, $config, $path, '2026-12-19');
        if ($largeMail->Body !== 'Attached is the settings change log for 2026-12-19 (Eastern Time).'
            || $largeMail->attachments !== [[$path, basename($path)]]) {
            throw new \RuntimeException('Large settings log must remain an email attachment.');
        }

        file_put_contents($path, 'log content');
        $mail->sendResult = false;
        try {
            send_settings_log_email($mail, $config, $path, '2026-12-19');
            throw new \RuntimeException('A mail delivery failure must be reported.');
        } catch (\RuntimeException $error) {
            if ($error->getMessage() !== 'PHPMailer did not send the settings log.') {
                throw $error;
            }
        }
    } finally {
        unlink($path);
        rmdir($dir);
    }

    $dir = sys_get_temp_dir() . '/wind-lantern-digest-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    try {
        file_put_contents("$dir/settings-2026-03-07.jsonl", "old\n");
        file_put_contents("$dir/settings-2026-03-08.jsonl", "today\n");
        $now = new \DateTimeImmutable('2026-03-08T13:00:00+00:00');
        $sent = [];
        $send = function (string $path, string $date) use (&$sent): void { $sent[] = [$path, $date]; };
        email_pending_settings_logs($dir, $now, $send);
        email_pending_settings_logs($dir, $now, $send);
        if ($sent !== [["$dir/settings-2026-03-07.jsonl", '2026-03-07']]) {
            throw new \RuntimeException('Digest must send only unsent completed Eastern days.');
        }
        try {
            email_pending_settings_logs($dir, new \DateTimeImmutable('2026-03-09T13:00:00+00:00'), function (): void {
                throw new \RuntimeException('delivery failed');
            });
            throw new \RuntimeException('A failed digest must be reported.');
        } catch (\RuntimeException $error) {
            if ($error->getMessage() !== 'delivery failed') throw $error;
        }
        email_pending_settings_logs($dir, new \DateTimeImmutable('2026-03-09T13:00:00+00:00'), $send);
        if (count($sent) !== 2 || $sent[1][1] !== '2026-03-08') {
            throw new \RuntimeException('A failed digest must be retried.');
        }
    } finally {
        foreach (['settings-2026-03-07.jsonl', 'settings-2026-03-07.jsonl.sent', 'settings-2026-03-08.jsonl', 'settings-2026-03-08.jsonl.sent', '.digest.lock'] as $name) {
            if (file_exists("$dir/$name")) unlink("$dir/$name");
        }
        rmdir($dir);
    }
    echo "Settings mail tests passed.\n";
}
