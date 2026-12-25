CREATE TABLE IF NOT EXISTS `mcp_oauth_clients` (
    `client_id` varchar(64) NOT NULL,
    `project_id` varchar(255) NOT NULL,
    `origin` varchar(255) NOT NULL,
    `server_name` varchar(120) NOT NULL,
    `client_name` varchar(120) NOT NULL,
    `redirect_uris` text NOT NULL,
    `created_at` int(10) unsigned NOT NULL,
    PRIMARY KEY (`client_id`),
    KEY `idx_origin_created` (`origin`, `created_at`)
);

CREATE TABLE IF NOT EXISTS `mcp_oauth_codes` (
    `code_hash` char(64) NOT NULL,
    `client_id` varchar(64) NOT NULL,
    `user_id` int(11) NOT NULL,
    `redirect_uri` text NOT NULL,
    `code_challenge` varchar(128) NOT NULL,
    `expires_at` int(10) unsigned NOT NULL,
    PRIMARY KEY (`code_hash`),
    KEY `idx_expires` (`expires_at`)
);

CREATE TABLE IF NOT EXISTS `mcp_oauth_tokens` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `access_hash` char(64) NOT NULL,
    `refresh_hash` char(64) NOT NULL,
    `client_id` varchar(64) NOT NULL,
    `project_id` varchar(255) NOT NULL,
    `origin` varchar(255) NOT NULL,
    `user_id` int(11) NOT NULL,
    `access_expires_at` int(10) unsigned NOT NULL,
    `refresh_expires_at` int(10) unsigned NOT NULL,
    `created_at` int(10) unsigned NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_access` (`access_hash`),
    UNIQUE KEY `uniq_refresh` (`refresh_hash`),
    KEY `idx_refresh_expires` (`refresh_expires_at`)
);

CREATE TABLE IF NOT EXISTS `mcp_oauth_login_failures` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `ip` varchar(64) NOT NULL,
    `email` varchar(255) NOT NULL,
    `created_at` int(10) unsigned NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ip` (`ip`, `created_at`),
    KEY `idx_email` (`email`, `created_at`)
);
