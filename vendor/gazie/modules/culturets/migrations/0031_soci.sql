-- CulturaETS migration 0031 — soci/memberships. References an EXISTING anagrafica (person_ref);
-- no person master data is duplicated here. Membership lifecycle is period-based (history).
CREATE TABLE IF NOT EXISTS `ct_soci` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `person_ref` INT NOT NULL,
  `category` VARCHAR(60) NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'REQUESTED',
  `requested_at` DATE NULL,
  `admitted_at` DATE NULL,
  `ended_at` DATE NULL,
  `fee_plan` VARCHAR(60) NULL,
  `voting_eligible` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_soci_org` (`org_id`, `status`),
  KEY `idx_ct_soci_person` (`org_id`, `person_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
