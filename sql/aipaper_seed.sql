INSERT INTO system_config (type, name, value) VALUES
('base','app_name','AI Paper'),
('base','app_version','v1'),
('base','site_name','AI Paper'),
('base','login_name','AI Paper'),
('base','site_theme','default'),
('base','site_host','http://127.0.0.1:8787'),
('storage','type','local'),
('storage','allow_exts','pdf,doc,docx,csv,xlsx,png,jpg');

INSERT INTO system_menu (pid, title, icon, node, url, params, target, sort, status) VALUES
(0, '学生系统', '', '', '#', '', '_self', 100, 1);
SET @stu := LAST_INSERT_ID();
INSERT INTO system_menu (pid, title, icon, node, url, params, target, sort, status) VALUES
(@stu, '我的稿件', '', 'student/home/index', 'student/home/index', '', '_self', 90, 1),
(@stu, '文献', '', 'student/work/literature', 'student/work/literature', '', '_self', 80, 1),
(@stu, '写作核对', '', 'student/work/verify', 'student/work/verify', '', '_self', 70, 1);

INSERT INTO system_menu (pid, title, icon, node, url, params, target, sort, status) VALUES
(0, '超管系统', '', '', '#', '', '_self', 90, 1);
SET @sup := LAST_INSERT_ID();
INSERT INTO system_menu (pid, title, icon, node, url, params, target, sort, status) VALUES
(@sup, '看板', '', 'super/desk/index', 'super/desk/index', '', '_self', 90, 1),
(@sup, '学科包', '', 'super/desk/packs', 'super/desk/packs', '', '_self', 80, 1),
(@sup, '运维', '', 'super/desk/ops', 'super/desk/ops', '', '_self', 10, 1);

INSERT INTO system_user (usertype, username, password, nickname, contact_mail, status, is_deleted) VALUES
('student', 'student', '41851f0f7eca72cab2733e63d658253c', '学生', 'student@local.test', 1, 0),
('super', 'super', 'feafe03d42c0e3c6da6e9f578867aac8', '超管', 'super@local.test', 1, 0),
('super', 'editor', 'edbb0e3087d149d620236cbae2ee6de0', '编辑', 'editor@local.test', 1, 0),
('super', 'viewer', '58678d129787983f231d2f3e0091e3e1', '只读', 'viewer@local.test', 1, 0);

INSERT INTO mvp_user_profiles (user_id, email, degree, major, ui_lang, writing_lang, disabled, created_at, updated_at)
SELECT id, 'student@local.test', 'master', '计算机', 'zh', 'zh', 0, NOW(3), NOW(3) FROM system_user WHERE username='student';

INSERT INTO mvp_quota_accounts (user_id, balance_runs, updated_at)
SELECT id, 20, NOW(3) FROM system_user WHERE username='student';

INSERT INTO mvp_quota_ledgers (user_id, delta, balance_after, reason, note, created_at)
SELECT id, 20, 20, 'signup_grant', '种子', NOW(3) FROM system_user WHERE username='student';

INSERT INTO mvp_admin_users (user_id, email, role, disabled, created_at)
SELECT id, 'super@local.test', 'operator', 0, NOW(3) FROM system_user WHERE username='super';
INSERT INTO mvp_admin_users (user_id, email, role, disabled, created_at)
SELECT id, 'editor@local.test', 'editor', 0, NOW(3) FROM system_user WHERE username='editor';
INSERT INTO mvp_admin_users (user_id, email, role, disabled, created_at)
SELECT id, 'viewer@local.test', 'viewer', 0, NOW(3) FROM system_user WHERE username='viewer';

INSERT INTO mvp_feature_flags (flag_key, enabled, updated_at) VALUES
('maintenance', 0, NOW(3)),
('allow_register', 1, NOW(3)),
('allow_wizard', 1, NOW(3));

INSERT INTO mvp_settings (skey, svalue, updated_at) VALUES ('signup_grant_runs', '20', NOW(3));

INSERT INTO mvp_model_routes (route_key, display_name, provider, base_url, model_name, enabled, updated_at) VALUES
('writer', 'mock-writer', 'openai_compatible', 'http://127.0.0.1', 'mock-writer-model', 1, NOW(3)),
('verifier', 'mock-verifier', 'openai_compatible', 'http://127.0.0.1', 'mock-verifier-model', 1, NOW(3));

INSERT INTO mvp_requirement_templates (code, name_zh, name_en, status, created_at, updated_at)
VALUES ('gbt_thesis', 'GB/T 毕设', 'GBT thesis', 'draft', NOW(3), NOW(3));
SET @tpl := LAST_INSERT_ID();
INSERT INTO mvp_requirement_items (template_id, item_key, title_zh, title_en, rule_json, block_export, sort) VALUES
(@tpl, 'structure', '结构', 'Structure', '{"type":"min_sections","section_keys":["abstract","intro"]}', 1, 1),
(@tpl, 'length', '篇幅', 'Length', '{"type":"max_length","zh_chars":20000,"en_words":8000}', 1, 2);

INSERT INTO mvp_requirement_snapshots (template_id, version_no, name_zh, name_en, created_by, created_at)
SELECT @tpl, 1, 'GB/T 毕设', 'GBT thesis', id, NOW(3) FROM system_user WHERE username='super';
SET @rs := LAST_INSERT_ID();
INSERT INTO mvp_requirement_snapshot_items (snapshot_id, item_key, title_zh, title_en, rule_json, block_export, sort)
SELECT @rs, item_key, title_zh, title_en, rule_json, block_export, sort FROM mvp_requirement_items WHERE template_id=@tpl;
UPDATE mvp_requirement_templates SET status='published', current_snapshot_id=@rs WHERE id=@tpl;

INSERT INTO mvp_discipline_packs (code, name_zh, name_en, status, source_codes, sandbox_mode, matrix_columns, blurb_zh, blurb_en, degree_stages, created_at, updated_at)
VALUES ('cs_ai', '计算机/AI', 'CS/AI', 'draft', '["arxiv","openalex"]', 'on',
'[{"key":"question","label_zh":"研究问题","label_en":"Question"},{"key":"method","label_zh":"方法","label_en":"Method"},{"key":"data","label_zh":"数据","label_en":"Data"},{"key":"conclusion","label_zh":"结论","label_en":"Conclusion"},{"key":"limitation","label_zh":"局限","label_en":"Limit"}]',
'可以写毕业论文与综述；有表格才能出图。', 'Thesis and review. Charts need a table.',
'["undergrad","master","phd"]', NOW(3), NOW(3));
SET @pack := LAST_INSERT_ID();

INSERT INTO mvp_scene_templates (pack_id, scene_key, name_zh, name_en, steps_json, section_keys, confirm_steps, export_block, default_target_words, allow_has_data, requirement_template_id) VALUES
(@pack, 'thesis', '毕业论文', 'Thesis',
'["intake","guideline","literature","matrix","topic","review","plan","data","claims","write","verify","export"]',
'["abstract","intro","review","method","result","discussion","conclusion"]',
'["literature","matrix","plan","claims"]', 1, 8000, 1, @tpl),
(@pack, 'review', '文献综述', 'Review',
'["intake","literature","matrix","review","write","verify","export"]',
'["abstract","intro","review","conclusion"]',
'["literature","matrix"]', 0, 6000, 0, @tpl),
(@pack, 'proposal', '开题报告', 'Proposal',
'["intake","literature","matrix","topic","plan","write","verify","export"]',
'["abstract","intro","plan"]',
'["plan"]', 0, 4000, 0, @tpl),
(@pack, 'empirical', '课程实证', 'Empirical',
'["intake","literature","matrix","plan","data","claims","write","verify","export"]',
'["abstract","method","result","discussion"]',
'["plan","claims"]', 1, 5000, 1, @tpl);

INSERT INTO mvp_pack_snapshots (pack_id, version_no, payload_json, created_by, created_at)
SELECT @pack, 1, CONCAT('{"code":"cs_ai","name_zh":"计算机/AI","name_en":"CS/AI","sources":["arxiv","openalex"],"sandbox_mode":"on","blurb_zh":"可以写毕业论文与综述；有表格才能出图。","blurb_en":"Thesis and review.","scenes":{"thesis":{"name_zh":"毕业论文","name_en":"Thesis","steps":["intake","guideline","literature","matrix","topic","review","plan","data","claims","write","verify","export"],"section_keys":["abstract","intro","review","method","result","discussion","conclusion"],"confirm":["literature","matrix","plan","claims"],"export_block":true,"default_target_words":8000,"allow_has_data":true,"requirement_snapshot_id":', @rs, '},"review":{"name_zh":"文献综述","name_en":"Review","steps":["intake","literature","matrix","review","write","verify","export"],"section_keys":["abstract","intro","review","conclusion"],"confirm":["literature","matrix"],"export_block":false,"default_target_words":6000,"allow_has_data":false,"requirement_snapshot_id":', @rs, '},"proposal":{"name_zh":"开题报告","name_en":"Proposal","steps":["intake","literature","matrix","topic","plan","write","verify","export"],"section_keys":["abstract","intro","plan"],"confirm":["plan"],"export_block":false,"default_target_words":4000,"allow_has_data":false,"requirement_snapshot_id":', @rs, '},"empirical":{"name_zh":"课程实证","name_en":"Empirical","steps":["intake","literature","matrix","plan","data","claims","write","verify","export"],"section_keys":["abstract","method","result","discussion"],"confirm":["plan","claims"],"export_block":true,"default_target_words":5000,"allow_has_data":true,"requirement_snapshot_id":', @rs, '}}}'),
id, NOW(3) FROM system_user WHERE username='super';
SET @snap := LAST_INSERT_ID();
UPDATE mvp_discipline_packs SET status='published', current_snapshot_id=@snap WHERE id=@pack;
