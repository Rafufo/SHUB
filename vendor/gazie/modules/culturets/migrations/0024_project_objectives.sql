-- CulturaETS migration 0024 — project objectives (output/outcome/impact).
CREATE TABLE IF NOT EXISTS `ct_project_objectives` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `project_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `description` TEXT NULL,
  `level` VARCHAR(16) NOT NULL,
  `baseline_description` TEXT NULL,
  `target_date` DATE NULL,
  `weight` DECIMAL(6,2) NULL,
  `strategic_objective` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_obj_project` (`org_id`, `project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
