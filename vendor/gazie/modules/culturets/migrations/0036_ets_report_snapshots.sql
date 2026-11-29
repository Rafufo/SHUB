-- CulturaETS migration 0036 — frozen ETS report snapshots (immutable; ledger is never mutated).
CREATE TABLE IF NOT EXISTS `ct_ets_report_snapshots` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `schema_code` VARCHAR(60) NOT NULL,
  `schema_version` INT NOT NULL,
  `period_from` DATE NOT NULL,
  `period_to` DATE NOT NULL,
  `computed_json` MEDIUMTEXT NOT NULL,
  `checksum` CHAR(64) NOT NULL,
  `frozen_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_ets_snap` (`org_id`, `schema_code`, `period_to`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
