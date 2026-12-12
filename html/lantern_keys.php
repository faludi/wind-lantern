<?php
declare(strict_types=1);

function lantern_key_secret(): string {
    $config = require dirname(__DIR__) . '/wind_lantern_db_config.php';
    $secret = $config['enrollment_secret'] ?? '';
    if (!is_string($secret) || !preg_match('/^[a-fA-F0-9]{64}$/', $secret)) {
        throw new RuntimeException('Lantern enrollment secret is not configured.');
    }
    return hex2bin($secret);
}

function lantern_pending_key(string $mac, string $nonce, string $secret): string {
    return hash_hmac('sha256', "wind-lantern-key\0" . $mac . "\0" . $nonce, $secret);
}

function lantern_authorization_key(): ?string {
    $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if ($authorization === '') return null;
    if (!preg_match('/^Bearer ([a-f0-9]{64})$/D', $authorization, $matches)) return '';
    return $matches[1];
}

function lantern_key_matches(?string $hash, ?string $key): bool {
    return $hash !== null && $key !== null && preg_match('/^[a-f0-9]{64}$/D', $key)
        && hash_equals($hash, hash('sha256', $key));
}

function lantern_checkin_auth(array $lantern, ?string $key): string {
    if ($key !== null) {
        if (!lantern_key_matches($lantern['key_hash'], $key)) {
            // After a reset, an unrecognized key is replaced the same way as a revoked one
            return $lantern['key_hash'] !== null && (int)$lantern['key_download_allowed'] === 1 ? 'revoked' : 'denied';
        }
        return (int)$lantern['key_revoked'] === 1 ? 'revoked' : 'allowed';
    }
    return (int)$lantern['legacy_mac_checkin'] === 1 && $lantern['key_hash'] === null
        ? 'allowed' : 'denied';
}

function lantern_lock(PDO $pdo, string $mac): ?array {
    $sql = 'SELECT * FROM lanterns WHERE mac_address = :mac AND is_active = 1';
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';
    $statement = $pdo->prepare($sql);
    $statement->execute(['mac' => $mac]);
    $lantern = $statement->fetch(PDO::FETCH_ASSOC);
    return $lantern === false ? null : $lantern;
}

function lantern_record_keyless_attempt(PDO $pdo, array $lantern): void {
    if ($lantern['key_hash'] === null || (int)$lantern['key_download_allowed'] === 1
        || (int)$lantern['key_revoked'] === 1) return;
    $statement = $pdo->prepare('UPDATE lanterns SET keyless_attempt_at = CURRENT_TIMESTAMP WHERE mac_address = :mac');
    $statement->execute(['mac' => $lantern['mac_address']]);
}

function lantern_request_key(PDO $pdo, string $mac, string $secret): ?string {
    $pdo->beginTransaction();
    try {
        $lantern = lantern_lock($pdo, $mac);
        if ($lantern === null || (int)$lantern['key_download_allowed'] !== 1) {
            if ($lantern !== null) lantern_record_keyless_attempt($pdo, $lantern);
            $pdo->commit();
            return null;
        }
        $nonce = $lantern['pending_key_nonce'];
        if ($nonce === null) {
            $nonce = bin2hex(random_bytes(32));
            $statement = $pdo->prepare('UPDATE lanterns SET pending_key_nonce = :nonce WHERE mac_address = :mac');
            $statement->execute(['nonce' => $nonce, 'mac' => $mac]);
        }
        $key = lantern_pending_key($mac, $nonce, $secret);
        $pdo->commit();
        return $key;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function lantern_confirm_key(PDO $pdo, string $mac, string $key, string $secret): string {
    $pdo->beginTransaction();
    try {
        $lantern = lantern_lock($pdo, $mac);
        $confirmed = 'denied';
        if ($lantern !== null && preg_match('/^[a-f0-9]{64}$/D', $key)) {
            if ((int)$lantern['key_download_allowed'] === 1 && $lantern['pending_key_nonce'] !== null
                && hash_equals(lantern_pending_key($mac, $lantern['pending_key_nonce'], $secret), $key)) {
                $statement = $pdo->prepare(
                    'UPDATE lanterns SET key_hash = :hash, pending_key_nonce = NULL, revoked_pending_nonce = NULL, key_download_allowed = 0, ' .
                    'key_revoked = 0, legacy_mac_checkin = 0, keyless_attempt_at = NULL WHERE mac_address = :mac'
                );
                $statement->execute(['hash' => hash('sha256', $key), 'mac' => $mac]);
                $confirmed = 'confirmed';
            } elseif (lantern_key_matches($lantern['key_hash'], $key)) {
                $confirmed = (int)$lantern['key_revoked'] === 0 ? 'confirmed' : 'revoked';
                if ($confirmed === 'confirmed' && $lantern['keyless_attempt_at'] !== null) {
                    $statement = $pdo->prepare('UPDATE lanterns SET keyless_attempt_at = NULL WHERE mac_address = :mac');
                    $statement->execute(['mac' => $mac]);
                }
            } elseif ($lantern['revoked_pending_nonce'] !== null
                && hash_equals(lantern_pending_key($mac, $lantern['revoked_pending_nonce'], $secret), $key)) {
                $confirmed = 'revoked';
            }
        }
        $pdo->commit();
        return $confirmed;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
