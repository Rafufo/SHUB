-- CulturaETS migration 0060 — Z39.50/SBN search attempts with retained raw responses.
CREATE TABLE IF NOT EXISTS `ct_z3950_searches` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `query_type` VARCHAR(12) NOT NULL,
  `query_value` VARCHAR(255) NOT NULL,
  `endpoint` VARCHAR(190) NULL,
  `status` VARCHAR(12) NOT NULL,
  `result_count` INT NOT NULL DEFAULT 0,
  `raw_response` MEDIUMTEXT NULL,
  `error` VARCHAR(120) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_z3950_org` (`org_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
