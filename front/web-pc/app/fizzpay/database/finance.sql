CREATE TABLE IF NOT EXISTS fizzpay_balance (
    shop_id BIGINT UNSIGNED NOT NULL,
    currency VARCHAR(8) NOT NULL,
    available BIGINT NOT NULL DEFAULT 0,
    frozen BIGINT NOT NULL DEFAULT 0,
    rolling BIGINT NOT NULL DEFAULT 0,
    fixed_reserve BIGINT NOT NULL DEFAULT 0,
    receivable BIGINT NOT NULL DEFAULT 0,
    coverage_start DATE NOT NULL,
    PRIMARY KEY (shop_id, currency),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_ledger_entry (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shop_id BIGINT UNSIGNED NOT NULL,
    currency VARCHAR(8) NOT NULL,
    component VARCHAR(20) NOT NULL,
    reference VARCHAR(72) NOT NULL,
    event VARCHAR(40) NOT NULL,
    delta BIGINT NOT NULL,
    before_amount BIGINT NOT NULL,
    after_amount BIGINT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fizzpay_ledger_event (shop_id, currency, component, reference, event),
    KEY idx_fizzpay_ledger_date (shop_id, currency, component, created_at, id),
    FOREIGN KEY (shop_id, currency) REFERENCES fizzpay_balance (shop_id, currency)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_order (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shop_id BIGINT UNSIGNED NOT NULL,
    direction VARCHAR(8) NOT NULL,
    trade_no VARCHAR(72) NOT NULL,
    merchant_reference VARCHAR(72) NOT NULL,
    currency VARCHAR(8) NOT NULL,
    amount BIGINT NOT NULL,
    fee BIGINT NOT NULL DEFAULT 0,
    channel_fee BIGINT NOT NULL DEFAULT 0,
    captured BIGINT NOT NULL DEFAULT 0,
    refunded BIGINT NOT NULL DEFAULT 0,
    method VARCHAR(50) NOT NULL,
    state VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fizzpay_order_trade (trade_no),
    UNIQUE KEY uq_fizzpay_order_reference (shop_id, direction, merchant_reference),
    KEY idx_fizzpay_order_recent (shop_id, direction, created_at, id),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_platform_bank (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    currency CHAR(3) NOT NULL,
    bank VARCHAR(120) NOT NULL,
    holder VARCHAR(120) NOT NULL,
    bank_code VARCHAR(50) NOT NULL,
    account_number VARCHAR(80) NOT NULL,
    active TINYINT NOT NULL DEFAULT 1,
    active_currency CHAR(3) GENERATED ALWAYS AS (IF(active=1,currency,NULL)) STORED,
    UNIQUE KEY uq_fizzpay_active_currency (active_currency),
    UNIQUE KEY uq_fizzpay_bank_account (currency,bank_code,account_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_deposit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shop_id BIGINT UNSIGNED NOT NULL,
    bank_id BIGINT UNSIGNED NULL,
    order_id BIGINT UNSIGNED NULL,
    flow VARCHAR(32) NULL,
    payin_snapshot JSON NULL,
    reference VARCHAR(40) NOT NULL UNIQUE,
    request_key CHAR(32) NOT NULL,
    instruction JSON NOT NULL,
    currency VARCHAR(8) NOT NULL,
    amount BIGINT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
    received BIGINT NULL,
    bank_reference VARCHAR(80) NULL,
    evidence VARCHAR(120) NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME NULL,
    UNIQUE KEY uq_fizzpay_deposit_request (shop_id, request_key),
    KEY idx_fizzpay_deposit_order (order_id),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id),
    FOREIGN KEY (bank_id) REFERENCES fizzpay_platform_bank(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
