CREATE TABLE IF NOT EXISTS `app_users` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `project_id` varchar(255) NOT NULL,
    `email` varchar(255) NOT NULL,
    `password_hash` varchar(255) NOT NULL,
    `display_name` varchar(255) DEFAULT NULL,
    `role` varchar(50) NOT NULL DEFAULT 'member',
    `status` ENUM('active','disabled') NOT NULL DEFAULT 'active',
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_project_email` (`project_id`, `email`)
);
