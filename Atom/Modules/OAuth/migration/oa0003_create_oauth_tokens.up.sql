CREATE TABLE IF NOT EXISTS `{{prefix}}oauth_tokens` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `token_hash` VARCHAR(64) NOT NULL UNIQUE,
    `token_type` VARCHAR(24) NOT NULL,
    `user_id` VARCHAR(64) NOT NULL,
    `client_id` VARCHAR(120) NOT NULL,
    `scopes` TEXT NOT NULL,
    `expires_at` BIGINT NOT NULL,
    `revoked` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin;
