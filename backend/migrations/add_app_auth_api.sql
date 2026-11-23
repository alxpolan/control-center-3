INSERT INTO `cms_apis` (`name`, `slug`, `description`, `icon`, `category`, `endpoint_base`, `documentation_url`, `source_type`)
SELECT 'App Auth API', 'appauth', 'End-user sign up, sign in and session verification for apps built in this project', 'key-outline', 'auth', '/v2/app-auth', '/docs/apis/appauth', 'internal'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `cms_apis` WHERE `slug` = 'appauth');
