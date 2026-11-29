-- CulturaETS migration 0015 — structured extraction results per document version.
CREATE TABLE IF NOT EXISTS `ct_document_extractions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `version_id` INT NOT NULL,
  `doc_type` VARCHAR(40) NOT NULL,
  `schema_version` INT NOT NULL,
  `data` LONGTEXT NULL,
  `model` VARCHAR(64) NULL,
  `source` VARCHAR(16) NOT NULL DEFAULT 'ollama',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_extr_ver` (`version_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
