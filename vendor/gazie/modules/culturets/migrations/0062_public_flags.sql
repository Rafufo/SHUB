-- CulturaETS migration 0062 — public visibility flags for projects and events (public API projection).
ALTER TABLE `ct_projects` ADD COLUMN `is_public` TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE `ct_events` ADD COLUMN `is_public` TINYINT(1) NOT NULL DEFAULT 0;
