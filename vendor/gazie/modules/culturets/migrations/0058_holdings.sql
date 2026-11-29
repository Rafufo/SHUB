-- CulturaETS migration 0058 — library holdings/copies (separate from bibliographic record).
CREATE TABLE IF NOT EXISTS `ct_holdings` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `record_id` INT NOT NULL,
  `inventory_no` VARCHAR(80) NOT NULL,
  `location` VARCHAR(190) NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'AVAILABLE',
  `acquisition_date` DATE NULL,
  `notes` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_holding_inv` (`org_id`, `inventory_no`),
  KEY `idx_ct_holding_rec` (`org_id`, `record_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
