-- CulturaETS migration 0038 — transparency / social-reporting data items (selectable, privacy-aware).
CREATE TABLE IF NOT EXISTS `ct_transparency_items` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `section` VARCHAR(60) NOT NULL,
  `item_key` VARCHAR(120) NOT NULL,
  `label` VARCHAR(255) NULL,
  `value_json` TEXT NULL,
  `publishable` TINYINT(1) NOT NULL DEFAULT 0,
  `contains_pii` TINYINT(1) NOT NULL DEFAULT 0,
  `ai_draft` TEXT NULL,
  `ai_generated` TINYINT(1) NOT NULL DEFAULT 0,
  `updated_by` VARCHAR(190) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_transp` (`org_id`, `section`, `item_key`),
  KEY `idx_ct_transp_org` (`org_id`, `publishable`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
