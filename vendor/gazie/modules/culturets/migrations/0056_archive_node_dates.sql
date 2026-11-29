-- CulturaETS migration 0056 — extent dates on archival nodes (for date-range search).
ALTER TABLE `ct_archival_nodes` ADD COLUMN `date_start` DATE NULL AFTER `title`;
ALTER TABLE `ct_archival_nodes` ADD COLUMN `date_end` DATE NULL AFTER `date_start`;
