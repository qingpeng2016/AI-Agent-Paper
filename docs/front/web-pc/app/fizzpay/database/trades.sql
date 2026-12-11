CREATE TABLE IF NOT EXISTS fizzpay_order_detail (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    payment_reference VARCHAR(80) NULL,
    channel_request_reference VARCHAR(96) NULL,
    country CHAR(2) NULL,
    channel VARCHAR(80) NULL,
    party_name VARCHAR(120) NULL,
    party_hint VARCHAR(120) NULL,
    payer_id BIGINT UNSIGNED NULL,
    merchant_user_id VARCHAR(80) NULL,
    extra JSON NULL,
    FOREIGN KEY (order_id) REFERENCES fizzpay_order(id),
    KEY idx_fizzpay_payment_reference (payment_reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_order_event (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    event_code VARCHAR(50) NOT NULL,
    label VARCHAR(120) NOT NULL,
    note VARCHAR(255) NOT NULL DEFAULT '',
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES fizzpay_order(id),
    UNIQUE KEY uq_fizzpay_order_event (order_id, event_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_channel_attempt (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    sequence_no INT UNSIGNED NOT NULL,
    channel VARCHAR(80) NOT NULL,
    provider VARCHAR(80) NOT NULL,
    product VARCHAR(80) NOT NULL,
    channel_reference VARCHAR(90) NOT NULL,
    state VARCHAR(40) NOT NULL,
    evidence JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fizzpay_channel_attempt (order_id, sequence_no),
    FOREIGN KEY (order_id) REFERENCES fizzpay_order(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_statement (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    shop_id BIGINT UNSIGNED NOT NULL,
    currency VARCHAR(8) NOT NULL,
    cycle VARCHAR(10) NOT NULL,
    starts DATE NOT NULL,
    ends DATE NOT NULL,
    version INT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL,
    cutoff DATETIME NOT NULL,
    snapshot JSON NOT NULL,
    UNIQUE KEY uq_fizzpay_statement_version (shop_id,currency,cycle,starts,ends,version),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
