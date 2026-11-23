-- Add Worker SDK to the CMS API catalog: a codespace helper for recurring
-- background work (no gateway calls, no key — just a documented pattern).
-- Idempotent: safe to run on installs that already have the slug.
INSERT INTO `cms_apis` (`name`, `slug`, `description`, `icon`, `category`, `endpoint_base`, `documentation_url`)
SELECT 'Worker SDK', 'worker', 'Run recurring background work (polling, syncing) in a codespace without writing your own HTTP server', 'repeat-outline', 'utility', '/sdk/worker', '/docs/apis/worker'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `cms_apis` WHERE `slug` = 'worker');
