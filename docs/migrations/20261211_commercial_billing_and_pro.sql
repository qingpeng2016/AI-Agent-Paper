-- =============================================================================
-- AIRS Commercialization, Billing, Humanize, Master DOCX & Pro Infra Migration
-- Date: 2026-12-11
-- =============================================================================

-- 1. Commercial Subscription & Credit Plans
CREATE TABLE IF NOT EXISTS `commercial_plans` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`              VARCHAR(64)    NOT NULL,
  `name`              VARCHAR(128)   NOT NULL,
  `plan_type`         VARCHAR(32)    NOT NULL DEFAULT 'subscription' COMMENT 'subscription|credit_pack|lab_team',
  `badge`             VARCHAR(32)    NOT NULL DEFAULT '',
  `price_yuan`        DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  `original_yuan`     DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  `grant_balance`     DECIMAL(10,2)  NOT NULL DEFAULT 0.00 COMMENT '购买后到账算力余额（元）',
  `duration_days`     INT            NOT NULL DEFAULT 30 COMMENT '会员有效天数（0=仅充值余额）',
  `seat_limit`        INT            NOT NULL DEFAULT 1 COMMENT '席位数（课题组版可多人）',
  `daily_free_bonus`  INT            NOT NULL DEFAULT 0 COMMENT '每日额外免费调用次数',
  `features_json`     TEXT           NULL COMMENT 'JSON 数组：套餐权益卖点',
  `sort_order`        INT            NOT NULL DEFAULT 100,
  `is_enabled`        TINYINT(1)     NOT NULL DEFAULT 1,
  `created_at`        DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_commercial_plans_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='商业化套餐与算力包配置';

-- 2. Payment Channels (Hot-configurable in Super Admin)
CREATE TABLE IF NOT EXISTS `commercial_payment_channels` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`        VARCHAR(32)   NOT NULL COMMENT 'sandbox_instant|wechat_pay|alipay|stripe',
  `name`        VARCHAR(64)   NOT NULL,
  `mode`        VARCHAR(16)   NOT NULL DEFAULT 'sandbox' COMMENT 'sandbox|live',
  `app_id`      VARCHAR(128)  NOT NULL DEFAULT '',
  `mch_id`      VARCHAR(128)  NOT NULL DEFAULT '',
  `api_secret`  VARCHAR(512)  NOT NULL DEFAULT '',
  `notify_url`  VARCHAR(255)  NOT NULL DEFAULT '',
  `is_enabled`  TINYINT(1)    NOT NULL DEFAULT 0,
  `updated_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_payment_channel_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='支付渠道配置表';

-- 3. Commercial Orders
CREATE TABLE IF NOT EXISTS `commercial_orders` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_no`        VARCHAR(64)    NOT NULL,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `plan_id`         BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `plan_name`       VARCHAR(128)   NOT NULL DEFAULT '',
  `channel_code`    VARCHAR(32)    NOT NULL DEFAULT 'sandbox_instant',
  `coupon_code`     VARCHAR(64)    NOT NULL DEFAULT '',
  `original_yuan`   DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  `discount_yuan`   DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  `payable_yuan`    DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  `grant_balance`   DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
  `status`          VARCHAR(24)    NOT NULL DEFAULT 'pending' COMMENT 'pending|paid|refunded|cancelled',
  `trade_no`        VARCHAR(128)   NOT NULL DEFAULT '',
  `paid_at`         DATETIME       NULL,
  `created_at`      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_commercial_orders_no` (`order_no`),
  KEY `idx_orders_user` (`user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='商业化充值与套餐订单表';

-- 4. Per-Action Pricing & Free Daily Quota Rules
CREATE TABLE IF NOT EXISTS `commercial_pricing_rules` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `action_code`      VARCHAR(64)   NOT NULL,
  `action_name`      VARCHAR(128)  NOT NULL,
  `price_yuan`       DECIMAL(10,2) NOT NULL DEFAULT 0.50,
  `free_daily_quota` INT           NOT NULL DEFAULT 5 COMMENT '每用户每日免费次数',
  `is_enabled`       TINYINT(1)    NOT NULL DEFAULT 1,
  `updated_at`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pricing_action` (`action_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI与导出按次计费规则';

-- 5. Usage Metering Ledger
CREATE TABLE IF NOT EXISTS `commercial_usage_ledger` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `action_code`   VARCHAR(64)   NOT NULL,
  `action_name`   VARCHAR(128)  NOT NULL DEFAULT '',
  `manuscript_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `charged_yuan`  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `is_free_quota` TINYINT(1)    NOT NULL DEFAULT 0,
  `balance_after` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `remark`        VARCHAR(255)  NOT NULL DEFAULT '',
  `created_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_usage_user_day` (`user_id`, `action_code`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户调用计费与配额消费明细';

-- 6. User Membership State Table
CREATE TABLE IF NOT EXISTS `commercial_user_memberships` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`          BIGINT UNSIGNED NOT NULL,
  `plan_code`        VARCHAR(64)   NOT NULL DEFAULT 'free',
  `plan_name`        VARCHAR(128)  NOT NULL DEFAULT '免费体验版',
  `daily_free_bonus` INT           NOT NULL DEFAULT 0,
  `seat_limit`       INT           NOT NULL DEFAULT 1,
  `expires_at`       DATETIME      NULL,
  `updated_at`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_membership_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户有效会员权益表';

-- 7. Add template_docx_path column to paper_format_templates (safe idempotent alter)
SET @col_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paper_format_templates' AND COLUMN_NAME = 'template_docx_path'
);
SET @sql_stmt = IF(@col_exists = 0,
  'ALTER TABLE `paper_format_templates` ADD COLUMN `template_docx_path` VARCHAR(255) NOT NULL DEFAULT '''' COMMENT ''上传的高校/期刊真实 Word 母版路径'' AFTER `rules_json`',
  'SELECT 1');
PREPARE stmt FROM @sql_stmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 8. Seed Commercial Plans
INSERT IGNORE INTO `commercial_plans`
(`code`, `name`, `plan_type`, `badge`, `price_yuan`, `original_yuan`, `grant_balance`, `duration_days`, `seat_limit`, `daily_free_bonus`, `features_json`, `sort_order`, `is_enabled`) VALUES
('pack_boost_29', '算力加油包（29元）', 'credit_pack', '随用随充', 29.00, 39.00, 35.00, 0, 1, 0,
 '["即时到账 ¥35.00 算力余额（多送 ¥6）","余额永久有效，适用所有大模型与导出","支持深度双模型核对与去 AI 味精修"]', 10, 1),
('semester_pro_99', '硕博学期卡（推荐）', 'subscription', '最受欢迎', 99.00, 199.00, 120.00, 180, 1, 30,
 '["180 天有效，覆盖开题/中期/毕业全周期","赠送 ¥120 算力余额 + 每日额外 +30 次免费额度","无限次精读矩阵、三线表出图、Word母版套版与答辩 PPTX","含「学术去 AI 味」与独立只读异构三门禁核对"]', 20, 1),
('annual_scholar_299', '年度学术 Pro', 'subscription', '高频投稿', 299.00, 499.00, 400.00, 365, 1, 80,
 '["365 天有效，赠送 ¥400 高阶模型算力余额","每日额外 +80 次免费额度，SSE 极速流式改稿","优先路由顶配模型 + 审稿 Rebuttal 深度精修"]', 30, 1),
('lab_team_2999', '课题组协同年卡（15席位）', 'lab_team', '导师经费报销', 2999.00, 4999.00, 3600.00, 365, 15, 200,
 '["支持 15 名研究生共用，导师免登录无限批注","赠送 ¥3600 课题组公共算力池，可开科研服务发票","支持导入本院/本组专属 Word 母版与学科 Skills 包"]', 40, 1);

-- 9. Seed Payment Channels
INSERT IGNORE INTO `commercial_payment_channels` (`code`, `name`, `mode`, `app_id`, `mch_id`, `api_secret`, `notify_url`, `is_enabled`) VALUES
('sandbox_instant', '沙箱体验支付（零配置即刻体验）', 'sandbox', 'sandbox_airs', 'mch_sandbox', '', '', 1),
('wechat_pay', '微信支付 Native / JSAPI', 'sandbox', '', '', '', '/api/v1/commercial/notify/wechat', 0),
('alipay', '支付宝当面付 / 电脑网站支付', 'sandbox', '', '', '', '/api/v1/commercial/notify/alipay', 0),
('stripe', 'Stripe 国际信用卡（海外学者）', 'sandbox', '', '', '', '/api/v1/commercial/notify/stripe', 0);

-- 10. Seed Per-Action Pricing Rules
INSERT IGNORE INTO `commercial_pricing_rules` (`action_code`, `action_name`, `price_yuan`, `free_daily_quota`, `is_enabled`) VALUES
('writing_polish',   '写作台 AI 润色 / 扩写 / 英译 / 初稿', 0.50, 10, 1),
('writing_humanize', '学术去 AI 味 / 降重精修（Humanize）', 0.80, 6,  1),
('verifier_audit',   '独立只读异构核对 Agent 深度审查',     1.00, 5,  1),
('rebuttal_draft',   '审稿意见 Rebuttal 逐点草拟',         0.60, 8,  1),
('course_report',    '组会 / 开题 / 答辩 PPT 大纲与讲稿',   0.80, 5,  1),
('pdf_import',       'PDF 论文高精度解析与精读矩阵入库',   0.50, 10, 1),
('docx_export',      '高校母版 Word (.docx) 成品导出',     0.00, 50, 1);

-- 11. Seed Infrastructure & Commercial Settings in admin_system_settings
INSERT IGNORE INTO `admin_system_settings` (`setting_key`, `setting_value`, `group_name`, `description`) VALUES
('billing_enforce_enabled', 'true', 'commercial', '是否启用真实额度拦截与按次扣费（超过每日免费配额后扣余额）'),
('ai_disclosure_auto_append', 'true', 'compliance', '导出 Word/Markdown 时默认附带《AI 辅助科研透明披露附录》'),
('pdf_parser_provider', 'builtin_go', 'infrastructure', 'PDF 解析引擎：builtin_go | mineru | grobid | pymupdf_service'),
('pdf_parser_endpoint', '', 'infrastructure', '外部高精度 PDF 解析服务地址（如 http://127.0.0.1:8000/parse 或 GROBID URL）'),
('pdf_parser_api_key', '', 'infrastructure', '外部 PDF 解析服务 API Key（选填）'),
('storage_provider', 'local', 'infrastructure', '文件对象存储方式：local | aliyun_oss | s3'),
('storage_bucket', '', 'infrastructure', '对象存储 Bucket 名称'),
('storage_endpoint', '', 'infrastructure', '对象存储 Endpoint（如 oss-cn-hangzhou.aliyuncs.com）'),
('storage_access_key', '', 'infrastructure', '对象存储 AccessKey / Secret（建议生产填密钥）'),
('notify_email_smtp_host', '', 'infrastructure', 'SMTP 邮件验证码服务器（如 smtp.exmail.qq.com:465）'),
('notify_email_from', '', 'infrastructure', '发件人邮箱地址'),
('notify_sms_provider', 'mock', 'infrastructure', '短信验证码服务商：mock | aliyun_sms | tencent_sms');

-- 12. Seed New Skill: write.humanize (学术去 AI 味 / 降重) + Mount on research_agent
INSERT IGNORE INTO `ai_skills` (`code`, `display_name`, `category`, `when_to_use`, `skill_md`, `allowed_tools`, `discipline_tags`, `scene_binding`, `version`, `is_enabled`) VALUES
('write.humanize', '学术去 AI 味与降重（Humanize）', '写作与导出',
 '论文初稿或润色稿存在明显大模型模板腔（如“综上所述/值得注意的是/赋能/显著提升”）、句式排比单一或担心 AIGC 率过高时使用。',
 '# write.humanize — 学术去 AI 味与结构性降重规范\n\n## 目标\n在不改变核心学术事实、不丢失任何 `[@bibtex_key]` 引用键、不篡改实验统计数值的前提下，彻底消除高频大模型表达痕迹，重写为贴近顶刊/优秀硕博论文的克制、自然、人类研究者行文风格。\n\n## 强制执行步骤\n1. **清理 AI 高频套话**：替换「综上所述、值得注意的是、显而易见、毫无疑问、赋能、范式转移、深刻揭示、至关重要、不仅如此、从而大幅提升了」等模板词，改用具体机制因果连接。\n2. **打破机械排比与总-分-总八股**：合并或重排对称三段式句子，交替使用短句判断与带限定条件的复合学术从句，模拟真实作者逐步推演的思考节奏。\n3. **主语具体化**：将空泛主语（「本文方法」「该技术」）替换为具体模块、变量或观察对象（如「引入重排约束后的检索流水线」「在三组随机种子下的消融均值」）。\n4. **收窄绝对化语气**：把无依据的强断言降级为严谨学术限定语（如「在当前基准设定下表现出更低的方差」）。\n\n## 硬性禁令\n- 严禁删除、改写或伪造任何 `[@bibtex_key]` 引用键。\n- 严禁修改任何数字、百分比、样本量 N 或 p-value。\n- 直接输出改写后的正文（Markdown），不要附带多余寒暄。',
 '', 'all', 'writing_humanize', '2.0.0', 1);

INSERT IGNORE INTO `ai_agent_skill_bindings` (`agent_id`, `skill_id`, `priority`, `is_enabled`)
SELECT 1, id, 135, 1 FROM `ai_skills` WHERE `code` = 'write.humanize';

-- 13. Upgrade High-Frequency Core Skills to Production-Grade Rigorous SKILL.md (v2.0.0)
UPDATE `ai_skills` SET `version` = '2.0.0', `skill_md` = '# write.revise — 顶刊级局部对比改稿协议 (v2.0)\n\n## 角色定位\n你正在协助研究生或青年学者修改学术论文的指定章节，输出将进入 Diff 审阅视图供作者逐行决定是否采纳。\n\n## 执行协议\n1. **证据锁保护**：逐一盘点原文中出现的所有 `[@bibtex_key]`、`\\cite{...}` 与定量数值（均值、标准差、p 值、样本量），修订后必须 100% 完整保留，不得静默删改。\n2. **按模式精准执行**：\n   - `polish`：提升学术严谨性、消除口语化与模糊指代，强化句间逻辑衔接（因果/转折/让步）。\n   - `expand`：围绕原文既有论点补充机制解释、方法假设前提、边界条件或与已入库文献的对比讨论，禁止凭空引入未入库文献。\n   - `condense`：压缩重复铺垫与修饰语，保持信息密度提高 30% 以上而论断不残缺。\n   - `translate_en`：按 IEEE/ACM/Nature/NEJM 对应学科惯用英文学术表达翻译，避免中式逐字直译，保持术语前后一致。\n3. **过度主张降级**：遇到「彻底解决」「首次证明」「完美克服」等高风险措辞，主动收窄为可被证据支撑的表述。\n\n## 严禁事项\n- 严禁编造不在可用文献键列表中的引用。\n- 严禁伪造尚未执行的实验结果。'
WHERE `code` = 'write.revise';

UPDATE `ai_skills` SET `version` = '2.0.0', `skill_md` = '# gate.evidence — 独立只读证据与论断审查协议 (v2.0 · Read-Only)\n\n## 安全声明\n你运行在严格只读模式（`read_only`），**禁止**替作者直接重写正文，只输出可定位、可核验的审稿级问题清单。\n\n## 四维核查清单\n1. **引用真实性门禁**：检查正文所有 `[@key]` 与 `\\cite{key}` 是否全部命中已入库精读矩阵；标出全部悬空引用、无出处事实断言。\n2. **论断边界门禁（Claim Calibration）**：识别越界夸大词（如彻底解决、全面超越、唯一方法、证明因果），核对是否与现有样本量、显著性检验口径匹配。\n3. **数值与图表一致性门禁**：核对正文所述提升幅度、指标名、样本量与实验统计产物是否存在前后矛盾。\n4. **学术合规与可复现门禁**：检查是否缺失基线细节、实验边界条件或局限性讨论。\n\n## 输出格式\n按「阻断项 Blocker / 警告项 Warning / 建议项 Suggestion」分组输出，每条必须指出具体定位句与最小修复动作。'
WHERE `code` = 'gate.evidence';

UPDATE `ai_skills` SET `version` = '2.0.0', `skill_md` = '# rebuttal.respond — 顶会/顶刊审稿修回 Rebuttal 撰写协议 (v2.0)\n\n## 撰写原则（参考 NeurIPS / Nature / IEEE 优秀修回范式）\n1. **礼貌致谢 + 精准复述**：首句诚恳感谢审稿人指出的洞见，用 1 句话精准复述其核心关切，体现真正读懂问题。\n2. **先给结论再展开证据**：采用「直接回答（TL;DR） → 方法/理论依据或补充实验数据 → 稿件具体修改位置与高亮说明」三段式结构。\n3. **区分问题类型**：\n   - 针对**误解类**：先反思是原文表述不够清晰所致，再温和澄清并承诺改写对应段落。\n   - 针对**实验/基线缺失类**：诚实说明可补充的对照实验或将未覆盖场景明确写入 Limitations，严禁编造尚未跑出的分数。\n   - 针对**Minor/排版类**：简洁致谢并明确标注修订页码/行号占位。\n\n## 禁止\n- 严禁带有防御性或对抗性语气；严禁承诺无法兑现的实验结果。'
WHERE `code` = 'rebuttal.respond';

-- Ensure demo user (id=1) has plenty of balance and an active membership for instant testing
INSERT IGNORE INTO `commercial_user_memberships` (`user_id`, `plan_code`, `plan_name`, `daily_free_bonus`, `seat_limit`, `expires_at`)
VALUES (1, 'semester_pro_99', '硕博学期卡（推荐）', 30, 1, DATE_ADD(NOW(), INTERVAL 180 DAY));
