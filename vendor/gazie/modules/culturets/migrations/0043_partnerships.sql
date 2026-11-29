-- CulturaETS migration 0043 — sponsorship/partnership agreements (CRM reuse, cash/in-kind, renewal).
CREATE TABLE IF NOT EXISTS `ct_partnership_agreements` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `partner_ref` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `type` VARCHAR(16) NOT NULL DEFAULT 'PARTNERSHIP',
  `value_type` VARCHAR(16) NOT NULL DEFAULT 'CASH',
  `cash_value` DECIMAL(13,2) NOT NULL DEFAULT 0,
  `inkind_value` DECIMAL(13,2) NOT NULL DEFAULT 0,
  `inkind_description` VARCHAR(255) NULL,
  `project_id` INT NULL,
  `contract_document_version_id` INT NULL,
  `start_date` DATE NULL,
  `end_date` DATE NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'ACTIVE',
  `renewed_from_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_partn_org` (`org_id`, `status`, `end_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
