-- CulturaETS migration 0013 — OCR attempt counter on document versions.
ALTER TABLE `ct_document_versions` ADD COLUMN `ocr_attempts` INT NOT NULL DEFAULT 0;
