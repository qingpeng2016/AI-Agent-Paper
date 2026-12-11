CREATE TABLE IF NOT EXISTS fizzpay_credential (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    public_id CHAR(32) NOT NULL UNIQUE,
    shop_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    payin TINYINT NOT NULL,
    payout TINYINT NOT NULL,
    state VARCHAR(12) NOT NULL DEFAULT 'ACTIVE',
    webhook_url VARCHAR(700) NOT NULL DEFAULT '',
    subscriptions JSON NOT NULL,
    webhook_secret TEXT NULL,
    webhook_tail VARCHAR(4) NULL,
    UNIQUE KEY uq_fizzpay_credential_name (shop_id,name),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_key_version (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    credential_id BIGINT UNSIGNED NOT NULL,
    key_id CHAR(32) NOT NULL UNIQUE,
    encrypted_aes TEXT NOT NULL,
    rsa_public TEXT NULL,
    fingerprint CHAR(64) NULL,
    state VARCHAR(12) NOT NULL DEFAULT 'ACTIVE',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (credential_id) REFERENCES fizzpay_credential(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS fizzpay_api_nonce (
    key_id CHAR(32) NOT NULL,
    nonce VARCHAR(64) NOT NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (key_id,nonce),
    KEY idx_fizzpay_api_nonce_date (received_at)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin;

CREATE TABLE IF NOT EXISTS fizzpay_api_request (
    credential_id BIGINT UNSIGNED NOT NULL,
    operation VARCHAR(80) NOT NULL,
    request_key VARCHAR(80) NOT NULL,
    digest CHAR(64) NOT NULL,
    http_status INT UNSIGNED NOT NULL DEFAULT 200,
    result LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (credential_id,operation,request_key)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin;

CREATE TABLE IF NOT EXISTS fizzpay_payer (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    public_id VARCHAR(40) NOT NULL UNIQUE,
    shop_id BIGINT UNSIGNED NOT NULL,
    credential_id BIGINT UNSIGNED NOT NULL,
    merchant_user_id VARCHAR(80) NOT NULL,
    name VARCHAR(120) NOT NULL DEFAULT '',
    email VARCHAR(160) NOT NULL DEFAULT '',
    document_type VARCHAR(24) NOT NULL DEFAULT '',
    document_number VARCHAR(80) NOT NULL DEFAULT '',
    address VARCHAR(255) NOT NULL DEFAULT '',
    metadata JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fizzpay_payer_user (credential_id, merchant_user_id),
    KEY idx_fizzpay_payer_shop (shop_id, id),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id),
    FOREIGN KEY (credential_id) REFERENCES fizzpay_credential(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
