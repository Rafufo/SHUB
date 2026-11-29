-- CulturaETS migration 0009 — persistent onboarding state per organization.
CREATE TABLE IF NOT EXISTS `ct_onboarding_states` (
  `org_id` INT NOT NULL,
  `current_step` VARCHAR(24) NOT NULL DEFAULT 'ENTE',
  `completed_steps` TEXT NULL,
  `data` LONGTEXT NULL,
  `completed` TINYINT NOT NULL DEFAULT 0,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
