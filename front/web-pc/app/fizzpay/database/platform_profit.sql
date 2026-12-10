CREATE TABLE IF NOT EXISTS fizzpay_channel_cost (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    channel_id BIGINT UNSIGNED NOT NULL,
    method_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    currency VARCHAR(8) NOT NULL,
    bps INT UNSIGNED NOT NULL DEFAULT 0,
    fixed_minor BIGINT NOT NULL DEFAULT 0,
    fixed_currency VARCHAR(8) NOT NULL DEFAULT '',
    starts_at DATETIME NOT NULL,
    UNIQUE KEY uq_fizzpay_channel_cost_version (channel_id, method_id, currency, starts_at),
    FOREIGN KEY (channel_id) REFERENCES fizzpay_channel(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;