-- Internal APIs (database, files, ...) are a project's own data backend, not a
-- scarce/costed third-party quota — the 100/min default meant for external
-- providers was throttling ordinary batch work (e.g. processing a backlog of
-- inbox messages). Raise the default and any existing subscriptions to match.
UPDATE `cms_apis` SET `rate_limit_default` = 1000 WHERE `source_type` = 'internal' AND `rate_limit_default` <= 100;

UPDATE `project_api_subscriptions` pas
JOIN `cms_apis` ca ON pas.api_id = ca.id
SET pas.rate_limit = 1000
WHERE ca.source_type = 'internal' AND pas.rate_limit <= 100;
