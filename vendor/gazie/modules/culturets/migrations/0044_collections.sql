-- CulturaETS migration 0044 — museum collections + catalog records (draft workflow).
CREATE TABLE IF NOT EXISTS `ct_collections` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `description` TEXT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_coll_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_catalog_records` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `collection_id` INT NOT NULL,
  `inventory_no` VARCHAR(80) NULL,
  `title` VARCHAR(255) NULL,
  `object_type` VARCHAR(80) NULL,
  `description` TEXT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'DRAFT',
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_cat_org` (`org_id`, `collection_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
