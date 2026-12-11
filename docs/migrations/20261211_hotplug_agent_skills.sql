-- =============================================================================
-- AIRS Hot-Pluggable Agent + Skills + Model Architecture Migration (2026-12-11)
-- Aligns with docs/文档/mvp版本/Agent与Skills.md (4-Layer & 3-Layer Progressive Load)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `ai_agents` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`            VARCHAR(64)  NOT NULL COMMENT '唯一标识：research_agent|verifier_agent|...',
  `name`            VARCHAR(128) NOT NULL COMMENT '展示名称',
  `role_type`       VARCHAR(32)  NOT NULL DEFAULT 'specialist' COMMENT 'primary_research|readonly_verifier|specialist',
  `description`     VARCHAR(512) NOT NULL DEFAULT '',
  `model_config_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '绑定 paper_llm_model_config.id (0=自动选活跃模型)',
  `access_mode`     VARCHAR(16)  NOT NULL DEFAULT 'read_write' COMMENT 'read_write|read_only',
  `temperature`     DECIMAL(3,2) NOT NULL DEFAULT 0.30,
  `max_tokens`      INT UNSIGNED NOT NULL DEFAULT 2400,
  `system_prompt`   TEXT         NULL,
  `is_enabled`      TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_ai_agents_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='热插拔 Agent 注册表';

CREATE TABLE IF NOT EXISTS `ai_skills` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`            VARCHAR(64)  NOT NULL COMMENT '技能键：write.revise|gate.evidence|...',
  `display_name`    VARCHAR(128) NOT NULL COMMENT '小白友好名称',
  `category`        VARCHAR(64)  NOT NULL DEFAULT '通用',
  `when_to_use`     VARCHAR(512) NOT NULL DEFAULT '' COMMENT '第1层目录摘要（启动时加载）',
  `skill_md`        MEDIUMTEXT   NOT NULL COMMENT '第2层完整 SKILL.md 说明（选中时按需加载）',
  `allowed_tools`   VARCHAR(512) NOT NULL DEFAULT '' COMMENT '第3层允许调用的工具逗号清单',
  `discipline_tags` VARCHAR(255) NOT NULL DEFAULT 'all' COMMENT '适用学科包：all 或 cs,med,econ...',
  `scene_binding`   VARCHAR(64)  NOT NULL DEFAULT '' COMMENT '绑定业务场景：writing_polish|writing_draft|rebuttal_draft|course_report|pdf_extract|audit_gate',
  `source_path`     VARCHAR(255) NOT NULL DEFAULT '' COMMENT '若来自磁盘 SKILL.md 则记录路径',
  `version`         VARCHAR(32)  NOT NULL DEFAULT '1.0.0',
  `is_enabled`      TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_ai_skills_code` (`code`),
  KEY `idx_ai_skills_scene` (`scene_binding`, `is_enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='热插拔 Skills 注册表（三层渐进加载）';

CREATE TABLE IF NOT EXISTS `ai_agent_skill_bindings` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `agent_id`   BIGINT UNSIGNED NOT NULL,
  `skill_id`   BIGINT UNSIGNED NOT NULL,
  `priority`   INT             NOT NULL DEFAULT 100,
  `is_enabled` TINYINT(1)      NOT NULL DEFAULT 1,
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_agent_skill` (`agent_id`, `skill_id`),
  KEY `idx_binding_agent` (`agent_id`, `is_enabled`, `priority`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Agent 与 Skill 热插拔挂载关系';

CREATE TABLE IF NOT EXISTS `ai_agent_runs` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `agent_code`      VARCHAR(64)  NOT NULL,
  `skill_code`      VARCHAR(64)  NOT NULL DEFAULT '',
  `model_name`      VARCHAR(128) NOT NULL DEFAULT '',
  `manuscript_id`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `user_id`         BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `used_live_llm`   TINYINT(1)   NOT NULL DEFAULT 0,
  `layer1_catalog_n` INT         NOT NULL DEFAULT 0,
  `input_preview`   VARCHAR(512) NOT NULL DEFAULT '',
  `output_preview`  VARCHAR(512) NOT NULL DEFAULT '',
  `latency_ms`      INT          NOT NULL DEFAULT 0,
  `status`          VARCHAR(16)  NOT NULL DEFAULT 'success',
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_agent_runs_time` (`created_at`),
  KEY `idx_agent_runs_agent` (`agent_code`, `skill_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Agent + Skill 执行追踪日志';

-- Seed 2 Core Agents (Primary Research Agent + Independent Read-Only Verifier Agent)
INSERT IGNORE INTO `ai_agents` (`id`, `code`, `name`, `role_type`, `description`, `model_config_id`, `access_mode`, `temperature`, `max_tokens`, `system_prompt`, `is_enabled`) VALUES
(1, 'research_agent', '主科研 Agent（Research Agent）', 'primary_research', '唯一面对学生的主科研智能体：查看稿件状态与已挂载技能目录，按三层渐进加载按需调用 Skills 完成检索、精读、出图、写作、修回与汇报。', 0, 'read_write', 0.35, 3000, '你是 AIRS 主科研 Agent。严格遵循当前加载的 SKILL.md 规则，使用清晰学术语言沟通；严禁编造未入库文献引用或虚构未运行实验数值；写回稿件前须确保学生可审阅确认。', 1),
(2, 'verifier_agent', '独立只读核对 Agent（Verifier Agent）', 'readonly_verifier', '独立只读审查智能体，建议绑定与主科研 Agent 异构的模型，严格禁止写作和改稿权限，仅输出结构化引用/论断/格式核对报告。', 0, 'read_only', 0.15, 2200, '你是 AIRS 独立只读核对 Agent。你没有任何改稿或写作权限，仅以严格审稿人标准审查稿件正文、已锁定文献摘录与统计产物，指出假引用、论断越界、数值不符及格式缺项，并给出可定位的修改建议。', 1);

-- Seed 18 Hot-Pluggable Skills (16 MVP V1 Skills + Rebuttal + Slides)
INSERT IGNORE INTO `ai_skills` (`code`, `display_name`, `category`, `when_to_use`, `skill_md`, `allowed_tools`, `discipline_tags`, `scene_binding`, `version`, `is_enabled`) VALUES
('task.intake', '弄清我要写什么', '入门与规范', '新开论文或学生目标不清晰时，收集学科、类型、字数、数据情况并给出分步计划。', '# task.intake\n## 步骤\n1. 收集学科、论文类型（学位/期刊/会议/课程）、目标语种、字数与数据情况。\n2. 生成分阶段执行计划并交学生确认。\n## 禁止\n- 没问清目标就开始生成正文。', '', 'all', '', '1.0.0', 1),
('template.parse_guideline', '解析本校格式要求', '入门与规范', '学生上传学院/期刊格式规范文档时，抽取章节、字数、引用与图表检查清单。', '# template.parse_guideline\n## 步骤\n1. 读取学院或期刊格式要求文档。\n2. 抽取必备章节、字数口径、引用规范（如 GB/T 7714 / IEEE）与图表要求。\n3. 交学生勾选确认后绑定到当前稿件。\n## 禁止\n- 未经学生确认直接拦截导出。', 'tool.guideline_parse', 'all', '', '1.0.0', 1),
('literature.search', '去找真实论文', '文献与精读', '需要检索真实公开学术文献（arXiv/OpenAlex/Semantic Scholar/Crossref/PubMed）时使用。', '# literature.search\n## 步骤\n1. 将中文/口语需求扩展为精准中英文检索式。\n2. 仅从允许的公开学术源抓取题录并按相关度排序。\n## 禁止\n- 严禁凭空编造未检索入库的文献。', 'tool.lit_search', 'all', '', '1.0.0', 1),
('literature.ingest', '收下我传的 PDF / 题录', '文献与精读', '学生上传本地 PDF 或导入 BibTeX/RIS/DOI 时，抽取题录与原文摘录入库。', '# literature.ingest\n## 步骤\n1. 解析上传的 PDF 原文文本或 BibTeX/RIS/DOI 题录。\n2. 抽取标题、作者年份、研究问题、方法、数据集指标、核心结论、局限与原文摘录。\n3. 输出严格 JSON 写入精读矩阵；抽不出字段标注待补。\n## 禁止\n- 禁止编造原文未提及的实验指标。', 'tool.pdf_parse', 'all', 'pdf_extract', '1.0.0', 1),
('literature.matrix', '锁定文献并做对比表', '文献与精读', '需要对多篇已入库论文做横向精读矩阵对比并锁定可追溯 BibTeX 键时使用。', '# literature.matrix\n## 步骤\n1. 按研究问题/方法/数据指标/核心发现/局限性/原文摘录整理精读矩阵。\n2. 为每篇文献分配唯一 [@bibtex_key] 供后续左文右证。\n## 禁止\n- 禁止脱离原文捏造对比表单元格。', 'tool.pdf_parse', 'all', '', '1.0.0', 1),
('topic.analyze', '选题查新与可行性', '文献与精读', '基于精读矩阵识别研究缺口（Research Gap），给出备选题目与可行性评估。', '# topic.analyze\n## 步骤\n1. 对照精读矩阵中的方法局限归纳 2~3 个明确 Research Gap。\n2. 结合学生数据条件和截止时间评估可行性，交由学生拍板定题。\n## 禁止\n- 缺口不得脱离已入库文献空谈。', '', 'all', '', '1.0.0', 1),
('review.write', '写文献综述', '综述与方案', '按主题综合已锁定文献写成学术综述，确保每句事实论述均带 [@key] 引用。', '# review.write\n## 步骤\n1. 按技术流派或演进脉络组织小节，而非逐篇罗列流水账。\n2. 每条方法对比与结论句必须绑定已入库 [@bibtex_key]。\n## 禁止\n- 严禁出现无出处的事实判断。', '', 'all', '', '1.0.0', 1),
('plan.write', '写研究方案', '综述与方案', '将定题与综述转化为可执行的研究问题、方法步骤、基线对比与评价指标清单。', '# plan.write\n## 步骤\n1. 明确核心研究假设、方法模块、对比基线、消融设计和所需数据集。\n2. 确认后冻结研究方案。\n## 禁止\n- 未运行实验前禁止编造预期实验数值。', '', 'all', '', '1.0.0', 1),
('data.analyze', '检查数据并做统计', '数据与账本', '学生上传 CSV/TSV 实验结果时，计算 Mean±SD、中位数与 Welch t-test 显著性。', '# data.analyze\n## 步骤\n1. 检查数据缺失与格式完整性。\n2. 计算各组样本量 N、Mean±SD、Median、区间及相对基线 p-value。\n## 禁止\n- 严禁使用真实计算结果之外的编造数值。', 'tool.sandbox', 'all', '', '1.0.0', 1),
('data.chart', '画出论文图和表', '数据与账本', '根据实验统计产物生成出版级矢量 SVG/300-DPI PNG 图表与 Markdown/LaTeX 三线表。', '# data.chart\n## 步骤\n1. 输出带误差棒与显著性星号的学术柱状/折线图。\n2. 同步生成可直接粘贴到 Word/LaTeX 的三线表代码。\n## 禁止\n- 没有真实数据不得伪造图表。', 'tool.sandbox', 'all', '', '1.0.0', 1),
('claim.ledger', '整理核心论点账本', '数据与账本', '将论文 3~6 条核心主张逐条绑定文献与实验证据，标注已支撑/待补状态。', '# claim.ledger\n## 步骤\n1. 列出论文全部核心贡献主张。\n2. 逐条映射到精读矩阵键或实验统计结果；对不显著结果建议收窄口径。\n## 禁止\n- 禁止把未显著结果标成强支撑。', '', 'all', '', '1.0.0', 1),
('write.chapter', '写提纲和分章正文', '写作与导出', '按章撰写结构清晰的学术初稿，强制绑定已入库 [@bibtex_key] 且不虚构数据。', '# write.chapter\n## 步骤\n1. 读取章节标题、研究方案与已入库精读矩阵键。\n2. 撰写符合目标模板风格的学术正文，所有文献事实必须附 [@bibtex_key]。\n3. 涉及未完成实验数据时用 [待补充真实实验数据] 明确占位。\n## 禁止\n- 禁止引用矩阵之外的虚构文献键。', '', 'all', 'writing_draft', '1.0.0', 1),
('write.revise', '局部对比改稿（润色/扩写/精简/英译）', '写作与导出', '对已有章节正文进行学术润色、逻辑扩写、精简压缩或顶刊英译，以 Diff 形式交学生审阅。', '# write.revise\n## 步骤\n1. 严格保留原文所有已验证 [@bibtex_key] 引用键与真实数值。\n2. 根据模式（polish/expand/condense/translate_en）与用户指令提升学术严谨性、客观语气与逻辑连贯度。\n3. 输出可直接替换的修订稿供 Diff 对比确认。\n## 禁止\n- 禁止删除或篡改合法引用键及锁定实验数值。', '', 'all', 'writing_polish', '1.0.0', 1),
('write.export', '打包导出成品与 AI 披露', '写作与导出', '将稿件导出为 Word (.docx) / LaTeX / Markdown / BibTeX 并附合规声明。', '# write.export\n## 步骤\n1. 检查最近一次三门禁核对结果。\n2. 按所选格式生成可交付文件与参考文献。\n## 禁止\n- 核对未通过不得伪造通过标记。', 'tool.export', 'all', '', '1.0.0', 1),
('gate.evidence', '核对引用与论断（独立只读）', '独立核对', '仅由独立只读核对 Agent 执行：核查所有引用键真实性、论断是否越界夸大及数据一致性。', '# gate.evidence\n## 步骤\n1. 扫描正文全部 [@key] 与 \\cite{}，比对已入库精读矩阵，标记全部悬空或未验证引用。\n2. 检查绝对化/无基线支撑的过度主张（如“彻底解决”“首次证明”）。\n3. 输出结构化问题列表与严重度（blocker/warning）。\n## 禁止\n- 只读审查，绝不直接改写正文，绝不编造文献来凑数。', 'tool.verify', 'all', 'audit_gate', '1.0.0', 1),
('gate.report', '核对模板格式与出报告（独立只读）', '独立核对', '仅由独立只读核对 Agent 执行：对照目标学校/期刊模板核查必备章节、字数和排版规范并出分。', '# gate.report\n## 步骤\n1. 读取当前绑定的格式模板（如 GB/T 7714 硕士论文、NeurIPS/IEEE）。\n2. 检查必备章节完整性、字数范围与引用格式合规度，汇总总分与修复清单。\n## 禁止\n- 只读审查，不得修改原文。', 'tool.verify', 'all', '', '1.0.0', 1),
('rebuttal.respond', '审稿修回 Rebuttal 逐条草拟', '审稿与汇报', '针对期刊/顶会 Reviewer 意见逐点起草礼貌、严谨、有理有据的学术回复与正文修订建议。', '# rebuttal.respond\n## 步骤\n1. 先真诚致谢审稿人并准确复述其关切点。\n2. 分点给出核心回应、方法边界说明或补充实验支撑。\n3. 明确指出在修订稿中的对应改动章节与高亮位置。\n## 禁止\n- 禁止敷衍争辩或承诺未做的实验结果。', '', 'all', 'rebuttal_draft', '1.0.0', 1),
('report.slides', '组会 / 开题 / 答辩 PPT 大纲与讲稿', '审稿与汇报', '按每周组会、论文精读、开题/中期/毕业答辩场景生成结构化分页 PPT 大纲与口播讲稿。', '# report.slides\n## 步骤\n1. 用 Markdown 二级标题（## Slide N · 标题）组织 5~6 页逻辑清晰的核心幻灯片，每页 3~4 条精炼要点。\n2. 用 ===SPEAKER_NOTES=== 分隔，随后输出自然流畅的逐页口播讲稿。\n## 禁止\n- 禁止堆砌大段文字到单页幻灯片中。', 'tool.export', 'all', 'course_report', '1.0.0', 1);

-- Mount 16 skills on Research Agent (id=1), and 2 strict read-only skills on Verifier Agent (id=2)
INSERT IGNORE INTO `ai_agent_skill_bindings` (`agent_id`, `skill_id`, `priority`, `is_enabled`)
SELECT 1, id, id * 10, 1 FROM `ai_skills` WHERE `code` NOT IN ('gate.evidence', 'gate.report');

INSERT IGNORE INTO `ai_agent_skill_bindings` (`agent_id`, `skill_id`, `priority`, `is_enabled`)
SELECT 2, id, id * 10, 1 FROM `ai_skills` WHERE `code` IN ('gate.evidence', 'gate.report');
