-- The API (docs/api-spec.md): tokens that let a program or an AI agent act as
-- a person, the table that makes money-posting API calls safe to retry, and
-- two columns on the activity log saying how each action arrived.

-- activity_log.via / api_token_id: web (a page), api (a direct call to
-- www/api/), mcp (an AI agent, through www/mcp/), cron (a scheduled job or
-- command-line script); and which token, for api and mcp.
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_log' AND COLUMN_NAME = 'via');
SET @sql := IF(@has = 0,
  'ALTER TABLE activity_log
     ADD COLUMN via VARCHAR(10) NOT NULL DEFAULT ''web''
       COMMENT ''How the action arrived: web (a page), api (a direct call to www/api/), mcp (an AI agent, through www/mcp/), cron (a scheduled job or command-line script)'',
     ADD COLUMN api_token_id INT DEFAULT NULL
       COMMENT ''For api and mcp: the api_tokens row that was used (kept as a number so the log survives the token)'',
     ADD INDEX idx_al_via (via)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- A token belongs to a real user and can do what that user can do on the
-- site. Only its SHA-256 is stored. kind: header (sent as a Bearer header),
-- url (a "connector token", the only kind accepted in the MCP address, and
-- it must expire), oauth and app_session (reserved). scopes: '*' or a
-- space-separated list that narrows this one token.
CREATE TABLE IF NOT EXISTS api_tokens (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL COMMENT 'The account the token acts as',
  kind VARCHAR(20) NOT NULL DEFAULT 'header' COMMENT 'header | url | oauth | app_session',
  name VARCHAR(100) NOT NULL COMMENT 'What it is for, e.g. "Claude connector"',
  token_hash CHAR(64) NOT NULL COMMENT 'SHA-256 of the token; the token itself is never stored',
  scopes VARCHAR(1000) NOT NULL DEFAULT 'read',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME DEFAULT NULL,
  expires_at DATETIME DEFAULT NULL COMMENT 'NULL = no expiry',
  revoked_at DATETIME DEFAULT NULL,
  UNIQUE KEY uq_api_tokens_hash (token_hash),
  KEY idx_api_tokens_user (user_id),
  CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- The first answer to an API write that posts money, kept by the request_id
-- the caller made up, so a retry returns that answer and posts nothing.
CREATE TABLE IF NOT EXISTS api_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL COMMENT 'The caller; a request_id is unique per person',
  request_id VARCHAR(100) NOT NULL,
  endpoint VARCHAR(100) NOT NULL COMMENT 'e.g. billing/record_payment',
  params_hash CHAR(64) NOT NULL COMMENT 'SHA-256 of the parameters, so a reused id with different contents is refused',
  response_json LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_api_requests (user_id, request_id),
  CONSTRAINT fk_api_requests_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
