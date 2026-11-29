-- CulturaETS migration 0050 — conservation/restoration interventions on catalog records.
CREATE TABLE IF NOT EXISTS `ct_conservation_records` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `record_id` INT NOT NULL,
  `condition_before` TEXT NULL,
  `condition_after` TEXT NULL,
  `treatment` TEXT NULL,
  `provider` VARCHAR(190) NULL,
  `start_date` DATE NULL,
  `end_date` DATE NULL,
  `cost` DECIMAL(13,2) NULL,
  `document_version_id` INT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'PLANNED',
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_cons_rec` (`org_id`, `record_id`, `start_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
