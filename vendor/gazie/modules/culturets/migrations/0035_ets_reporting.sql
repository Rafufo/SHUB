-- CulturaETS migration 0035 — ETS report schema (versioned, global) + account mapping (tenant).
-- Mapping links GAzie ledger accounts to report lines; it stores NO amounts (ledger stays source).
CREATE TABLE IF NOT EXISTS `ct_ets_report_schemas` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(60) NOT NULL,
  `version` INT NOT NULL DEFAULT 1,
  `title` VARCHAR(255) NULL,
  `lines` TEXT NOT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_ets_schema` (`code`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_ets_account_mappings` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `schema_code` VARCHAR(60) NOT NULL,
  `schema_version` INT NOT NULL,
  `account_code` INT NOT NULL,
  `line_code` VARCHAR(60) NOT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_ets_map` (`org_id`, `schema_code`, `schema_version`, `account_code`),
  KEY `idx_ct_ets_map_org` (`org_id`, `schema_code`, `schema_version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
