-- =============================================================================
-- AIRS Graduate Last-Mile Features Migration (2026-12-11)
-- 1. PDF persistence & page provenance on paper_reading_matrix
-- 2. Writing section version history & 1-click rollback
-- 3. Async multi-step autonomous research job runner
-- =============================================================================

-- 1. Add pdf_file_path and source_page to paper_reading_matrix (idempotent)
SET @col1 = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paper_reading_matrix' AND COLUMN_NAME = 'pdf_file_path');
SET @sql1 = IF(@col1 = 0, 'ALTER TABLE `paper_reading_matrix` ADD COLUMN `pdf_file_path` VARCHAR(255) NOT NULL DEFAULT '''' COMMENT ''持久化 PDF 原文路径'' AFTER `tags`', 'SELECT 1');
PREPARE s1 FROM @sql1; EXECUTE s1; DEALLOCATE PREPARE s1;

SET @col2 = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paper_reading_matrix' AND COLUMN_NAME = 'source_page');
SET @sql2 = IF(@col2 = 0, 'ALTER TABLE `paper_reading_matrix` ADD COLUMN `source_page` INT NOT NULL DEFAULT 1 COMMENT ''核心摘录所在原文页码'' AFTER `pdf_file_path`', 'SELECT 1');
PREPARE s2 FROM @sql2; EXECUTE s2; DEALLOCATE PREPARE s2;

-- 2. Section version snapshots for safe rollback
CREATE TABLE IF NOT EXISTS `paper_writing_section_versions` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `section_id` BIGINT UNSIGNED NOT NULL,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `version_no` INT             NOT NULL DEFAULT 1,
  `body_md`    MEDIUMTEXT      NOT NULL,
  `word_count` INT             NOT NULL DEFAULT 0,
  `note`       VARCHAR(255)    NOT NULL DEFAULT '',
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sec_ver` (`section_id`, `version_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='论文章节历史版本快照表';

-- 3. Async multi-step autonomous pipeline jobs
CREATE TABLE IF NOT EXISTS `paper_async_jobs` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `manuscript_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `job_type`      VARCHAR(64)     NOT NULL DEFAULT 'deep_review_pipeline',
  `title`         VARCHAR(255)    NOT NULL DEFAULT '',
  `status`        VARCHAR(24)     NOT NULL DEFAULT 'queued' COMMENT 'queued|running|completed|failed',
  `progress`      INT             NOT NULL DEFAULT 0,
  `current_step`  VARCHAR(255)    NOT NULL DEFAULT '',
  `result_json`   MEDIUMTEXT      NULL,
  `error_msg`     VARCHAR(512)    NOT NULL DEFAULT '',
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_async_jobs_user` (`user_id`, `manuscript_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='长链路异步科研自主任务表';
