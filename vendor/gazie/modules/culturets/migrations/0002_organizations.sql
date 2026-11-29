-- CulturaETS migration 0002 — organization (tenant) mapped 1:1 to a GAzie company.
-- gazie_company_id is UNIQUE: one organization per GAzie company (ARCHITECTURE.md §4).

CREATE TABLE IF NOT EXISTS `ct_organizations` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(255) NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'onboarding',
  `gazie_company_id` INT NOT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_org_company` (`gazie_company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
