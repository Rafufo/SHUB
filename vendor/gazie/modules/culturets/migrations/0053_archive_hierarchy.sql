-- CulturaETS migration 0053 — archival hierarchy (fonds/series/subseries/file/item), self-referential.
CREATE TABLE IF NOT EXISTS `ct_archival_nodes` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `parent_id` INT NULL,
  `level` VARCHAR(12) NOT NULL,
  `code` VARCHAR(80) NULL,
  `title` VARCHAR(255) NOT NULL,
  `visibility` VARCHAR(12) NOT NULL DEFAULT 'INTERNAL',
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_arch_org` (`org_id`, `parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
