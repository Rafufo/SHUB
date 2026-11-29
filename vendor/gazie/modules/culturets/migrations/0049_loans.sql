-- CulturaETS migration 0049 — loans + condition reports (out/in).
CREATE TABLE IF NOT EXISTS `ct_loans` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `record_id` INT NOT NULL,
  `borrower` VARCHAR(190) NOT NULL,
  `out_date` DATE NULL,
  `due_date` DATE NULL,
  `in_date` DATE NULL,
  `insurance_value` DECIMAL(13,2) NULL,
  `insurance_policy` VARCHAR(120) NULL,
  `contract_document_version_id` INT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'REQUESTED',
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_loan_org` (`org_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_condition_reports` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `loan_id` INT NOT NULL,
  `phase` VARCHAR(8) NOT NULL,
  `report_date` DATE NOT NULL,
  `condition_summary` TEXT NULL,
  `document_version_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_condrep` (`org_id`, `loan_id`, `phase`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
