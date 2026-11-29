-- CulturaETS migration 0014 — document classification metadata on versions.
ALTER TABLE `ct_document_versions` ADD COLUMN `class_source` VARCHAR(16) NULL;
ALTER TABLE `ct_document_versions` ADD COLUMN `class_confidence` DOUBLE NULL;
