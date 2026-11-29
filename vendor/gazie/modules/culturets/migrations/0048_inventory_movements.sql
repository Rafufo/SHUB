-- CulturaETS migration 0048 — locations + immutable movement history for catalog records.
CREATE TABLE IF NOT EXISTS `ct_locations` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `name` VARCHAR(190) NOT NULL,
  `kind` VARCHAR(24) NOT NULL DEFAULT 'STORAGE',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_loc_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_movements` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `record_id` INT NOT NULL,
  `from_location_id` INT NULL,
  `to_location_id` INT NOT NULL,
  `movement_type` VARCHAR(24) NOT NULL DEFAULT 'INTERNAL',
  `moved_at` DATE NOT NULL,
  `reason` VARCHAR(255) NULL,
  `operator` VARCHAR(190) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_mov_rec` (`org_id`, `record_id`, `moved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
