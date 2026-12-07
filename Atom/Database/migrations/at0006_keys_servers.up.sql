ALTER TABLE `{{prefix}}servers`
    ADD UNIQUE KEY `{{prefix}}ux_server_uuid` (`server_uuid`),
    ADD UNIQUE KEY `{{prefix}}at_user_id` (`user_id`),
    ADD KEY `{{prefix}}ix_ip_address` (`ip_address`),
    ADD KEY `{{prefix}}ix_provider_active` (`provider_id`, `is_active`),
    ADD KEY `{{prefix}}ix_role_environment` (`server_role_id`, `environment_id`),
    ADD KEY `{{prefix}}ix_last_online` (`last_online_at`),
    ADD KEY `{{prefix}}ix_updated_at` (`updated_at` DESC);
