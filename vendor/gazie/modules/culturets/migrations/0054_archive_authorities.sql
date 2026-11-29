-- CulturaETS migration 0054 — archival authorities/producers + producer links (effective-dated).
CREATE TABLE IF NOT EXISTS `ct_archival_authorities` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `entity_ref` INT NULL,
  `name` VARCHAR(255) NULL,
  `authority_type` VARCHAR(12) NOT NULL DEFAULT 'CORPORATE',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_auth_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_archival_producer_links` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `node_id` INT NOT NULL,
  `authority_id` INT NOT NULL,
  `relation_type` VARCHAR(16) NOT NULL DEFAULT 'PRODUCER',
  `effective_from` DATE NOT NULL,
  `effective_to` DATE NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_prodlink` (`org_id`, `node_id`, `effective_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
