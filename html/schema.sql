CREATE TABLE users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    email VARCHAR(254) NULL DEFAULT NULL,
    password_hash VARCHAR(255) NOT NULL,
    is_admin TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE lanterns (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    mac_address CHAR(12) NOT NULL UNIQUE,
    user_id INT UNSIGNED NOT NULL,
    address VARCHAR(1024) NOT NULL,
    settings_endpoint VARCHAR(1024) NOT NULL DEFAULT 'https://windlantern.wabitronics.com/lantern_checkin.php',
    settings_update_interval SMALLINT UNSIGNED NOT NULL DEFAULT 15 CHECK (settings_update_interval BETWEEN 1 AND 10080),
    lantern_brightness TINYINT UNSIGNED NOT NULL DEFAULT 100 CHECK (lantern_brightness BETWEEN 0 AND 100),
    night_brightness TINYINT UNSIGNED NOT NULL DEFAULT 10 CHECK (night_brightness BETWEEN 0 AND 100),
    night_start TINYINT UNSIGNED NOT NULL DEFAULT 22 CHECK (night_start BETWEEN 0 AND 23),
    night_end TINYINT UNSIGNED NOT NULL DEFAULT 8 CHECK (night_end BETWEEN 0 AND 23),
    color_temperature TINYINT NOT NULL DEFAULT 0,
    CONSTRAINT chk_lanterns_color_temperature CHECK (color_temperature BETWEEN -20 AND 20),
    flicker_intensity DECIMAL(4,2) NOT NULL DEFAULT 1.00,
    fast_update_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
    fast_update_request VARCHAR(64) NULL DEFAULT NULL,
    settings_revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
    reported_revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reported_status VARCHAR(16) NULL DEFAULT NULL,
    last_poll_seconds INT UNSIGNED NULL DEFAULT NULL,
    last_checkin TIMESTAMP NULL DEFAULT NULL,
    firmware_version VARCHAR(32) NULL DEFAULT NULL,
    update_firmware TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT lanterns_user_fk FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT chk_lanterns_flicker_intensity CHECK (flicker_intensity BETWEEN 0 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;