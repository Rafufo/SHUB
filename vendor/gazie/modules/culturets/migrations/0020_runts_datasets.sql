-- CulturaETS migration 0020 — RUNTS official datasets (platform-level, versioned).
CREATE TABLE IF NOT EXISTS `ct_runts_datasets` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `source_url` VARCHAR(500) NOT NULL,
  `publication_date` DATE NULL,
  `retrieved_at` DATETIME NOT NULL,
  `checksum` CHAR(64) NOT NULL,
  `stored_path` VARCHAR(500) NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'current',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_runts_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
