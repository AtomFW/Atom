CREATE TABLE IF NOT EXISTS `{{prefix}}oauth_clients` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `client_id` VARCHAR(120) NOT NULL UNIQUE,
    `client_secret_hash` VARCHAR(255) DEFAULT NULL,
    `name` VARCHAR(160) NOT NULL,
    `redirect_uris` TEXT NOT NULL,
    `allowed_scopes` TEXT NOT NULL,
    `is_confidential` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `is_active` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin;
