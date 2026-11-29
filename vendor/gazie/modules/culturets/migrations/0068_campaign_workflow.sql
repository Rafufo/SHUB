-- CulturaETS migration 0068 — campaign approval workflow fields.
ALTER TABLE `ct_reputation_campaigns` ADD COLUMN `scheduled_at` DATETIME NULL;
ALTER TABLE `ct_reputation_campaigns` ADD COLUMN `published_at` DATETIME NULL;
ALTER TABLE `ct_reputation_campaigns` ADD COLUMN `results` TEXT NULL;
ALTER TABLE `ct_reputation_campaigns` ADD COLUMN `reviewed_by` VARCHAR(190) NULL;
ALTER TABLE `ct_reputation_campaigns` ADD COLUMN `approved_by` VARCHAR(190) NULL;
