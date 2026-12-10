CREATE TABLE IF NOT EXISTS fizzpay_merchant_user (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shop_id BIGINT UNSIGNED NOT NULL,
    merchant_user_id VARCHAR(80) NOT NULL,
    name VARCHAR(120) NOT NULL DEFAULT '',
    email VARCHAR(160) NOT NULL DEFAULT '',
    phone VARCHAR(32) NOT NULL DEFAULT '',
    document_type VARCHAR(24) NOT NULL DEFAULT '',
    document_number VARCHAR(80) NOT NULL DEFAULT '',
    address VARCHAR(255) NOT NULL DEFAULT '',
    metadata JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fizzpay_merchant_user_shop (shop_id, merchant_user_id),
    KEY idx_fizzpay_merchant_user_shop_id (shop_id, id),
    FOREIGN KEY (shop_id) REFERENCES team_shop(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;