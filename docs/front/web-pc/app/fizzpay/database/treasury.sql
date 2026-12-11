CREATE TABLE IF NOT EXISTS fizzpay_shop_legal (
    shop_id BIGINT UNSIGNED PRIMARY KEY,
    legal_name VARCHAR(120) NOT NULL,
    registration VARCHAR(80) NOT NULL,
    country CHAR(2) NOT NULL,
    evidence VARCHAR(120) NOT NULL,
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_bank_account (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    shop_id BIGINT UNSIGNED NOT NULL,
    rail VARCHAR(12) NOT NULL,
    currency VARCHAR(8) NOT NULL,
    country CHAR(2) NOT NULL,
    bank VARCHAR(120) NOT NULL,
    holder VARCHAR(120) NOT NULL,
    encrypted_account TEXT NOT NULL,
    tail VARCHAR(4) NOT NULL,
    evidence VARCHAR(120) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
    reason VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_fizzpay_bank_shop (shop_id,status),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_fx_rate (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    sell_currency VARCHAR(8) NOT NULL,
    buy_currency VARCHAR(8) NOT NULL,
    rate DECIMAL(20,10) NOT NULL,
    fee_bps INT UNSIGNED NOT NULL,
    effective_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fizzpay_fx_rate (sell_currency,buy_currency,effective_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_withdraw_quote (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    token CHAR(32) NOT NULL UNIQUE,
    shop_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    sell_currency VARCHAR(8) NOT NULL,
    buy_currency VARCHAR(8) NOT NULL,
    gross BIGINT NOT NULL,
    fee BIGINT NOT NULL,
    net BIGINT NOT NULL,
    rate DECIMAL(20,10) NOT NULL,
    expires_at DATETIME NOT NULL,
    FOREIGN KEY (shop_id) REFERENCES team_shop(id),
    FOREIGN KEY (account_id) REFERENCES fizzpay_bank_account(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_withdrawal (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    quote_id BIGINT UNSIGNED NOT NULL UNIQUE,
    reference VARCHAR(40) NOT NULL UNIQUE,
    state VARCHAR(16) NOT NULL DEFAULT 'PROCESSING',
    result_note VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    FOREIGN KEY (quote_id) REFERENCES fizzpay_withdraw_quote(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_reserve_rule (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    shop_id BIGINT UNSIGNED NOT NULL,
    currency VARCHAR(8) NOT NULL,
    rolling_bps INT UNSIGNED NOT NULL,
    hold_days INT UNSIGNED NOT NULL,
    fixed_target BIGINT NOT NULL,
    auto_fixed TINYINT NOT NULL DEFAULT 0,
    reason VARCHAR(255) NOT NULL,
    starts_at DATETIME NOT NULL,
    UNIQUE KEY uq_fizzpay_reserve_start (shop_id,currency,starts_at),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_reserve_application (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    shop_id BIGINT UNSIGNED NOT NULL,
    currency CHAR(3) NOT NULL,
    category VARCHAR(16) NOT NULL,
    amount BIGINT NOT NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    reason VARCHAR(255) NOT NULL,
    request_key CHAR(32) NOT NULL,
    state VARCHAR(20) NOT NULL DEFAULT 'PENDING',
    review_note VARCHAR(255) NOT NULL DEFAULT '',
    reviewed_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME NULL,
    UNIQUE KEY uq_fizzpay_release_request (shop_id,request_key),
    KEY idx_fizzpay_release_queue (shop_id,currency,category,state),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
