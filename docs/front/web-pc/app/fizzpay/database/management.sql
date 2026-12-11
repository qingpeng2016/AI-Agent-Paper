CREATE TABLE IF NOT EXISTS fizzpay_shop_settings (
    shop_id BIGINT UNSIGNED PRIMARY KEY,
    credentials_enabled TINYINT NOT NULL DEFAULT 1,
    fx_markup INT NOT NULL DEFAULT 0,
    currencies JSON NOT NULL,
    payin_ip VARCHAR(700) NOT NULL DEFAULT '',
    payout_ip VARCHAR(700) NOT NULL DEFAULT '',
    redact_webhook TINYINT NOT NULL DEFAULT 1,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_checkout_brand (
    shop_id BIGINT UNSIGNED PRIMARY KEY,
    display_name VARCHAR(120) NOT NULL,
    color CHAR(7) NOT NULL,
    locale VARCHAR(12) NOT NULL,
    support_email VARCHAR(254) NOT NULL DEFAULT '',
    support_url VARCHAR(500) NOT NULL DEFAULT '',
    logo MEDIUMBLOB NULL,
    logo_mime VARCHAR(20) NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_operator_invite (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    username VARCHAR(50) NOT NULL,
    nickname VARCHAR(50) NOT NULL,
    email VARCHAR(254) NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    state VARCHAR(16) NOT NULL DEFAULT 'PENDING',
    invited_by BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_fizzpay_operator_invite (username,state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_operator_security (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    mfa_secret TEXT NOT NULL,
    last_step BIGINT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_mail_postbox (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    provider VARCHAR(32) NOT NULL DEFAULT 'resend',
    resend_api_key TEXT NULL,
    from_address VARCHAR(254) NOT NULL DEFAULT 'FizzPay <onboarding@resend.dev>',
    team_public_url VARCHAR(500) NOT NULL DEFAULT '',
    local_mail_dir VARCHAR(500) NOT NULL DEFAULT '',
    active TINYINT NOT NULL DEFAULT 1,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO fizzpay_mail_postbox (id, provider, active) VALUES (1, 'resend', 1);
