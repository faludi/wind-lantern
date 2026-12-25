-- Deploy the key-required PHP files before removing this column.
ALTER TABLE lanterns DROP COLUMN legacy_mac_checkin;
