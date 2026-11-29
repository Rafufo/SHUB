-- CulturaETS migration 0029 — ETS governance: bodies, mandates, offices/appointments (effective-dated).
CREATE TABLE IF NOT EXISTS `ct_gov_bodies` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `body_type` VARCHAR(60) NULL,
  `effective_from` DATE NOT NULL,
  `effective_to` DATE NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_gov_body_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_gov_mandates` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `body_id` INT NOT NULL,
  `label` VARCHAR(120) NULL,
  `start_date` DATE NOT NULL,
  `end_date` DATE NULL,
  `document_version_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_gov_mandate` (`org_id`, `body_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_gov_appointments` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `body_id` INT NOT NULL,
  `mandate_id` INT NULL,
  `office` VARCHAR(120) NOT NULL,
  `person_name` VARCHAR(190) NOT NULL,
  `effective_from` DATE NOT NULL,
  `effective_to` DATE NULL,
  `document_version_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_gov_app` (`org_id`, `body_id`, `effective_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
