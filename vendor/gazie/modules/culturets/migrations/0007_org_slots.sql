-- CulturaETS migration 0007 — purchased extra user slots on the organization.
ALTER TABLE `ct_organizations` ADD COLUMN `purchased_slots` INT NOT NULL DEFAULT 0 AFTER `status`;
