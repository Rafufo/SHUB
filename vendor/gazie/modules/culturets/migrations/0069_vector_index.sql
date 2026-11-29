-- CulturaETS migration 0069 — local embeddings / vector index (tenant-separated, chunk/source ids).
CREATE TABLE IF NOT EXISTS `ct_vector_index` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `org_id` INT NOT NULL,
  `source_type` VARCHAR(40) NOT NULL,
  `source_id` INT NOT NULL,
  `chunk_id` VARCHAR(80) NOT NULL,
  `text` MEDIUMTEXT NULL,
  `embedding` MEDIUMTEXT NOT NULL,
  `model` VARCHAR(80) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ct_vec` (`org_id`, `source_type`, `source_id`, `chunk_id`),
  KEY `idx_ct_vec_org` (`org_id`, `source_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
