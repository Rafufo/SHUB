-- CulturaETS migration 0067 — reputation strategy/campaign drafts (30/90 horizon, local AI, draft).
CREATE TABLE IF NOT EXISTS `ct_reputation_campaigns` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `horizon_days` INT NOT NULL,
  `body` MEDIUMTEXT NULL,
  `status` VARCHAR(12) NOT NULL DEFAULT 'DRAFT',
  `metrics_ref` TEXT NULL,
  `model` VARCHAR(80) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_rep_camp` (`org_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
