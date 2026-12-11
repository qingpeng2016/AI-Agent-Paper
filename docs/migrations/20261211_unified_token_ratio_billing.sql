-- Unified Platform Token Wallet + Multi-Model Token Ratio Mapping Engine
-- Users recharge unified platform tokens; each LLM model maps raw input/output tokens via configurable ratios.

ALTER TABLE `users`
  ADD COLUMN `token_balance` BIGINT NOT NULL DEFAULT 100000 COMMENT '用户侧统一平台 Token 余额' AFTER `wallet_balance`;

UPDATE `users` SET `token_balance` = 200000 WHERE `token_balance` = 0;

ALTER TABLE `commercial_plans`
  ADD COLUMN `grant_tokens` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '套餐赠送统一平台 Token 数' AFTER `grant_balance`;

ALTER TABLE `commercial_orders`
  ADD COLUMN `grant_tokens` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '订单到账统一平台 Token 数' AFTER `grant_balance`;

-- Backfill sensible unified token grants for seeded plans (1 元约合 50,000 标准 Token，订阅卡更优惠)
UPDATE `commercial_plans` SET `grant_tokens` = GREATEST(CAST(`grant_balance` * 50000 AS UNSIGNED), 500000) WHERE `grant_tokens` = 0 AND `price_yuan` > 0;

CREATE TABLE IF NOT EXISTS `commercial_model_token_ratios` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `model_pattern`     VARCHAR(128)    NOT NULL COMMENT '模型名称或前缀通配符，如 deepseek-chat / claude-sonnet* / *',
  `display_name`      VARCHAR(128)    NOT NULL DEFAULT '' COMMENT '展示名称',
  `provider_hint`     VARCHAR(32)     NOT NULL DEFAULT '' COMMENT '厂商标识，如 deepseek / openai / anthropic / qwen / ollama',
  `input_ratio`       DECIMAL(10,4)   NOT NULL DEFAULT 1.0000 COMMENT '输入 Token 折算倍率（1 原始输入 Token -> N 统一 Token）',
  `output_ratio`      DECIMAL(10,4)   NOT NULL DEFAULT 2.0000 COMMENT '输出 Token 折算倍率（1 原始输出 Token -> N 统一 Token）',
  `min_charge_tokens` INT UNSIGNED    NOT NULL DEFAULT 100 COMMENT '单次调用最低扣除统一 Token 数',
  `is_enabled`        TINYINT(1)      NOT NULL DEFAULT 1,
  `sort_order`        INT             NOT NULL DEFAULT 50,
  `remark`            VARCHAR(255)    NOT NULL DEFAULT '',
  `created_at`        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_model_pattern` (`model_pattern`),
  KEY `idx_ratio_sort` (`is_enabled`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='多模型原始 Token 到用户统一平台 Token 的折算倍率映射表';

INSERT IGNORE INTO `commercial_model_token_ratios`
(`model_pattern`, `display_name`, `provider_hint`, `input_ratio`, `output_ratio`, `min_charge_tokens`, `is_enabled`, `sort_order`, `remark`) VALUES
('deepseek-chat',      'DeepSeek V3 / Chat（基准模型）',     'deepseek',  1.0000,  2.0000, 100, 1, 10, '平台基准 1x 输入 / 2x 输出，高性价比写作与综述首选'),
('deepseek-reasoner',  'DeepSeek R1（深度推理）',            'deepseek',  2.5000,  8.0000, 200, 1, 15, '适合实验设计、数学推导与审稿逻辑推演'),
('qwen-turbo*',        '通义千问 Qwen-Turbo',                'qwen',      0.5000,  1.0000,  50, 1, 20, '轻量高速中文润色与摘要抽取'),
('qwen-plus*',         '通义千问 Qwen-Plus / Max',           'qwen',      1.0000,  2.5000, 100, 1, 25, '中文硕博论文与知网文献精读主力模型'),
('gpt-4o-mini*',       'OpenAI GPT-4o-mini',                 'openai',    0.8000,  2.4000, 100, 1, 30, '轻量英文学术翻译与引用格式清洗'),
('gpt-4o*',            'OpenAI GPT-4o / GPT-4.1',            'openai',    5.0000, 15.0000, 300, 1, 35, '顶会英文润色与异构核对主力'),
('o3*',                'OpenAI o3 / o1 深度推理',            'openai',   12.0000, 40.0000, 500, 1, 40, '超高深度审稿与复杂证明核验'),
('claude-3-5-haiku*',  'Anthropic Claude Haiku',             'anthropic', 1.5000,  5.0000, 100, 1, 45, '快速结构校验与去 AI 味初筛'),
('claude-sonnet*',     'Anthropic Claude Sonnet 系列',       'anthropic', 6.0000, 20.0000, 300, 1, 50, '长文英文学术表达与异构审查推荐'),
('claude-3-5-sonnet*', 'Anthropic Claude 3.5 Sonnet',        'anthropic', 6.0000, 20.0000, 300, 1, 52, '长文英文学术表达与异构审查推荐'),
('claude-opus*',       'Anthropic Claude Opus 旗舰',         'anthropic',15.0000, 50.0000, 500, 1, 55, '顶刊深度审稿与复杂全文推敲'),
('gemini-2*',          'Google Gemini 2.x / Pro',            'gemini',    2.5000,  8.0000, 150, 1, 60, '超长上下文多文献综述综合'),
('ollama/*',           '本地 Ollama / 校内私有化模型',       'ollama',    0.2000,  0.5000,  50, 1, 80, '校内私有化部署或本地算力超低折扣'),
('*',                  '其他未单独配置模型（全局兜底倍率）', '',          1.0000,  2.0000, 100, 1, 99, '未命中上方规则时自动按 1x 输入 / 2x 输出折算');

ALTER TABLE `commercial_usage_ledger`
  ADD COLUMN `billing_type`        VARCHAR(24)    NOT NULL DEFAULT 'action' COMMENT '计费类型: token | action' AFTER `action_name`,
  ADD COLUMN `model_name`          VARCHAR(128)   NOT NULL DEFAULT '' COMMENT '实际调用模型名' AFTER `billing_type`,
  ADD COLUMN `raw_in_tokens`       INT UNSIGNED   NOT NULL DEFAULT 0 COMMENT '模型原始输入 Token' AFTER `model_name`,
  ADD COLUMN `raw_out_tokens`      INT UNSIGNED   NOT NULL DEFAULT 0 COMMENT '模型原始输出 Token' AFTER `raw_in_tokens`,
  ADD COLUMN `input_ratio`         DECIMAL(10,4)  NOT NULL DEFAULT 1.0000 COMMENT '命中输入折算倍率' AFTER `raw_out_tokens`,
  ADD COLUMN `output_ratio`        DECIMAL(10,4)  NOT NULL DEFAULT 2.0000 COMMENT '命中输出折算倍率' AFTER `input_ratio`,
  ADD COLUMN `charged_tokens`      BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '实际扣除用户统一 Token 数' AFTER `output_ratio`,
  ADD COLUMN `token_balance_after` BIGINT         NOT NULL DEFAULT 0 COMMENT '扣减后用户统一 Token 余额' AFTER `charged_tokens`;
