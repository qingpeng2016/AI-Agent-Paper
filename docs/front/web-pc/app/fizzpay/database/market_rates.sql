CREATE TABLE IF NOT EXISTS fizzpay_market_rate (
    base_currency VARCHAR(8) NOT NULL,
    quote_currency VARCHAR(8) NOT NULL,
    rate DECIMAL(24, 12) NOT NULL,
    previous_close DECIMAL(24, 12) NULL,
    change_percent DECIMAL(12, 6) NULL,
    source VARCHAR(32) NOT NULL DEFAULT 'exchangeit',
    observed_at DATETIME NOT NULL,
    fetched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (base_currency, quote_currency),
    KEY idx_fizzpay_market_rate_fetched (fetched_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fizzpay_market_rate_sync (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    status VARCHAR(16) NOT NULL,
    message VARCHAR(512) NOT NULL DEFAULT '',
    pairs_count INT NOT NULL DEFAULT 0,
    KEY idx_fizzpay_market_rate_sync_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;