-- CulturaETS migration 0022 — per-organization RUNTS snapshots (observation history).
CREATE TABLE IF NOT EXISTS `ct_runts_snapshots` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `codice_fiscale` VARCHAR(16) NOT NULL,
  `status` VARCHAR(64) NULL,
  `section` VARCHAR(64) NULL,
  `repertoire` VARCHAR(64) NULL,
  `denomination` VARCHAR(255) NULL,
  `source_publication_date` VARCHAR(32) NULL,
  `retrieved_at` DATETIME NULL,
  `raw_row_hash` CHAR(64) NULL,
  `is_current` TINYINT(1) NOT NULL DEFAULT 1,
  `observed_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_runts_snap_org` (`org_id`, `is_current`),
  KEY `idx_ct_runts_snap_cf` (`codice_fiscale`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
