-- CulturaETS migration 0063 — configurable public portal shell.
CREATE TABLE IF NOT EXISTS `ct_portal_config` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `sections` TEXT NULL,
  `profile` TEXT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_portal_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
