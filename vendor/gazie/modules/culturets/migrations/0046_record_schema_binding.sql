-- CulturaETS migration 0046 — bind a catalog record to a cataloguing schema version.
ALTER TABLE `ct_catalog_records` ADD COLUMN `schema_code` VARCHAR(60) NULL AFTER `collection_id`;
ALTER TABLE `ct_catalog_records` ADD COLUMN `schema_version` INT NULL AFTER `schema_code`;
