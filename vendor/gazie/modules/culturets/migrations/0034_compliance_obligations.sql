-- CulturaETS migration 0034 — compliance obligations generated from regulatory rule versions.
CREATE TABLE IF NOT EXISTS `ct_compliance_obligations` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `rule_id` INT NOT NULL,
  `rule_code` VARCHAR(60) NOT NULL,
  `rule_version` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `due_at` DATE NULL,
  `responsible` VARCHAR(190) NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'OPEN',
  `evidence_document_version_id` INT NULL,
  `completion_at` DATE NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_oblig_org` (`org_id`, `status`, `due_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
