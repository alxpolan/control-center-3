CREATE TABLE IF NOT EXISTS `codespace_uploads` (
    `token_hash` char(64) NOT NULL,
    `codespace_id` int(11) NOT NULL,
    `user_id` int(11) NOT NULL,
    `replace_files` tinyint(1) NOT NULL DEFAULT 0,
    `deploy` tinyint(1) NOT NULL DEFAULT 0,
    `message` varchar(255) NOT NULL DEFAULT '',
    `expires_at` int(10) unsigned NOT NULL,
    `used_at` int(10) unsigned DEFAULT NULL,
    PRIMARY KEY (`token_hash`),
    KEY `idx_expires` (`expires_at`)
);
