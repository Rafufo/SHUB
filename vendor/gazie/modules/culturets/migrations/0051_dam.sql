-- CulturaETS migration 0051 — digital assets (originals/derivatives) with rights + access level.
CREATE TABLE IF NOT EXISTS `ct_dam_assets` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `record_id` INT NULL,
  `kind` VARCHAR(12) NOT NULL DEFAULT 'ORIGINAL',
  `parent_asset_id` INT NULL,
  `filename` VARCHAR(255) NOT NULL,
  `mime` VARCHAR(100) NULL,
  `sha256` CHAR(64) NOT NULL,
  `byte_size` BIGINT NOT NULL DEFAULT 0,
  `rights` TEXT NULL,
  `access_level` VARCHAR(12) NOT NULL DEFAULT 'INTERNAL',
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_dam_org` (`org_id`, `kind`),
  KEY `idx_ct_dam_parent` (`org_id`, `parent_asset_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
