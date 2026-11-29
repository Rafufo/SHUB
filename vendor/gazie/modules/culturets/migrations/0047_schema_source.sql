-- CulturaETS migration 0047 — record the source/provenance of an imported cataloguing schema.
ALTER TABLE `ct_catalog_schemas` ADD COLUMN `source` VARCHAR(190) NULL AFTER `title`;
ALTER TABLE `ct_catalog_schemas` ADD COLUMN `source_url` VARCHAR(500) NULL AFTER `source`;
