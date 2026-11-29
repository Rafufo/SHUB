-- CulturaETS migration 0061 — REST API tokens (hashed, scoped, tenant-bound) + rate counters.
CREATE TABLE IF NOT EXISTS `ct_api_tokens` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `scopes` TEXT NULL,
  `rate_limit_per_min` INT NOT NULL DEFAULT 120,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_used_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_api_token` (`token_hash`),
  KEY `idx_ct_api_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_api_rate_counters` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `token_id` INT NOT NULL,
  `window_minute` BIGINT NOT NULL,
  `count` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_api_rate` (`token_id`, `window_minute`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
