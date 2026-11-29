-- CulturaETS migration 0037 — fundraising campaigns + donations (donor references reused anagrafica).
CREATE TABLE IF NOT EXISTS `ct_fundraising_campaigns` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `goal_amount` DECIMAL(13,2) NULL,
  `cost` DECIMAL(13,2) NULL,
  `start_date` DATE NULL,
  `end_date` DATE NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'ACTIVE',
  `project_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_camp_org` (`org_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_donations` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `campaign_id` INT NOT NULL,
  `donor_ref` INT NULL,
  `amount` DECIMAL(13,2) NOT NULL,
  `donated_at` DATE NOT NULL,
  `method` VARCHAR(40) NULL,
  `note` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_don_camp` (`org_id`, `campaign_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
