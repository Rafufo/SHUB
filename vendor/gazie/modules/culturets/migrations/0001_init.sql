-- CulturaETS migration 0001 — platform baseline (no business feature).
-- Cross-organization platform tables use a flat "ct_" prefix (not company-id prefixed).
-- All statements are idempotent (IF NOT EXISTS / INSERT IGNORE) so a direct re-apply is safe.

CREATE TABLE IF NOT EXISTS `ct_setting` (
  `skey` VARCHAR(64) NOT NULL,
  `svalue` TEXT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `ct_setting` (`skey`, `svalue`) VALUES ('culturets_installed', '1');
