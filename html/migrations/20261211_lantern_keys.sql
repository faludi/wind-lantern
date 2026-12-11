-- Run once, before deploying the key-aware server. Only existing rows are
-- granted the temporary legacy exception; new rows use the schema defaults.
ALTER TABLE lanterns
    ADD COLUMN legacy_mac_checkin TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN key_download_allowed TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN key_revoked TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN key_hash CHAR(64) NULL DEFAULT NULL,
    ADD COLUMN pending_key_nonce CHAR(64) NULL DEFAULT NULL,
    ADD COLUMN revoked_pending_nonce CHAR(64) NULL DEFAULT NULL;

UPDATE lanterns SET legacy_mac_checkin = 1;
