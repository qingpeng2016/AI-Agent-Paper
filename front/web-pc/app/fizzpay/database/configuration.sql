CREATE TABLE IF NOT EXISTS fizzpay_method_category (
    code VARCHAR(40) PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    description VARCHAR(255) NOT NULL DEFAULT '',
    sort_order INT NOT NULL DEFAULT 100,
    UNIQUE KEY uq_fizzpay_category_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_payment_method (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    kind VARCHAR(8) NOT NULL,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(120) NOT NULL,
    flows JSON NOT NULL,
    default_flow VARCHAR(32) NOT NULL,
    category VARCHAR(40) NOT NULL,
    countries JSON NOT NULL,
    currencies JSON NOT NULL,
    required_fields JSON NOT NULL,
    documents JSON NOT NULL,
    refundable TINYINT NOT NULL DEFAULT 0,
    active TINYINT NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 100,
    UNIQUE KEY uq_fizzpay_method_code (kind,code),
    UNIQUE KEY uq_fizzpay_method_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_upstream_adapter (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    code VARCHAR(64) NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    provider_family VARCHAR(32) NOT NULL DEFAULT '',
    kind VARCHAR(8) NOT NULL DEFAULT 'PAYIN',
    runtimes VARCHAR(32) NOT NULL DEFAULT 'go,php',
    capabilities JSON NOT NULL,
    credential_profile VARCHAR(32) NOT NULL DEFAULT 'none',
    state VARCHAR(12) NOT NULL DEFAULT 'ACTIVE',
    sort_order INT NOT NULL DEFAULT 100,
    UNIQUE KEY uq_fizzpay_upstream_adapter_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_channel (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    code VARCHAR(48) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    provider VARCHAR(60) NOT NULL,
    upstream_adapter_id BIGINT UNSIGNED NULL,
    state VARCHAR(12) NOT NULL DEFAULT 'DRAFT',
    allocation VARCHAR(12) NOT NULL DEFAULT 'OPEN',
    priority INT UNSIGNED NOT NULL DEFAULT 100,
    weight INT UNSIGNED NOT NULL DEFAULT 1,
    public_client VARCHAR(120) NOT NULL DEFAULT '',
    encrypted_secret TEXT NULL,
    encrypted_signing TEXT NULL,
    secret_tail VARCHAR(4) NULL,
    api_base_url VARCHAR(255) NOT NULL DEFAULT '',
    upstream_env VARCHAR(16) NOT NULL DEFAULT '',
    required_fields JSON NOT NULL,
    documents JSON NOT NULL,
    FOREIGN KEY (upstream_adapter_id) REFERENCES fizzpay_upstream_adapter(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_upstream_platform (
    provider VARCHAR(32) NOT NULL,
    api_base_url VARCHAR(255) NOT NULL DEFAULT 'https://openplatform-sandbox.gateapi.io',
    upstream_env VARCHAR(16) NOT NULL DEFAULT 'sandbox',
    callback_url VARCHAR(500) NOT NULL DEFAULT '',
    updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (provider)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_channel_capability (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    channel_id BIGINT UNSIGNED NOT NULL,
    method_id BIGINT UNSIGNED NOT NULL,
    flow VARCHAR(32) NOT NULL,
    currency VARCHAR(8) NOT NULL,
    country VARCHAR(2) NOT NULL DEFAULT '',
    minimum BIGINT NOT NULL DEFAULT 1,
    maximum BIGINT NULL,
    FOREIGN KEY (channel_id) REFERENCES fizzpay_channel(id),
    FOREIGN KEY (method_id) REFERENCES fizzpay_payment_method(id),
    UNIQUE KEY uq_fizzpay_capability (channel_id,method_id,flow,currency,country)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_channel_shop (
    channel_id BIGINT UNSIGNED NOT NULL,
    shop_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (channel_id,shop_id),
    FOREIGN KEY (channel_id) REFERENCES fizzpay_channel(id),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_plan (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    code VARCHAR(48) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(255) NOT NULL DEFAULT '',
    version INT UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_plan_method (
    plan_id BIGINT UNSIGNED NOT NULL,
    method_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (plan_id,method_id),
    FOREIGN KEY (plan_id) REFERENCES fizzpay_plan(id) ON DELETE CASCADE,
    FOREIGN KEY (method_id) REFERENCES fizzpay_payment_method(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_plan_shop (
    plan_id BIGINT UNSIGNED NOT NULL,
    shop_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (plan_id,shop_id),
    UNIQUE KEY uq_fizzpay_plan_shop_merchant (shop_id),
    FOREIGN KEY (plan_id) REFERENCES fizzpay_plan(id),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_fee_template (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    plan_id BIGINT UNSIGNED NOT NULL,
    method_id BIGINT UNSIGNED NOT NULL,
    currency VARCHAR(8) NOT NULL DEFAULT '',
    bps INT UNSIGNED NOT NULL,
    fixed_minor BIGINT NOT NULL,
    UNIQUE KEY uq_fizzpay_fee_dimension (plan_id,method_id,currency),
    FOREIGN KEY (plan_id) REFERENCES fizzpay_plan(id) ON DELETE CASCADE,
    FOREIGN KEY (method_id) REFERENCES fizzpay_payment_method(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_shop_fee (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    shop_id BIGINT UNSIGNED NOT NULL,
    method_id BIGINT UNSIGNED NOT NULL,
    channel_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    currency VARCHAR(8) NOT NULL,
    bps INT UNSIGNED NOT NULL,
    fixed_minor BIGINT NOT NULL,
    fixed_currency VARCHAR(8) NOT NULL,
    starts_at DATETIME NOT NULL,
    UNIQUE KEY uq_fizzpay_shop_fee_version (shop_id,method_id,channel_id,currency,starts_at),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id),
    FOREIGN KEY (method_id) REFERENCES fizzpay_payment_method(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_shop_method_display (
    shop_id BIGINT UNSIGNED NOT NULL,
    method_id BIGINT UNSIGNED NOT NULL,
    visible TINYINT NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 100,
    PRIMARY KEY (shop_id,method_id),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id),
    FOREIGN KEY (method_id) REFERENCES fizzpay_payment_method(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
