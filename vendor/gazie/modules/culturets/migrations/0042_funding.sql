-- CulturaETS migration 0042 — funding opportunities/applications (+documents/partners/project).
CREATE TABLE IF NOT EXISTS `ct_funding_opportunities` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `funder` VARCHAR(190) NULL,
  `deadline` DATE NULL,
  `requirements` TEXT NULL,
  `amount_available` DECIMAL(13,2) NULL,
  `cofinance_pct` DECIMAL(5,2) NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'OPEN',
  `source_url` VARCHAR(500) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_fund_opp_org` (`org_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_funding_applications` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `opportunity_id` INT NOT NULL,
  `project_id` INT NULL,
  `requested_amount` DECIMAL(13,2) NULL,
  `cofinance_amount` DECIMAL(13,2) NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'DRAFT',
  `submitted_at` DATE NULL,
  `decision_at` DATE NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_fund_app` (`org_id`, `opportunity_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_funding_app_documents` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `application_id` INT NOT NULL,
  `document_version_id` INT NOT NULL,
  `kind` VARCHAR(60) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_fund_doc` (`org_id`, `application_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_funding_app_partners` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `application_id` INT NOT NULL,
  `partner_ref` INT NOT NULL,
  `role` VARCHAR(60) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_fund_partner` (`org_id`, `application_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
