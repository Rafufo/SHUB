-- CulturaETS migration 0003 — organization membership (users belonging to a tenant).
-- Maps a GAzie user (by user_name) to an organization with a preset role.
-- One user has at most one membership per organization (unique).

CREATE TABLE IF NOT EXISTS `ct_organization_users` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `gazie_user_name` VARCHAR(64) NOT NULL,
  `role` VARCHAR(32) NOT NULL DEFAULT 'READ_ONLY',
  `active` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_orguser` (`org_id`, `gazie_user_name`),
  KEY `idx_ct_orguser_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
