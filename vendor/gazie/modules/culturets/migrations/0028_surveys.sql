-- CulturaETS migration 0028 — survey templates, typed questions, T0/T1/T2 responses (privacy-safe).
CREATE TABLE IF NOT EXISTS `ct_survey_templates` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `description` TEXT NULL,
  `anonymous` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_survey_tpl_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_survey_questions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `template_id` INT NOT NULL,
  `code` VARCHAR(60) NULL,
  `text` VARCHAR(500) NOT NULL,
  `qtype` VARCHAR(16) NOT NULL,
  `options` TEXT NULL,
  `position` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_survey_q_tpl` (`org_id`, `template_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_survey_responses` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `template_id` INT NOT NULL,
  `project_id` INT NULL,
  `event_id` INT NULL,
  `moment` VARCHAR(4) NOT NULL,
  `respondent_ref` CHAR(64) NULL,
  `submitted_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_survey_resp` (`org_id`, `template_id`, `moment`),
  KEY `idx_ct_survey_resp_event` (`org_id`, `event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_survey_answers` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `response_id` INT NOT NULL,
  `question_id` INT NOT NULL,
  `value_num` DECIMAL(16,4) NULL,
  `value_text` TEXT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ct_survey_ans` (`org_id`, `response_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
