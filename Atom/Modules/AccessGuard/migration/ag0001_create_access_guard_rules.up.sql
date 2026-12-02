CREATE TABLE IF NOT EXISTS `{{prefix}}access_guard_rules` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `rule_type` VARCHAR(32) NOT NULL,
    `rule_value` VARCHAR(255) NOT NULL,
    `action` VARCHAR(16) NOT NULL DEFAULT 'block',
    `reason` VARCHAR(255) NOT NULL DEFAULT 'policy_block',
    `is_active` INTEGER NOT NULL DEFAULT 1,
    `expires_at` VARCHAR(32) NULL,
    `created_at` VARCHAR(32) NOT NULL
);

CREATE INDEX IF NOT EXISTS `idx_{{prefix}}access_guard_active_type`
    ON `{{prefix}}access_guard_rules` (`is_active`, `rule_type`, `rule_value`);
