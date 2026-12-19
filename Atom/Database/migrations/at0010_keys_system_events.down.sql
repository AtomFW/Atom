ALTER TABLE `{{prefix}}system_events`
    DROP KEY `{{prefix}}idx_event_time`,
    DROP KEY `{{prefix}}idx_event_type`,
    DROP KEY `{{prefix}}idx_severity`,
    DROP KEY `{{prefix}}idx_entity`,
    DROP KEY `{{prefix}}idx_actor`,
    DROP KEY `{{prefix}}idx_server_event`,
    DROP KEY `{{prefix}}idx_event_time_type`;
