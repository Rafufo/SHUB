-- CulturaETS migration 0011 — organization documents with immutable versions.
CREATE TABLE IF NOT EXISTS `ct_documents` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `doc_key` VARCHAR(120) NOT NULL,
  `doc_type` VARCHAR(40) NULL,
  `current_version_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_doc` (`org_id`, `doc_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_document_versions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `document_id` INT NOT NULL,
  `version_no` INT NOT NULL,
  `original_filename` VARCHAR(255) NULL,
  `safe_filename` VARCHAR(255) NOT NULL,
  `stored_path` VARCHAR(500) NOT NULL,
  `mime` VARCHAR(100) NULL,
  `size` BIGINT NOT NULL DEFAULT 0,
  `sha256` CHAR(64) NOT NULL,
  `doc_type` VARCHAR(40) NULL,
  `processing_status` VARCHAR(24) NOT NULL DEFAULT 'uploaded',
  `uploaded_by` VARCHAR(190) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_docver_doc` (`document_id`),
  KEY `idx_ct_docver_sha` (`sha256`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
