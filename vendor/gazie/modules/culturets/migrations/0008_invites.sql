-- CulturaETS migration 0008 — invitations (hashed, expiring tokens; reserve a slot while pending).
CREATE TABLE IF NOT EXISTS `ct_invites` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `role` VARCHAR(32) NOT NULL DEFAULT 'READ_ONLY',
  `token_hash` CHAR(64) NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
  `expires_at` DATETIME NOT NULL,
  `accepted_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_invite_token` (`token_hash`),
  KEY `idx_ct_invite_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
