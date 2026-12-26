CREATE TABLE IF NOT EXISTS `user_passkeys` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `user_id` int(11) NOT NULL,
    `user_handle` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `credential_hash` char(64) NOT NULL,
    `credential_id` varchar(1400) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `public_key` text NOT NULL,
    `sign_count` int(10) unsigned NOT NULL DEFAULT 0,
    `transports` varchar(255) NOT NULL DEFAULT '[]',
    `name` varchar(100) NOT NULL,
    `created_at` int(10) unsigned NOT NULL,
    `last_used_at` int(10) unsigned DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_credential` (`credential_hash`),
    KEY `idx_user` (`user_id`)
);

CREATE TABLE IF NOT EXISTS `passkey_challenges` (
    `challenge_hash` char(64) NOT NULL,
    `user_id` int(11) DEFAULT NULL,
    `expires_at` int(10) unsigned NOT NULL,
    PRIMARY KEY (`challenge_hash`),
    KEY `idx_expires` (`expires_at`)
);
