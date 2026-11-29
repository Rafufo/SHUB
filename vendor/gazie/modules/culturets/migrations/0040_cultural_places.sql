-- CulturaETS migration 0040 — cultural places + linked documents.
CREATE TABLE IF NOT EXISTS `ct_cultural_places` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `place_type` VARCHAR(60) NULL,
  `relationship` VARCHAR(16) NOT NULL DEFAULT 'OWNED',
  `address` VARCHAR(255) NULL,
  `city` VARCHAR(120) NULL,
  `description` TEXT NULL,
  `accessibility` TEXT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_place_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_place_documents` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `place_id` INT NOT NULL,
  `document_version_id` INT NOT NULL,
  `kind` VARCHAR(60) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_placedoc` (`org_id`, `place_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
