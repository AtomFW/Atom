CREATE TABLE IF NOT EXISTS `{{prefix}}atom_exchange_peers` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `node_id` VARCHAR(120) NOT NULL UNIQUE,
    `endpoint_url` VARCHAR(512) NOT NULL,
    `public_key_hex` VARCHAR(128) NOT NULL,
    `key_id` VARCHAR(64) NOT NULL DEFAULT 'atmx-k1',
    `is_trusted` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `last_seen_at` VARCHAR(32) DEFAULT NULL,
    `created_at` VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin;
