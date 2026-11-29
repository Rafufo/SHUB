-- CulturaETS migration 0055 — archival digital representations: LINKS to DAM assets (no binary here).
CREATE TABLE IF NOT EXISTS `ct_archival_representations` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `node_id` INT NOT NULL,
  `asset_id` INT NOT NULL,
  `role` VARCHAR(16) NOT NULL DEFAULT 'ACCESS',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_arch_repr` (`org_id`, `node_id`, `asset_id`),
  KEY `idx_ct_arch_repr` (`org_id`, `node_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
