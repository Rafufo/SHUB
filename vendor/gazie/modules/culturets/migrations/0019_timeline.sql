-- CulturaETS migration 0019 — organization timeline events (from confirmed fact changes).
CREATE TABLE IF NOT EXISTS `ct_timeline_events` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `event_type` VARCHAR(48) NOT NULL,
  `field` VARCHAR(64) NULL,
  `old_value` VARCHAR(255) NULL,
  `new_value` VARCHAR(255) NULL,
  `source` VARCHAR(32) NULL,
  `source_document_version_id` INT NULL,
  `actor` VARCHAR(190) NULL,
  `occurred_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_timeline_org` (`org_id`, `occurred_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
