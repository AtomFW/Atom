CREATE TABLE IF NOT EXISTS `{{prefix}}access_guard_rules` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `rule_type` VARCHAR(32) NOT NULL,
    `rule_value` VARCHAR(255) NOT NULL,
    `action` VARCHAR(16) NOT NULL DEFAULT 'block',
    `reason` VARCHAR(255) NOT NULL DEFAULT 'policy_block',
    `is_active` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `expires_at` VARCHAR(32) DEFAULT NULL,
    `created_at` VARCHAR(32) NOT NULL,
    KEY `idx_{{prefix}}access_guard_active_type` (`is_active`, `rule_type`, `rule_value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin;
