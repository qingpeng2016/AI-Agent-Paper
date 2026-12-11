CREATE TABLE IF NOT EXISTS fizzpay_checkout_session (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    token CHAR(48) NOT NULL UNIQUE,
    submitted_csrf CHAR(32) NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    credential_id BIGINT UNSIGNED NULL,
    success_url VARCHAR(700) NOT NULL,
    cancel_url VARCHAR(700) NOT NULL,
    locale VARCHAR(12) NOT NULL,
    brand_snapshot JSON NULL,
    state VARCHAR(20) NOT NULL DEFAULT 'OPEN',
    ready_at DATETIME NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_fizzpay_checkout_order (order_id,state),
    FOREIGN KEY (order_id) REFERENCES fizzpay_order(id),
    FOREIGN KEY (credential_id) REFERENCES fizzpay_credential(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_reserve_hold (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    shop_id BIGINT UNSIGNED NOT NULL,
    currency VARCHAR(8) NOT NULL,
    rule_id BIGINT UNSIGNED NOT NULL,
    source VARCHAR(72) NOT NULL,
    principal BIGINT NOT NULL,
    amount BIGINT NOT NULL,
    remaining BIGINT NOT NULL,
    releases_at DATETIME NOT NULL,
    UNIQUE KEY uq_fizzpay_reserve_hold (shop_id,currency,source),
    KEY idx_fizzpay_reserve_due (shop_id,currency,releases_at,remaining),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id),
    FOREIGN KEY (rule_id) REFERENCES fizzpay_reserve_rule(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_webhook_event (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    event_id CHAR(32) NOT NULL UNIQUE,
    order_id BIGINT UNSIGNED NOT NULL,
    credential_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(80) NOT NULL,
    source_reference VARCHAR(80) NOT NULL,
    payload LONGTEXT NOT NULL,
    signature CHAR(64) NOT NULL,
    destination VARCHAR(700) NOT NULL,
    state VARCHAR(20) NOT NULL DEFAULT 'PENDING',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fizzpay_webhook_source (order_id,credential_id,source_reference),
    FOREIGN KEY (order_id) REFERENCES fizzpay_order(id),
    FOREIGN KEY (credential_id) REFERENCES fizzpay_credential(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS fizzpay_refund (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(40) NOT NULL UNIQUE,
    upstream_reference VARCHAR(80) NOT NULL DEFAULT '',
    amount BIGINT NOT NULL,
    reason VARCHAR(120) NOT NULL,
    state VARCHAR(20) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES fizzpay_order(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
