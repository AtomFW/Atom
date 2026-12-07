ALTER TABLE `{{prefix}}connections_banned`
    DROP KEY `{{prefix}}cb_user_id`,
    DROP KEY `{{prefix}}ux_entity`,
    DROP KEY `{{prefix}}ix_expires_at`,
    DROP KEY `{{prefix}}ix_banned_at`,
    DROP KEY `{{prefix}}ix_is_bot_reason`,
    DROP KEY `{{prefix}}connections_banned_ibfk_2`;
