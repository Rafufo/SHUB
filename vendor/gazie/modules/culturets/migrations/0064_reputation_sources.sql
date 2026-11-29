-- CulturaETS migration 0064 — reputation add-on source connectors (secure credentials, sync status).
CREATE TABLE IF NOT EXISTS `ct_reputation_sources` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `source_type` VARCHAR(24) NOT NULL,
  `name` VARCHAR(190) NOT NULL,
  `config` TEXT NULL,
  `credential_enc` TEXT NULL,
  `sync_status` VARCHAR(12) NOT NULL DEFAULT 'IDLE',
  `last_sync_at` DATETIME NULL,
  `last_error` VARCHAR(255) NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_rep_src_org` (`org_id`, `source_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
