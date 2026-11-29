-- CulturaETS migration 0052 — rights/licensing on assets or catalog records (publication gate).
CREATE TABLE IF NOT EXISTS `ct_rights` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `subject_type` VARCHAR(12) NOT NULL,
  `subject_id` INT NOT NULL,
  `rights_holder` VARCHAR(190) NOT NULL,
  `license` VARCHAR(120) NULL,
  `valid_from` DATE NULL,
  `valid_to` DATE NULL,
  `restrictions` TEXT NULL,
  `source_document_version_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_rights_subj` (`org_id`, `subject_type`, `subject_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
