-- CulturaETS migration 0026 — immutable indicator measurements (append-only, with evidence).
CREATE TABLE IF NOT EXISTS `ct_measurements` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `indicator_id` INT NOT NULL,
  `activity_id` INT NULL,
  `measured_at` DATE NOT NULL,
  `value` DECIMAL(16,4) NOT NULL,
  `sample_size` INT NULL,
  `source` VARCHAR(255) NULL,
  `evidence_document_version_id` INT NULL,
  `collection_method` VARCHAR(255) NULL,
  `confidence` VARCHAR(16) NULL,
  `notes` TEXT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_meas_ind` (`org_id`, `indicator_id`, `measured_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
