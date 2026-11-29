-- CulturaETS migration 0066 — local NLP results cache (sentiment/topics), model/version stored.
CREATE TABLE IF NOT EXISTS `ct_reputation_nlp` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `text_hash` CHAR(64) NOT NULL,
  `sentiment` VARCHAR(12) NOT NULL,
  `sentiment_score` DECIMAL(5,4) NULL,
  `topics` TEXT NULL,
  `model` VARCHAR(80) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_nlp` (`org_id`, `text_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
