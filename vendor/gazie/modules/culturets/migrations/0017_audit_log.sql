-- CulturaETS migration 0017 — audit log (sensitive operations, ARCHITECTURE §13).
CREATE TABLE IF NOT EXISTS `ct_audit_log` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `actor` VARCHAR(190) NULL,
  `action` VARCHAR(64) NOT NULL,
  `entity_type` VARCHAR(48) NULL,
  `entity_id` VARCHAR(64) NULL,
  `before_json` LONGTEXT NULL,
  `after_json` LONGTEXT NULL,
  `source` VARCHAR(32) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_audit_org` (`org_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
