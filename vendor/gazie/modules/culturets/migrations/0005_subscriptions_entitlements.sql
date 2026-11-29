-- CulturaETS migration 0005 — local subscription projection + entitlements.
-- Authorization reads these local tables; no Stripe call is made per request.

CREATE TABLE IF NOT EXISTS `ct_subscriptions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `billing_customer_id` VARCHAR(64) NULL,
  `subscription_id` VARCHAR(64) NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'incomplete',
  `current_period_end` DATETIME NULL,
  `cancel_at_period_end` TINYINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_sub_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_entitlements` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `code` VARCHAR(32) NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'active',
  `starts_at` DATETIME NULL,
  `ends_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_ent` (`org_id`, `code`),
  KEY `idx_ct_ent_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
