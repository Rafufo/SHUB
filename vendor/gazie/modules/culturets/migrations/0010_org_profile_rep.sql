-- CulturaETS migration 0010 — organization profile (tenant-scoped) + representative history.
CREATE TABLE IF NOT EXISTS `ct_org_profile` (
  `org_id` INT NOT NULL,
  `denominazione` VARCHAR(255) NULL,
  `cf` VARCHAR(16) NULL,
  `piva` VARCHAR(16) NULL,
  `tipologia` VARCHAR(64) NULL,
  `natura_giuridica` VARCHAR(64) NULL,
  `sede` VARCHAR(255) NULL,
  `pec` VARCHAR(190) NULL,
  `email` VARCHAR(190) NULL,
  `telefono` VARCHAR(40) NULL,
  `sito` VARCHAR(190) NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_representatives` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `full_name` VARCHAR(190) NOT NULL,
  `role` VARCHAR(64) NOT NULL,
  `effective_date` DATE NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_rep_org` (`org_id`),
  KEY `idx_ct_rep_eff` (`org_id`, `effective_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
