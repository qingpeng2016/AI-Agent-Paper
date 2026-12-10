CREATE TABLE IF NOT EXISTS fizzpay_dispute (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(70) NOT NULL,
    provider_ref VARCHAR(100) NOT NULL,
    amount BIGINT NOT NULL,
    frozen_amount BIGINT NOT NULL DEFAULT 0,
    fee BIGINT NOT NULL,
    reason_code VARCHAR(50) NOT NULL,
    evidence_due DATETIME NOT NULL,
    note VARCHAR(255) NOT NULL,
    evidence_images TEXT NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'OPEN',
    opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    UNIQUE KEY uq_fizzpay_dispute_ref (provider,provider_ref),
    FOREIGN KEY (order_id) REFERENCES fizzpay_order(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_late_payment (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    channel_reference VARCHAR(100) NOT NULL UNIQUE,
    amount BIGINT NOT NULL,
    can_refund TINYINT NOT NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'PENDING',
    reason VARCHAR(255) NOT NULL DEFAULT '',
    bank_evidence VARCHAR(120) NOT NULL DEFAULT '',
    arrived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    FOREIGN KEY (order_id) REFERENCES fizzpay_order(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
