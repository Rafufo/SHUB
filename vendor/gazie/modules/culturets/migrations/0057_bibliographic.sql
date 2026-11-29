-- CulturaETS migration 0057 — library bibliographic records + authors (authority foundation).
CREATE TABLE IF NOT EXISTS `ct_biblio_records` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `subtitle` VARCHAR(255) NULL,
  `record_type` VARCHAR(24) NOT NULL DEFAULT 'BOOK',
  `language` VARCHAR(8) NULL,
  `publisher` VARCHAR(190) NULL,
  `pub_year` INT NULL,
  `isbn` VARCHAR(13) NULL,
  `issn` VARCHAR(9) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_biblio_org` (`org_id`),
  KEY `idx_ct_biblio_isbn` (`org_id`, `isbn`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_biblio_authors` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `record_id` INT NOT NULL,
  `author_ref` INT NULL,
  `name` VARCHAR(255) NULL,
  `role` VARCHAR(16) NOT NULL DEFAULT 'AUTHOR',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_biblio_auth` (`org_id`, `record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
