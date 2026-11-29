-- CulturaETS migration 0065 — normalized reputation metric store (source/time/metric/value, dedupe).
CREATE TABLE IF NOT EXISTS `ct_reputation_metrics` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `source_id` INT NOT NULL,
  `metric` VARCHAR(40) NOT NULL,
  `observed_at` DATETIME NOT NULL,
  `value` DECIMAL(16,4) NOT NULL,
  `unit` VARCHAR(24) NULL,
  `external_ref` VARCHAR(190) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_rep_metric` (`org_id`, `source_id`, `metric`, `observed_at`),
  KEY `idx_ct_rep_metric` (`org_id`, `source_id`, `metric`, `observed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
