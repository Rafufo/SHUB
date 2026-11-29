-- CulturaETS migration 0041 — education activities + school/group bookings.
CREATE TABLE IF NOT EXISTS `ct_education_activities` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `target_audience` VARCHAR(120) NULL,
  `school_level` VARCHAR(60) NULL,
  `operator` VARCHAR(190) NULL,
  `materials` TEXT NULL,
  `event_id` INT NULL,
  `project_id` INT NULL,
  `survey_template_id` INT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_edu_org` (`org_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `ct_group_bookings` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `activity_id` INT NOT NULL,
  `group_name` VARCHAR(190) NOT NULL,
  `group_type` VARCHAR(16) NOT NULL DEFAULT 'SCHOOL',
  `contact_ref` INT NULL,
  `booking_date` DATE NOT NULL,
  `participants` INT NOT NULL DEFAULT 0,
  `status` VARCHAR(16) NOT NULL DEFAULT 'REQUESTED',
  `note` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ct_booking` (`org_id`, `activity_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
