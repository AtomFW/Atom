ALTER TABLE `{{prefix}}servers`
    DROP KEY `{{prefix}}ux_server_uuid`,
    DROP KEY `{{prefix}}at_user_id`,
    DROP KEY `{{prefix}}ix_ip_address`,
    DROP KEY `{{prefix}}ix_provider_active`,
    DROP KEY `{{prefix}}ix_role_environment`,
    DROP KEY `{{prefix}}ix_last_online`,
    DROP KEY `{{prefix}}ix_updated_at`;
