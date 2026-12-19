ALTER TABLE `{{prefix}}connections`
    ADD KEY `{{prefix}}idx_server_datetime` (`server_id`, `datetime` DESC),
    ADD KEY `{{prefix}}idx_datetime` (`datetime` DESC),
    ADD KEY `{{prefix}}idx_country` (`country`),
    ADD KEY `{{prefix}}idx_country_city` (`country`, `city`),
    ADD KEY `{{prefix}}idx_country_datetime` (`country`, `datetime` DESC),
    ADD KEY `{{prefix}}idx_ip` (`ip`),
    ADD KEY `{{prefix}}idx_unique_id` (`unique_id`),
    ADD KEY `{{prefix}}idx_browser_sec` (`browser_sec`),
    ADD KEY `{{prefix}}idx_user_agent` (`user_agent`(100)),
    ADD KEY `{{prefix}}idx_isp` (`isp`(50)),
    ADD KEY `{{prefix}}idx_lang` (`lang`),
    ADD KEY `{{prefix}}idx_region` (`region`),
    ADD SPATIAL KEY `{{prefix}}idx_coordinates` (`coordinates`);
