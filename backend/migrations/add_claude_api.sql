-- Add Claude API to the CMS API catalog (1:1 with openai/gemini rows).
-- Idempotent: safe to run on installs that already have the slug.
INSERT INTO `cms_apis` (`name`, `slug`, `description`, `icon`, `category`, `endpoint_base`, `documentation_url`)
SELECT 'Claude API', 'claude', 'Anthropic Claude text, vision and tool use', 'bulb-outline', 'ai', '/sdk/claude', '/docs/apis/claude'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `cms_apis` WHERE `slug` = 'claude');
