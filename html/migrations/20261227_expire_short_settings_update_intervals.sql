ALTER TABLE lanterns
    ADD COLUMN settings_last_changed_at BIGINT UNSIGNED NOT NULL DEFAULT 0;

UPDATE lanterns
SET settings_last_changed_at = UNIX_TIMESTAMP();
