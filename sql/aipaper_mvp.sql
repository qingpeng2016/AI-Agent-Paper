ALTER TABLE system_user MODIFY contact_mail VARCHAR(190) NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS mvp_user_profiles (
  user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  email VARCHAR(190) NULL,
  phone VARCHAR(32) NULL,
  degree VARCHAR(16) NOT NULL,
  major VARCHAR(128) NOT NULL DEFAULT '',
  ui_lang VARCHAR(8) NOT NULL DEFAULT 'zh',
  writing_lang VARCHAR(8) NOT NULL DEFAULT 'zh',
  disabled TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  UNIQUE KEY uk_email (email),
  UNIQUE KEY uk_phone (phone)
);

CREATE TABLE IF NOT EXISTS mvp_admin_users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  email VARCHAR(190) NOT NULL,
  role VARCHAR(16) NOT NULL,
  disabled TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL,
  UNIQUE KEY uk_admin_user (user_id)
);

CREATE TABLE IF NOT EXISTS mvp_quota_accounts (
  user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  balance_runs INT NOT NULL DEFAULT 0,
  updated_at DATETIME(3) NOT NULL
);

CREATE TABLE IF NOT EXISTS mvp_quota_ledgers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  delta INT NOT NULL,
  balance_after INT NOT NULL,
  reason VARCHAR(32) NOT NULL,
  ref_type VARCHAR(32) NULL,
  ref_id BIGINT UNSIGNED NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME(3) NOT NULL,
  KEY idx_user_time (user_id, created_at)
);

CREATE TABLE IF NOT EXISTS mvp_feature_flags (
  flag_key VARCHAR(64) NOT NULL PRIMARY KEY,
  enabled TINYINT NOT NULL DEFAULT 0,
  updated_by BIGINT UNSIGNED NULL,
  updated_at DATETIME(3) NOT NULL
);

CREATE TABLE IF NOT EXISTS mvp_settings (
  skey VARCHAR(64) NOT NULL PRIMARY KEY,
  svalue VARCHAR(255) NOT NULL,
  updated_at DATETIME(3) NOT NULL
);

CREATE TABLE IF NOT EXISTS mvp_discipline_packs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(64) NOT NULL,
  name_zh VARCHAR(128) NOT NULL,
  name_en VARCHAR(128) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'draft',
  source_codes JSON NOT NULL,
  sandbox_mode VARCHAR(8) NOT NULL DEFAULT 'off',
  matrix_columns JSON NOT NULL,
  blurb_zh VARCHAR(500) NOT NULL DEFAULT '',
  blurb_en VARCHAR(500) NOT NULL DEFAULT '',
  degree_stages JSON NOT NULL,
  current_snapshot_id BIGINT UNSIGNED NULL,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  UNIQUE KEY uk_code (code)
);

CREATE TABLE IF NOT EXISTS mvp_requirement_templates (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(64) NOT NULL,
  name_zh VARCHAR(128) NOT NULL,
  name_en VARCHAR(128) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'draft',
  sample_file_uri VARCHAR(255) NULL,
  current_snapshot_id BIGINT UNSIGNED NULL,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  UNIQUE KEY uk_tpl_code (code)
);

CREATE TABLE IF NOT EXISTS mvp_requirement_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  template_id BIGINT UNSIGNED NOT NULL,
  item_key VARCHAR(32) NOT NULL,
  title_zh VARCHAR(255) NOT NULL,
  title_en VARCHAR(255) NOT NULL,
  rule_json JSON NOT NULL,
  block_export TINYINT NOT NULL DEFAULT 0,
  sort INT NOT NULL DEFAULT 0,
  KEY idx_tpl (template_id)
);

CREATE TABLE IF NOT EXISTS mvp_requirement_snapshots (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  template_id BIGINT UNSIGNED NOT NULL,
  version_no INT NOT NULL,
  name_zh VARCHAR(128) NOT NULL,
  name_en VARCHAR(128) NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(3) NOT NULL,
  UNIQUE KEY uk_tpl_ver (template_id, version_no)
);

CREATE TABLE IF NOT EXISTS mvp_requirement_snapshot_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  snapshot_id BIGINT UNSIGNED NOT NULL,
  item_key VARCHAR(32) NOT NULL,
  title_zh VARCHAR(255) NOT NULL,
  title_en VARCHAR(255) NOT NULL,
  rule_json JSON NOT NULL,
  block_export TINYINT NOT NULL DEFAULT 0,
  sort INT NOT NULL DEFAULT 0,
  KEY idx_snap (snapshot_id)
);

CREATE TABLE IF NOT EXISTS mvp_scene_templates (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pack_id BIGINT UNSIGNED NOT NULL,
  scene_key VARCHAR(32) NOT NULL,
  name_zh VARCHAR(128) NOT NULL,
  name_en VARCHAR(128) NOT NULL,
  steps_json JSON NOT NULL,
  section_keys JSON NOT NULL,
  confirm_steps JSON NOT NULL,
  export_block TINYINT NOT NULL DEFAULT 0,
  default_target_words INT NOT NULL DEFAULT 8000,
  allow_has_data TINYINT NOT NULL DEFAULT 1,
  requirement_template_id BIGINT UNSIGNED NULL,
  UNIQUE KEY uk_pack_scene (pack_id, scene_key)
);

CREATE TABLE IF NOT EXISTS mvp_pack_snapshots (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pack_id BIGINT UNSIGNED NOT NULL,
  version_no INT NOT NULL,
  payload_json JSON NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(3) NOT NULL,
  UNIQUE KEY uk_pack_ver (pack_id, version_no)
);

CREATE TABLE IF NOT EXISTS mvp_publish_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  target_type VARCHAR(32) NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  snapshot_id BIGINT UNSIGNED NOT NULL,
  action VARCHAR(16) NOT NULL,
  admin_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(3) NOT NULL
);

CREATE TABLE IF NOT EXISTS mvp_model_routes (
  route_key VARCHAR(16) NOT NULL PRIMARY KEY,
  display_name VARCHAR(128) NOT NULL,
  provider VARCHAR(32) NOT NULL,
  base_url VARCHAR(255) NOT NULL DEFAULT '',
  model_name VARCHAR(128) NOT NULL,
  enabled TINYINT NOT NULL DEFAULT 1,
  updated_at DATETIME(3) NOT NULL
);

CREATE TABLE IF NOT EXISTS mvp_manuscripts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  pack_snapshot_id BIGINT UNSIGNED NOT NULL,
  scene_key VARCHAR(32) NOT NULL,
  requirement_snapshot_id BIGINT UNSIGNED NULL,
  title VARCHAR(200) NOT NULL,
  writing_lang VARCHAR(8) NOT NULL,
  entry_mode VARCHAR(16) NOT NULL,
  target_words INT NOT NULL,
  has_data TINYINT NOT NULL DEFAULT 0,
  status VARCHAR(32) NOT NULL DEFAULT 'draft',
  literature_version_id BIGINT UNSIGNED NULL,
  plan_frozen_at DATETIME(3) NULL,
  claims_confirmed_at DATETIME(3) NULL,
  deleted_at DATETIME(3) NULL,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  KEY idx_user (user_id, deleted_at, updated_at)
);

CREATE TABLE IF NOT EXISTS mvp_wizard_sessions (
  manuscript_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  step_key VARCHAR(32) NOT NULL,
  confirmed_json JSON NOT NULL,
  updated_at DATETIME(3) NOT NULL
);

CREATE TABLE IF NOT EXISTS mvp_guideline_files (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  file_uri VARCHAR(255) NOT NULL,
  confirmed_at DATETIME(3) NULL,
  created_at DATETIME(3) NOT NULL,
  KEY idx_ms (manuscript_id)
);

CREATE TABLE IF NOT EXISTS mvp_guideline_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  file_id BIGINT UNSIGNED NOT NULL,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  item_key VARCHAR(32) NOT NULL,
  title VARCHAR(255) NOT NULL,
  rule_json JSON NOT NULL,
  block_export TINYINT NOT NULL DEFAULT 0,
  accepted TINYINT NOT NULL DEFAULT 0,
  KEY idx_ms (manuscript_id)
);

CREATE TABLE IF NOT EXISTS mvp_literature_searches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  query_text VARCHAR(500) NOT NULL,
  year_from INT NULL,
  year_to INT NULL,
  sources_json JSON NOT NULL,
  created_at DATETIME(3) NOT NULL,
  KEY idx_ms (manuscript_id)
);

CREATE TABLE IF NOT EXISTS mvp_literature_hits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  search_id BIGINT UNSIGNED NOT NULL,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  source_code VARCHAR(32) NOT NULL,
  title VARCHAR(500) NOT NULL,
  year INT NULL,
  authors VARCHAR(500) NOT NULL DEFAULT '',
  doi VARCHAR(255) NULL,
  url VARCHAR(500) NULL,
  abstract_text TEXT NULL,
  included_item_id BIGINT UNSIGNED NULL,
  KEY idx_search (search_id)
);

CREATE TABLE IF NOT EXISTS mvp_literature_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  origin VARCHAR(16) NOT NULL,
  source_code VARCHAR(32) NULL,
  title VARCHAR(500) NOT NULL DEFAULT '',
  year INT NULL,
  authors VARCHAR(500) NOT NULL DEFAULT '',
  doi VARCHAR(255) NULL,
  source_lang VARCHAR(8) NOT NULL DEFAULT 'en',
  parse_status VARCHAR(32) NOT NULL,
  file_uri VARCHAR(255) NULL,
  included TINYINT NOT NULL DEFAULT 1,
  excerpt TEXT NULL,
  page_no INT NULL,
  created_at DATETIME(3) NOT NULL,
  KEY idx_ms (manuscript_id, included)
);

CREATE TABLE IF NOT EXISTS mvp_literature_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  version_no INT NOT NULL,
  created_at DATETIME(3) NOT NULL,
  UNIQUE KEY uk_ms_ver (manuscript_id, version_no)
);

CREATE TABLE IF NOT EXISTS mvp_literature_version_items (
  version_id BIGINT UNSIGNED NOT NULL,
  item_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (version_id, item_id)
);

CREATE TABLE IF NOT EXISTS mvp_matrix_rows (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  version_id BIGINT UNSIGNED NOT NULL,
  item_id BIGINT UNSIGNED NOT NULL,
  question TEXT NULL,
  method TEXT NULL,
  data_text TEXT NULL,
  conclusion TEXT NULL,
  limitation TEXT NULL,
  excerpt TEXT NULL,
  page_no INT NULL,
  edited TINYINT NOT NULL DEFAULT 0,
  locked TINYINT NOT NULL DEFAULT 0,
  UNIQUE KEY uk_ver_item (version_id, item_id)
);

CREATE TABLE IF NOT EXISTS mvp_topic_options (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(200) NOT NULL,
  note VARCHAR(500) NOT NULL DEFAULT '',
  selected TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL,
  KEY idx_ms (manuscript_id)
);

CREATE TABLE IF NOT EXISTS mvp_topic_gaps (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  body VARCHAR(1000) NOT NULL,
  ref_item_id BIGINT UNSIGNED NOT NULL,
  KEY idx_ms (manuscript_id)
);

CREATE TABLE IF NOT EXISTS mvp_reviews (
  manuscript_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  body_md MEDIUMTEXT NOT NULL,
  confirmed_at DATETIME(3) NULL,
  updated_at DATETIME(3) NOT NULL
);

CREATE TABLE IF NOT EXISTS mvp_plans (
  manuscript_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  question TEXT NOT NULL,
  design_text TEXT NOT NULL,
  metrics_text TEXT NOT NULL,
  data_needs TEXT NOT NULL,
  updated_at DATETIME(3) NOT NULL
);

CREATE TABLE IF NOT EXISTS mvp_data_files (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  file_uri VARCHAR(255) NOT NULL,
  sha256 CHAR(64) NOT NULL,
  columns_json JSON NOT NULL,
  preview_json JSON NOT NULL,
  created_at DATETIME(3) NOT NULL,
  KEY idx_ms (manuscript_id)
);

CREATE TABLE IF NOT EXISTS mvp_sandbox_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  data_file_id BIGINT UNSIGNED NOT NULL,
  chart VARCHAR(16) NOT NULL,
  stats_json JSON NOT NULL,
  table_uri VARCHAR(255) NULL,
  figure_uri VARCHAR(255) NULL,
  created_at DATETIME(3) NOT NULL,
  KEY idx_ms (manuscript_id, created_at)
);

CREATE TABLE IF NOT EXISTS mvp_claims (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  code VARCHAR(16) NOT NULL,
  title VARCHAR(255) NOT NULL,
  status VARCHAR(16) NOT NULL,
  matrix_row_id BIGINT UNSIGNED NULL,
  sandbox_run_id BIGINT UNSIGNED NULL,
  sort INT NOT NULL DEFAULT 0,
  KEY idx_ms (manuscript_id)
);

CREATE TABLE IF NOT EXISTS mvp_sections (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  section_key VARCHAR(32) NOT NULL,
  body_md MEDIUMTEXT NOT NULL,
  placeholder TINYINT NOT NULL DEFAULT 0,
  updated_at DATETIME(3) NOT NULL,
  UNIQUE KEY uk_ms_sec (manuscript_id, section_key)
);

CREATE TABLE IF NOT EXISTS mvp_section_locks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  section_id BIGINT UNSIGNED NOT NULL,
  span_id VARCHAR(64) NOT NULL,
  locked TINYINT NOT NULL DEFAULT 1,
  UNIQUE KEY uk_span (section_id, span_id)
);

CREATE TABLE IF NOT EXISTS mvp_diffs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  section_key VARCHAR(32) NOT NULL,
  instruction VARCHAR(1000) NOT NULL,
  before_md MEDIUMTEXT NOT NULL,
  after_md MEDIUMTEXT NOT NULL,
  resolution VARCHAR(16) NOT NULL DEFAULT 'open',
  created_at DATETIME(3) NOT NULL,
  KEY idx_ms (manuscript_id)
);

CREATE TABLE IF NOT EXISTS mvp_terms (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  term_zh VARCHAR(128) NOT NULL,
  term_en VARCHAR(128) NOT NULL,
  KEY idx_ms (manuscript_id)
);

CREATE TABLE IF NOT EXISTS mvp_step_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  step_key VARCHAR(32) NOT NULL,
  engine VARCHAR(16) NOT NULL DEFAULT 'mock',
  status VARCHAR(16) NOT NULL,
  model_name VARCHAR(128) NOT NULL DEFAULT '',
  result_json JSON NULL,
  error_message VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME(3) NOT NULL,
  finished_at DATETIME(3) NULL,
  KEY idx_ms (manuscript_id, created_at),
  KEY idx_running (manuscript_id, step_key, status)
);

CREATE TABLE IF NOT EXISTS mvp_verify_reports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  section_key VARCHAR(32) NOT NULL DEFAULT '',
  verify_mode VARCHAR(8) NOT NULL DEFAULT 'L1',
  writer_model VARCHAR(128) NOT NULL DEFAULT '',
  verifier_model VARCHAR(128) NOT NULL DEFAULT '',
  created_at DATETIME(3) NOT NULL,
  KEY idx_ms (manuscript_id, created_at)
);

CREATE TABLE IF NOT EXISTS mvp_verify_issues (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  report_id BIGINT UNSIGNED NOT NULL,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  section_key VARCHAR(32) NOT NULL DEFAULT '',
  severity VARCHAR(16) NOT NULL,
  issue_type VARCHAR(32) NOT NULL,
  message VARCHAR(1000) NOT NULL,
  quote VARCHAR(500) NOT NULL DEFAULT '',
  resolution VARCHAR(16) NOT NULL DEFAULT 'open',
  waive_reason VARCHAR(500) NOT NULL DEFAULT '',
  KEY idx_report (report_id)
);

CREATE TABLE IF NOT EXISTS mvp_exports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  manuscript_id BIGINT UNSIGNED NOT NULL,
  formats_json JSON NOT NULL,
  gate_status VARCHAR(16) NOT NULL,
  file_uri VARCHAR(255) NOT NULL,
  created_at DATETIME(3) NOT NULL,
  KEY idx_ms (manuscript_id, created_at)
);
