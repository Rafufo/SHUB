-- CulturaETS migration 0023 — projects (ETS/cultura). Optional link to a GAzie commessa/cdc
-- (gazie_commessa_id) so cost/ricavo tracking reuses the native ledger instead of duplicating it.
CREATE TABLE IF NOT EXISTS `ct_projects` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `description` TEXT NULL,
  `period_start` DATE NULL,
  `period_end` DATE NULL,
  `responsible` VARCHAR(190) NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'PLANNED',
  `budget` DECIMAL(13,2) NULL,
  `funder` VARCHAR(255) NULL,
  `gazie_commessa_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_projects_org` (`org_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
