-- CulturaETS migration 0045 — data-driven cataloguing schema engine (versioned) + generic values.
CREATE TABLE IF NOT EXISTS `ct_catalog_schemas` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(60) NOT NULL,
  `version` INT NOT NULL DEFAULT 1,
  `title` VARCHAR(255) NULL,
  `definition` MEDIUMTEXT NOT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_catschema` (`code`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_catalog_field_values` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `record_id` INT NOT NULL,
  `field_code` VARCHAR(60) NOT NULL,
  `ordinal` INT NOT NULL DEFAULT 0,
  `value` TEXT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_catval` (`org_id`, `record_id`, `field_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
