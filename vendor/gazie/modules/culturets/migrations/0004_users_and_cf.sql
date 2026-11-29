-- CulturaETS migration 0004 — SaaS account (ct_users) and organization fiscal code.
-- ct_users holds the registrant/owner account (email + modern password hash).
-- ct_organizations gains a unique fiscal code (CF) for duplicate detection.

CREATE TABLE IF NOT EXISTS `ct_users` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(190) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `full_name` VARCHAR(190) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `ct_organizations` ADD COLUMN `cf` VARCHAR(16) NULL AFTER `name`;
ALTER TABLE `ct_organizations` ADD UNIQUE INDEX `uq_ct_org_cf` (`cf`);
