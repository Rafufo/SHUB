-- CulturaETS migration 0012 — extracted per-page text + OCR-needed decision.
CREATE TABLE IF NOT EXISTS `ct_document_text` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `version_id` INT NOT NULL,
  `page_no` INT NOT NULL,
  `char_count` INT NOT NULL DEFAULT 0,
  `text` LONGTEXT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_doctext_ver` (`version_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `ct_document_versions` ADD COLUMN `needs_ocr` TINYINT NULL;
ALTER TABLE `ct_document_versions` ADD COLUMN `text_chars` INT NULL;
