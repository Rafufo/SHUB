-- CulturaETS migration 0016 — organization facts (extraction vs confirmed, versioned history).
CREATE TABLE IF NOT EXISTS `ct_facts` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `fact_key` VARCHAR(64) NOT NULL,
  `value_json` LONGTEXT NULL,
  `normalized_value` VARCHAR(255) NULL,
  `source_type` VARCHAR(32) NOT NULL,
  `source_document_version_id` INT NULL,
  `source_external_reference` VARCHAR(190) NULL,
  `valid_from` DATETIME NULL,
  `valid_to` DATETIME NULL,
  `observed_at` DATETIME NOT NULL,
  `confidence` DOUBLE NULL,
  `confirmed_at` DATETIME NULL,
  `confirmed_by` VARCHAR(190) NULL,
  `supersedes_fact_id` INT NULL,
  `is_current` TINYINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_facts_key` (`org_id`, `fact_key`),
  KEY `idx_ct_facts_current` (`org_id`, `is_current`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
