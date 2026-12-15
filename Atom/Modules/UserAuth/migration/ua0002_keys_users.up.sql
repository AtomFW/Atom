ALTER TABLE `{{prefix}}users`
    ADD UNIQUE KEY `{{prefix}}ux_user_uuid` (`user_uuid`),
    ADD UNIQUE KEY `{{prefix}}ux_username` (`username`),
    ADD UNIQUE KEY `{{prefix}}ux_email` (`email`),
    ADD KEY `{{prefix}}idx_status` (`status_id`),
    ADD KEY `{{prefix}}idx_role` (`role_id`),
    ADD KEY `{{prefix}}idx_account_type` (`account_type_id`),
    ADD KEY `{{prefix}}idx_last_active` (`last_active_at` DESC),
    ADD KEY `{{prefix}}idx_last_login` (`last_login_at` DESC),
    ADD KEY `{{prefix}}idx_country` (`country`),
    ADD KEY `{{prefix}}idx_is_online` (`is_online`),
    ADD KEY `{{prefix}}idx_name` (`last_name`, `first_name`);
