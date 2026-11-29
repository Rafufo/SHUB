-- CulturaETS migration 0039 — cultural stakeholder roles/relations (effective-dated, on anagrafica).
CREATE TABLE IF NOT EXISTS `ct_stakeholder_roles` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `entity_ref` INT NOT NULL,
  `role` VARCHAR(60) NOT NULL,
  `relation_note` VARCHAR(255) NULL,
  `effective_from` DATE NOT NULL,
  `effective_to` DATE NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_stk_org` (`org_id`, `entity_ref`),
  KEY `idx_ct_stk_role` (`org_id`, `role`, `effective_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
