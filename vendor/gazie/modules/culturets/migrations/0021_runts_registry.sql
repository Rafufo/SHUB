-- CulturaETS migration 0021 — RUNTS local registry (current) + staging, CF-indexed.
CREATE TABLE IF NOT EXISTS `ct_runts_registry` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `codice_fiscale` VARCHAR(16) NOT NULL,
  `denominazione` VARCHAR(255) NULL,
  `sezione` VARCHAR(64) NULL,
  `numero_repertorio` VARCHAR(64) NULL,
  `data_iscrizione` VARCHAR(32) NULL,
  `dataset_checksum` CHAR(64) NULL,
  `imported_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_runts_cf` (`codice_fiscale`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_runts_staging` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `codice_fiscale` VARCHAR(16) NOT NULL,
  `denominazione` VARCHAR(255) NULL,
  `sezione` VARCHAR(64) NULL,
  `numero_repertorio` VARCHAR(64) NULL,
  `data_iscrizione` VARCHAR(32) NULL,
  `dataset_checksum` CHAR(64) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_runts_stg_cf` (`codice_fiscale`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
