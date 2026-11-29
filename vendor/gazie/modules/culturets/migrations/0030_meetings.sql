-- CulturaETS migration 0030 — governance meetings, attendance, proxies, resolutions, minutes.
CREATE TABLE IF NOT EXISTS `ct_gov_meetings` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `body_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `meeting_date` DATE NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'SCHEDULED',
  `minutes_document_version_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_meet_org` (`org_id`, `body_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_gov_attendance` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `meeting_id` INT NOT NULL,
  `person_name` VARCHAR(190) NOT NULL,
  `present` TINYINT(1) NOT NULL DEFAULT 1,
  `proxy_to` VARCHAR(190) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_att_meet` (`org_id`, `meeting_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_gov_resolutions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `meeting_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `text` TEXT NULL,
  `votes_for` INT NOT NULL DEFAULT 0,
  `votes_against` INT NOT NULL DEFAULT 0,
  `votes_abstain` INT NOT NULL DEFAULT 0,
  `outcome` VARCHAR(16) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_res_meet` (`org_id`, `meeting_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
