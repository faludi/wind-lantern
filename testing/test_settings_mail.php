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

        public function isSMTP(): void { $this->smtp = true; }
        public function setFrom(string $address, string $name): void { $this->from = [$address, $name]; }
        public function addAddress(string $address): void { $this->recipients[] = $address; }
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
    $email = ['subject' => 'Settings update', 'body' => "Owner: Test\nBrightness: 10 -> 20"];
    send_settings_update_email($mail, $config, $email);

    if (!$mail->smtp || !$mail->SMTPAuth || !$mail->sent
        || $mail->Host !== $config['host'] || $mail->Port !== $config['port']
        || $mail->SMTPSecure !== $config['encryption']
        || $mail->Username !== $config['username'] || $mail->Password !== $config['password']
        || $mail->from !== ['windlantern@faludi.com', 'Wind Lantern']
        || $mail->recipients !== ['rob@faludi.com']
        || $mail->CharSet !== 'UTF-8' || $mail->Subject !== $email['subject']
        || $mail->Body !== $email['body']) {
        throw new \RuntimeException('Settings notification was not configured correctly.');
    }

    $mail->sendResult = false;
    try {
        send_settings_update_email($mail, $config, $email);
        throw new \RuntimeException('A mail delivery failure must be reported.');
    } catch (\RuntimeException $error) {
        if ($error->getMessage() !== 'PHPMailer did not send the settings notification.') {
            throw $error;
        }
    }
    echo "Settings mail tests passed.\n";
}
