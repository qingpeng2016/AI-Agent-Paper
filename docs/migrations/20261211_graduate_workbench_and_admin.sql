-- 研究生全功能工作台 + 超管后台扩展表结构
-- MySQL 8.0+ / utf8mb4

SET NAMES utf8mb4;

-- 1. 超管后台账号
CREATE TABLE IF NOT EXISTS `admin_users` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '管理员 ID',
  `username`      VARCHAR(64)  NOT NULL COMMENT '登录用户名',
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'bcrypt 密码哈希',
  `nickname`      VARCHAR(64)  NOT NULL DEFAULT '' COMMENT '显示名称',
  `role`          VARCHAR(32)  NOT NULL DEFAULT 'super_admin' COMMENT 'super_admin|operator',
  `status`        VARCHAR(16)  NOT NULL DEFAULT 'active' COMMENT 'active|disabled',
  `last_login_at` DATETIME     DEFAULT NULL COMMENT '最近登录时间',
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='超管后台账号';

-- 2. 全局系统开关与配置
CREATE TABLE IF NOT EXISTS `admin_system_settings` (
  `setting_key`   VARCHAR(64)  NOT NULL COMMENT '配置键',
  `setting_value` VARCHAR(512) NOT NULL DEFAULT '' COMMENT '配置值',
  `group_name`    VARCHAR(32)  NOT NULL DEFAULT 'general' COMMENT '分组',
  `description`   VARCHAR(256) NOT NULL DEFAULT '' COMMENT '说明',
  `updated_by`    VARCHAR(64)  NOT NULL DEFAULT 'system',
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='全局系统配置与开关';

-- 3. 期刊 / 会议 / 学位论文格式规范模板
CREATE TABLE IF NOT EXISTS `paper_format_templates` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`           VARCHAR(64)  NOT NULL COMMENT '模板键',
  `name`           VARCHAR(128) NOT NULL COMMENT '模板名称',
  `category`       VARCHAR(32)  NOT NULL DEFAULT 'conference' COMMENT 'conference|journal|thesis',
  `citation_style` VARCHAR(64)  NOT NULL DEFAULT 'IEEE' COMMENT 'IEEE|ACM|APA|GB/T 7714',
  `word_limit`     INT UNSIGNED NOT NULL DEFAULT 8000 COMMENT '建议字/词数上限',
  `rules_json`     JSON         DEFAULT NULL COMMENT '核对规则清单',
  `status`         VARCHAR(16)  NOT NULL DEFAULT 'active' COMMENT 'active|disabled',
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_paper_format_templates_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='论文格式规范模板';

-- 4. 精读矩阵（文献横向对比 + BibTeX 引文键）
CREATE TABLE IF NOT EXISTS `paper_reading_matrix` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `manuscript_id`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `literature_id`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `paper_title`       VARCHAR(512) NOT NULL COMMENT '论文标题',
  `authors_year`      VARCHAR(256) NOT NULL DEFAULT '' COMMENT '作者与年份',
  `bibtex_key`        VARCHAR(128) NOT NULL DEFAULT '' COMMENT '引用键，如 vaswani2017attention',
  `research_question` TEXT         DEFAULT NULL COMMENT '研究问题',
  `method_summary`    TEXT         DEFAULT NULL COMMENT '核心方法',
  `dataset_metrics`   TEXT         DEFAULT NULL COMMENT '数据集与指标',
  `key_findings`      TEXT         DEFAULT NULL COMMENT '主要结论',
  `limitations`       TEXT         DEFAULT NULL COMMENT '局限与缺口',
  `quotable_excerpt`  TEXT         DEFAULT NULL COMMENT '可追溯原文摘录',
  `tags`              VARCHAR(256) NOT NULL DEFAULT '' COMMENT '标签（逗号分隔）',
  `locked`            TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '锁定防覆盖',
  `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_prm_user_ms` (`user_id`, `manuscript_id`),
  KEY `idx_prm_bibtex` (`user_id`, `bibtex_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='研究生精读矩阵';

-- 5. 论文分章写作与 Diff 记录
CREATE TABLE IF NOT EXISTS `paper_writing_sections` (
  `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `manuscript_id`         BIGINT UNSIGNED NOT NULL,
  `user_id`               BIGINT UNSIGNED NOT NULL,
  `section_key`           VARCHAR(64)  NOT NULL COMMENT 'abstract|intro|related|method|experiments|discussion|conclusion',
  `section_title`         VARCHAR(128) NOT NULL COMMENT '章节标题',
  `sort_order`            INT          NOT NULL DEFAULT 0,
  `body_md`               MEDIUMTEXT   DEFAULT NULL COMMENT 'Markdown/LaTeX 正文',
  `word_count`            INT UNSIGNED NOT NULL DEFAULT 0,
  `status`                VARCHAR(16)  NOT NULL DEFAULT 'draft' COMMENT 'todo|draft|done',
  `last_diff_instruction` VARCHAR(256) DEFAULT NULL,
  `last_diff_before`      MEDIUMTEXT   DEFAULT NULL,
  `last_diff_after`       MEDIUMTEXT   DEFAULT NULL,
  `created_at`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pws_ms_key` (`manuscript_id`, `section_key`),
  KEY `idx_pws_user` (`user_id`, `manuscript_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='论文分章正文';

-- 6. 三门禁与格式规范核对报告
CREATE TABLE IF NOT EXISTS `paper_audit_reports` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `manuscript_id`   BIGINT UNSIGNED NOT NULL,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `template_code`   VARCHAR(64)  NOT NULL DEFAULT '',
  `citation_passed` TINYINT(1)   NOT NULL DEFAULT 1,
  `claim_passed`    TINYINT(1)   NOT NULL DEFAULT 1,
  `format_passed`   TINYINT(1)   NOT NULL DEFAULT 1,
  `score`           INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0-100 综合得分',
  `issues_json`     JSON         DEFAULT NULL COMMENT '问题明细数组',
  `summary`         VARCHAR(512) NOT NULL DEFAULT '',
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_par_ms` (`manuscript_id`, `created_at`),
  KEY `idx_par_user` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='论文核对门禁报告';

-- 7. 审稿修回 / Rebuttal 逐条回复
CREATE TABLE IF NOT EXISTS `paper_rebuttal_items` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `manuscript_id`     BIGINT UNSIGNED NOT NULL,
  `submission_id`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `reviewer_label`    VARCHAR(64)  NOT NULL DEFAULT 'Reviewer #1',
  `comment_no`        VARCHAR(32)  NOT NULL DEFAULT 'C1',
  `severity`          VARCHAR(16)  NOT NULL DEFAULT 'major' COMMENT 'major|minor|question',
  `reviewer_comment`  TEXT         NOT NULL COMMENT '审稿人意见',
  `author_response`   TEXT         DEFAULT NULL COMMENT '回复内容',
  `manuscript_change` TEXT         DEFAULT NULL COMMENT '正文修改说明',
  `status`            VARCHAR(16)  NOT NULL DEFAULT 'todo' COMMENT 'todo|drafted|done',
  `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_preb_ms` (`user_id`, `manuscript_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='审稿意见与 Rebuttal';

-- 8. 组会 / 开题 / 课程汇报
CREATE TABLE IF NOT EXISTS `paper_course_reports` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `manuscript_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `title`         VARCHAR(256) NOT NULL COMMENT '汇报标题',
  `report_type`   VARCHAR(32)  NOT NULL DEFAULT 'group_meeting' COMMENT 'group_meeting|paper_reading|proposal|midterm|course|defense',
  `course_name`   VARCHAR(128) NOT NULL DEFAULT '' COMMENT '课程或课题组名称',
  `outline_md`    MEDIUMTEXT   DEFAULT NULL COMMENT 'PPT 大纲 Markdown',
  `speaker_notes` MEDIUMTEXT   DEFAULT NULL COMMENT '逐页讲稿',
  `note`          TEXT         DEFAULT NULL COMMENT '备注',
  `status`        VARCHAR(16)  NOT NULL DEFAULT 'draft' COMMENT 'draft|ready',
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pcr_user` (`user_id`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='组会与课程汇报';

-- ---------------------------------------------------------------------------
-- 初始种子数据
-- ---------------------------------------------------------------------------

-- 默认超级管理员：admin / Admin1234
INSERT INTO `admin_users` (`username`, `password_hash`, `nickname`, `role`, `status`) VALUES
  ('admin', '$2a$10$GJIi.15QUTc4WM9ifwa0leUisJJER1IPER78rG72BIqsfm32BEhju', '超级管理员', 'super_admin', 'active')
ON DUPLICATE KEY UPDATE
  `nickname` = VALUES(`nickname`),
  `status` = 'active';

-- 默认全局配置
INSERT INTO `admin_system_settings` (`setting_key`, `setting_value`, `group_name`, `description`) VALUES
  ('maintenance_mode', '0', 'system', '维护模式（1=仅管理员可访问，0=正常开放）'),
  ('allow_register', '1', 'auth', '是否允许新学生自助注册（1=允许，0=关闭）'),
  ('signup_bonus_balance', '20.00', 'billing', '新用户注册赠送额度（元）'),
  ('default_citation_style', 'GB/T 7714', 'writing', '新建稿件默认引用体例'),
  ('ai_disclosure_required', '1', 'compliance', '导出稿件是否自动附带 AI 辅助写作披露声明'),
  ('max_upload_mb', '30', 'storage', '单文件 PDF / 实验数据上传大小上限（MB）')
ON DUPLICATE KEY UPDATE
  `description` = VALUES(`description`);

-- 默认格式规范模板（覆盖英文顶会 + 期刊 + 国内硕士大论文）
INSERT INTO `paper_format_templates` (`code`, `name`, `category`, `citation_style`, `word_limit`, `rules_json`, `status`) VALUES
  ('neurips_2026', 'NeurIPS / ICML 英文顶会标准', 'conference', 'NeurIPS', 6000,
   JSON_ARRAY('必须包含 Abstract / Introduction / Related Work / Method / Experiments / Conclusion', '双盲匿名投稿：正文与致谢不得出现作者/机构信息', '所有 \\cite{} 或 [@key] 引用须在精读矩阵/BibTeX 中存在', '实验结论需给出基线对比与消融分析，不得编造未运行指标'), 'active'),
  ('ieee_trans', 'IEEE Transactions 英文期刊', 'journal', 'IEEE', 10000,
   JSON_ARRAY('摘要控制在 150-250 词以内并附 3-5 个关键词', '图表须带编号与自明题注（Fig. / Table）', '引用格式采用数字顺序编码制 [1]', '讨论部分需说明方法局限性与复杂度分析'), 'active'),
  ('cn_master_thesis', '中国高校硕士学位论文（GB/T 7714）', 'thesis', 'GB/T 7714', 35000,
   JSON_ARRAY('须包含中英文摘要、绪论、相关研究、研究方法、实验分析与总结展望', '参考文献符合 GB/T 7714-2015 规范，近 5 年文献占比建议 ≥ 50%', '正文所有量化结果需标明数据来源与统计检验方法', '严禁虚构参考文献或无数据编造实验数值'), 'active'),
  ('cn_core_journal', '中文核心期刊（CSCD / CSSCI）', 'journal', 'GB/T 7714', 12000,
   JSON_ARRAY('题目简明不超过 25 字，摘要 250-350 字', '引言须明确指出研究缺口与本文边际贡献', '引用与论断一一对应，避免二手转引错误'), 'active')
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `rules_json` = VALUES(`rules_json`);

-- 为演示账号 user_id=1 预置 1 篇示例论文与精读/写作/Rebuttal/组会数据（便于开箱体验）
INSERT INTO `paper_manuscript` (`id`, `user_id`, `title`, `description`, `manuscript_kind`, `target_words`, `citation_style`, `discipline_id`, `language`, `draft_format`, `draft_word_count`, `draft_version`, `draft_status`, `submission_status`, `submission_label`, `status`, `is_current`)
SELECT 1, 1, '基于证据链约束的科研写作多智能体协同方法研究', '面向硕博科研全流程的可溯源文献精读、实验验证与引用门禁框架', 'thesis', 15000, 'GB/T 7714', 1, 'zh', 'md', 620, 1, 'writing', 'revision', 'ACL / 中文核心 · 待修回', 'active', 1
WHERE EXISTS (SELECT 1 FROM `users` WHERE `id` = 1)
  AND NOT EXISTS (SELECT 1 FROM `paper_manuscript` WHERE `user_id` = 1);

INSERT INTO `paper_reading_matrix` (`user_id`, `manuscript_id`, `paper_title`, `authors_year`, `bibtex_key`, `research_question`, `method_summary`, `dataset_metrics`, `key_findings`, `limitations`, `quotable_excerpt`, `tags`)
SELECT 1, 1, 'Retrieval-Augmented Generation for Knowledge-Intensive NLP Tasks', 'Lewis et al., 2020', 'lewis2020rag',
       '如何在开放域生成任务中减少大模型事实幻觉并提升可溯源性？',
       '结合稠密向量检索（DPR）与序列到序列生成器（BART），端到端联合微调检索与生成模块。',
       'Natural Questions / TriviaQA / FEVER；EM 与 F1',
       '相比纯参数化模型显著提升事实准确率，生成内容具备显式文档出处。',
       '检索噪声与长文档切分会导致跨段落证据整合不足。',
       'RAG models generate more specific, diverse and factual language than a state-of-the-art parametric-only seq2seq baseline.',
       'RAG,幻觉抑制,可溯源'
WHERE EXISTS (SELECT 1 FROM `paper_manuscript` WHERE `id` = 1)
  AND NOT EXISTS (SELECT 1 FROM `paper_reading_matrix` WHERE `user_id` = 1);

INSERT INTO `paper_reading_matrix` (`user_id`, `manuscript_id`, `paper_title`, `authors_year`, `bibtex_key`, `research_question`, `method_summary`, `dataset_metrics`, `key_findings`, `limitations`, `quotable_excerpt`, `tags`)
SELECT 1, 1, 'Self-RAG: Learning to Retrieve, Generate, and Critique through Self-Reflection', 'Asai et al., 2024', 'asai2024selfrag',
       '如何让模型在生成过程中自主判断是否需要检索并对证据支撑度进行自我审查？',
       '引入反思标记（Reflection Tokens）在生成阶段动态触发检索并评分证据一致性。',
       'PopQA / PubHealth / FactScore',
       '在引用准确率与长文本事实一致性指标上优于固定检索流水线。',
       '单模型自评仍存在同源偏差，强合规场景需要独立异源审校模型。',
       'Self-RAG significantly outperforms state-of-the-art LLMs and retrieval-augmented models on open-domain QA and citation accuracy.',
       '自反思,引用核对,门禁'
WHERE EXISTS (SELECT 1 FROM `paper_manuscript` WHERE `id` = 1)
  AND (SELECT COUNT(*) FROM `paper_reading_matrix` WHERE `user_id` = 1) < 2;

INSERT INTO `paper_writing_sections` (`manuscript_id`, `user_id`, `section_key`, `section_title`, `sort_order`, `body_md`, `word_count`, `status`)
SELECT 1, 1, 'abstract', '摘要 (Abstract)', 1,
       '针对当前大语言模型辅助科研写作中普遍存在的引用幻觉、论断夸大与过程不可追溯问题，本文提出一种基于证据链约束的多智能体协同写作框架。通过将文献精读矩阵、实验数据产物与独立三门禁审计解耦，系统在分章撰写阶段强制绑定已入库文献键 [@lewis2020rag] 与自我核验机制 [@asai2024selfrag]。在多学科研究生写作任务上的评测表明，该方法有效降低了无效引用率并提升了稿件合规度。',
       186, 'done'
WHERE EXISTS (SELECT 1 FROM `paper_manuscript` WHERE `id` = 1)
  AND NOT EXISTS (SELECT 1 FROM `paper_writing_sections` WHERE `manuscript_id` = 1 AND `section_key` = 'abstract');

INSERT INTO `paper_writing_sections` (`manuscript_id`, `user_id`, `section_key`, `section_title`, `sort_order`, `body_md`, `word_count`, `status`)
SELECT 1, 1, 'intro', '1. 引言 (Introduction)', 2,
       '近年来，通用大语言模型在学术文本起草与润色中展现出较高效率，但研究生在撰写学位论文与投稿期刊时仍面临三大核心痛点：\n\n1. **文献可信度风险**：开放生成极易编造不存在的题录或曲解原文结论；检索增强架构虽缓解了这一问题 [@lewis2020rag]，但仍缺乏面向论文章节的细粒度论点对齐。\n2. **写作与审查耦合**：单模型既当作者又当审稿人容易产生盲区，即使引入反思标记 [@asai2024selfrag] 仍需确定性规则门禁兜底。\n3. **格式与修回成本高**：从初稿排版到审稿修回（Rebuttal）缺少结构化资产沉淀。\n\n本文围绕上述问题构建了覆盖精读矩阵、分章写作、门禁核对与审稿修回的一体化工作台。',
       275, 'draft'
WHERE EXISTS (SELECT 1 FROM `paper_manuscript` WHERE `id` = 1)
  AND NOT EXISTS (SELECT 1 FROM `paper_writing_sections` WHERE `manuscript_id` = 1 AND `section_key` = 'intro');

INSERT INTO `paper_writing_sections` (`manuscript_id`, `user_id`, `section_key`, `section_title`, `sort_order`, `body_md`, `word_count`, `status`)
SELECT 1, 1, 'method', '3. 研究方法 (Methodology)', 4,
       '本框架包含三层确定性数据结构：\n- **精读矩阵层**：对每篇已入库文献抽取研究问题、方法、指标与原文摘录，分配唯一 BibTeX 键；\n- **分章写作层**：支持按章节撰写、划词润色与 Diff 审阅，所有引用须命中矩阵键；\n- **独立门禁层**：在导出前依次运行引用门禁、论断门禁与目标模板格式检查。',
       152, 'draft'
WHERE EXISTS (SELECT 1 FROM `paper_manuscript` WHERE `id` = 1)
  AND NOT EXISTS (SELECT 1 FROM `paper_writing_sections` WHERE `manuscript_id` = 1 AND `section_key` = 'method');

INSERT INTO `paper_rebuttal_items` (`manuscript_id`, `user_id`, `reviewer_label`, `comment_no`, `severity`, `reviewer_comment`, `author_response`, `manuscript_change`, `status`)
SELECT 1, 1, 'Reviewer #1', 'W1', 'major',
       '请补充与纯 RAG 基线方法在引用准确率与误报率上的对比分析，并说明未验证文献被拦截的具体规则。',
       '感谢审稿人极具价值的建议。我们已在第 4.2 节补充了与标准 RAG 基线 [@lewis2020rag] 及自反思基线 [@asai2024selfrag] 的对比表，并详细列出了未入库引用键拦截与数值一致性核对的判定逻辑。',
       'Section 4.2 新增 Table 2（引用准确率与拦截召回率对比）；Appendix A 补充三门禁判定伪代码。',
       'drafted'
WHERE EXISTS (SELECT 1 FROM `paper_manuscript` WHERE `id` = 1)
  AND NOT EXISTS (SELECT 1 FROM `paper_rebuttal_items` WHERE `user_id` = 1);

INSERT INTO `paper_course_reports` (`user_id`, `manuscript_id`, `title`, `report_type`, `course_name`, `outline_md`, `speaker_notes`, `note`, `status`)
SELECT 1, 1, '第 10 周组会：证据链约束科研写作框架进展汇报', 'group_meeting', 'AI4Science 课题组',
       '# 第 10 周组会汇报\n\n## Slide 1 · 本周核心进展\n- 完成精读矩阵 2 篇核心 RAG/Self-RAG 文献拆解\n- 打通论文分章写作与引用键自动校验\n\n## Slide 2 · 问题与卡点\n- 中文学位论文 GB/T 7714 与英文顶会模板规则差异梳理\n\n## Slide 3 · 下周计划\n- 补充 3 组基线对比实验并整理消融结果表格',
       '大家好，本周主要汇报课题在引用门禁与精读矩阵上的最新进展。首先回顾了 Lewis (2020) 和 Asai (2024) 两篇代表性工作，接着演示了分章写作中的实时引用校验……',
       '周五下午 14:00 组会，预计 10 分钟', 'ready'
WHERE EXISTS (SELECT 1 FROM `users` WHERE `id` = 1)
  AND NOT EXISTS (SELECT 1 FROM `paper_course_reports` WHERE `user_id` = 1);
