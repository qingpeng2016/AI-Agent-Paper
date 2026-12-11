-- =============================================================================
-- AIRS Graduate Pro Features & Configurable LLM Routing Migration (2026-12-11)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `admin_llm_scene_routing` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scene_code`      VARCHAR(64)  NOT NULL COMMENT 'writing_polish|writing_draft|rebuttal_draft|course_report|pdf_extract|general_research',
  `scene_name`      VARCHAR(128) NOT NULL,
  `model_config_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'paper_llm_model_config.id (0=自动选首个可用活跃模型)',
  `temperature`     DECIMAL(3,2) NOT NULL DEFAULT 0.30,
  `max_tokens`      INT UNSIGNED NOT NULL DEFAULT 2048,
  `system_prompt`   TEXT         NULL,
  `is_enabled`      TINYINT(1)   NOT NULL DEFAULT 1,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_scene_code` (`scene_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='超管可配置 AI 场景模型路由表';

INSERT IGNORE INTO `admin_llm_scene_routing` (`scene_code`, `scene_name`, `model_config_id`, `temperature`, `max_tokens`, `system_prompt`, `is_enabled`) VALUES
('writing_polish', '论文写作 · 学术润色/扩写/精简/英译', 0, 0.30, 2400, '你是一位资深中英文学术论文编辑。严格保留文中已有的 [@bibtex_key] 引用键，绝不凭空编造参考文献或虚构实验数值，输出直接可用于论文章节的学术文本。', 1),
('writing_draft', '论文写作 · 分章学术初稿起草', 0, 0.40, 3000, '你是一位严谨的科研写作助手。根据章节标题、用户要求与提供的已入库文献键 [@key] 撰写结构清晰的学术段落；涉及尚未运行的定量数据时使用 [待补充真实实验数据] 占位。', 1),
('rebuttal_draft', '审稿修回 · Rebuttal 逐条回复草拟', 0, 0.35, 1800, '你是一位有丰富顶会/顶刊审稿与修回经验的学者。请礼貌、专业、有理有据地逐点回应审稿人意见，并给出清晰的稿件修订位置建议。', 1),
('course_report', '组会与答辩 · PPT 大纲与口播讲稿生成', 0, 0.45, 3000, '你是一位研究生学术汇报教练。请按标准 Slide 分页结构生成逻辑清晰、突出研究贡献与数据证据的 PPT 大纲，以及自然流畅的口播讲稿。', 1),
('pdf_extract', '文献精读 · PDF 全文结构化抽取', 0, 0.20, 1800, '你是学术文献精读分析专家。请从给定的论文文本中严格提取 JSON：paper_title, authors_year, bibtex_key, research_question, method_summary, dataset_metrics, key_findings, limitations, excerpt, tags。不得编造原文未提及的指标。', 1),
('general_research', '通用科研推理与对话', 0, 0.35, 2048, '你是 AIRS 学术科研助手，回答需严谨、客观、逻辑清晰。', 1);

CREATE TABLE IF NOT EXISTS `paper_data_charts` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `manuscript_id`  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `user_id`        BIGINT UNSIGNED NOT NULL,
  `title`          VARCHAR(255) NOT NULL,
  `chart_type`     VARCHAR(32)  NOT NULL DEFAULT 'bar' COMMENT 'bar|line|grouped_bar',
  `x_label`        VARCHAR(128) NOT NULL DEFAULT 'Method / Group',
  `y_label`        VARCHAR(128) NOT NULL DEFAULT 'Score',
  `raw_csv`        MEDIUMTEXT   NOT NULL,
  `stats_json`     MEDIUMTEXT   NULL,
  `three_line_md`  MEDIUMTEXT   NULL,
  `three_line_tex` MEDIUMTEXT   NULL,
  `svg_content`    MEDIUMTEXT   NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_data_charts_user_ms` (`user_id`, `manuscript_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='实验数据统计、三线表与学术图表工坊';

CREATE TABLE IF NOT EXISTS `paper_advisor_reviews` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `manuscript_id` BIGINT UNSIGNED NOT NULL,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `share_token`   VARCHAR(64)  NOT NULL,
  `advisor_name`  VARCHAR(128) NOT NULL DEFAULT '导师/评审',
  `note`          VARCHAR(512) NOT NULL DEFAULT '',
  `status`        VARCHAR(16)  NOT NULL DEFAULT 'active' COMMENT 'active|closed',
  `expires_at`    DATETIME     NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_share_token` (`share_token`),
  KEY `idx_advisor_review_ms` (`manuscript_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='导师/同门免登录批注分享链接';

CREATE TABLE IF NOT EXISTS `paper_advisor_comments` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `review_id`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `manuscript_id` BIGINT UNSIGNED NOT NULL,
  `section_id`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `author_name`   VARCHAR(128) NOT NULL DEFAULT '导师',
  `quote_text`    VARCHAR(512) NOT NULL DEFAULT '',
  `comment_body`  TEXT         NOT NULL,
  `severity`      VARCHAR(16)  NOT NULL DEFAULT 'suggestion' COMMENT 'must_fix|suggestion|praise',
  `status`        VARCHAR(16)  NOT NULL DEFAULT 'open' COMMENT 'open|resolved',
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_advisor_comments_ms` (`manuscript_id`, `section_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='论文章节批注记录';

-- Seed demo advisor share link + 2 comments for demo user manuscript 1
INSERT IGNORE INTO `paper_advisor_reviews` (`id`, `manuscript_id`, `user_id`, `share_token`, `advisor_name`, `note`, `status`) VALUES
(1, 1, 1, 'airs-demo-advisor-review-2026', '张教授（导师）', '请老师审阅摘要与研究方法部分，重点看三门禁逻辑表述。', 'active');

INSERT IGNORE INTO `paper_advisor_comments` (`id`, `review_id`, `manuscript_id`, `section_id`, `author_name`, `quote_text`, `comment_body`, `severity`, `status`) VALUES
(1, 1, 1, 1, '张教授（导师）', '该方法有效降低了无效引用率并提升了稿件合规度', '摘要最后一句建议补充具体的定量提升幅度（例如引用准确率提升百分比与实验样本量），这样更有说服力。', 'must_fix', 'open'),
(2, 1, 1, 3, '张教授（导师）', '三层确定性数据结构', '分层架构清晰，建议在第 3 章增加一张系统流程图或三线消融对比表，对应正文引用。', 'suggestion', 'open');
