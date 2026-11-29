-- CulturaETS migration 0059 — library patrons + circulation (checkout/return/renew).
CREATE TABLE IF NOT EXISTS `ct_patrons` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `patron_ref` INT NULL,
  `name` VARCHAR(255) NULL,
  `card_no` VARCHAR(60) NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_patron_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_circulation_loans` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `holding_id` INT NOT NULL,
  `patron_id` INT NOT NULL,
  `checkout_date` DATE NOT NULL,
  `due_date` DATE NOT NULL,
  `return_date` DATE NULL,
  `renew_count` INT NOT NULL DEFAULT 0,
  `status` VARCHAR(12) NOT NULL DEFAULT 'OUT',
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_circ` (`org_id`, `holding_id`, `status`),
  KEY `idx_ct_circ_patron` (`org_id`, `patron_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
