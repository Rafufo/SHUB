-- CulturaETS migration 0018 — versioned visura camerale snapshots (raw retained via document version).
CREATE TABLE IF NOT EXISTS `ct_visura_snapshots` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `source_document_version_id` INT NULL,
  `snapshot_no` INT NOT NULL,
  `data` LONGTEXT NULL,
  `confidence` DOUBLE NULL,
  `confirmed` TINYINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_visura_org` (`org_id`, `snapshot_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
