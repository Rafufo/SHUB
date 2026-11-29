-- CulturaETS migration 0032 — volunteers: profile (person_ref), insurance history, hours, reimbursements.
CREATE TABLE IF NOT EXISTS `ct_volunteers` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `person_ref` INT NOT NULL,
  `occasional` TINYINT(1) NOT NULL DEFAULT 0,
  `start_date` DATE NULL,
  `end_date` DATE NULL,
  `skills` TEXT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_vol_org` (`org_id`, `person_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_volunteer_insurance` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `volunteer_id` INT NOT NULL,
  `policy_no` VARCHAR(80) NULL,
  `insurer` VARCHAR(190) NULL,
  `valid_from` DATE NOT NULL,
  `valid_to` DATE NOT NULL,
  `document_version_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_vol_ins` (`org_id`, `volunteer_id`, `valid_to`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_volunteer_hours` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `volunteer_id` INT NOT NULL,
  `activity_date` DATE NOT NULL,
  `hours` DECIMAL(7,2) NOT NULL,
  `project_id` INT NULL,
  `event_id` INT NULL,
  `note` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_vol_hours` (`org_id`, `volunteer_id`, `activity_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_volunteer_reimbursements` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `volunteer_id` INT NOT NULL,
  `request_date` DATE NOT NULL,
  `amount` DECIMAL(11,2) NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'REQUESTED',
  `project_id` INT NULL,
  `event_id` INT NULL,
  `note` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_vol_reimb` (`org_id`, `volunteer_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
