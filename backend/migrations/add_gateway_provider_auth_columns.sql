-- Lets the gateway resolve external-provider auth (header/query key injection) from the DB
-- instead of a hardcoded PROVIDERS map in backend/gateway/server.js, so registering a new
-- provider never requires editing gateway code or touching the server.
ALTER TABLE `cms_apis`
  ADD COLUMN IF NOT EXISTS `auth_type` ENUM('header', 'query') NULL,
  ADD COLUMN IF NOT EXISTS `auth_header_name` VARCHAR(100) NULL,
  ADD COLUMN IF NOT EXISTS `auth_scheme` VARCHAR(50) NULL,
  ADD COLUMN IF NOT EXISTS `extra_headers` TEXT NULL,
  ADD COLUMN IF NOT EXISTS `central_key_enc` TEXT NULL;
