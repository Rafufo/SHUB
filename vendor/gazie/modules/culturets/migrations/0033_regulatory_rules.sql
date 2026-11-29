-- CulturaETS migration 0033 — versioned regulatory rules (global catalog, not tenant-scoped).
-- Thresholds/conditions live here (structured), never hardcoded in controllers.
CREATE TABLE IF NOT EXISTS `ct_regulatory_rules` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(60) NOT NULL,
  `version` INT NOT NULL DEFAULT 1,
  `title` VARCHAR(255) NULL,
  `source` VARCHAR(190) NULL,
  `source_url` VARCHAR(500) NULL,
  `valid_from` DATE NOT NULL,
  `valid_to` DATE NULL,
  `conditions` TEXT NULL,
  `obligation_template` TEXT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_rule_code_ver` (`code`, `version`),
  KEY `idx_ct_rule_code` (`code`, `valid_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
