CREATE TABLE IF NOT EXISTS fizzpay_sandbox_host (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    host VARCHAR(255) NOT NULL,
    label VARCHAR(64) NOT NULL DEFAULT '',
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fizzpay_sandbox_host (host)
);

INSERT INTO fizzpay_sandbox_host (host, label, active) VALUES
    ('localhost', '本地沙盒', 1),
    ('127.0.0.1', '本机回环', 1),
    ('216.236.43.172', '沙盒服务器', 1)
ON DUPLICATE KEY UPDATE label=VALUES(label), active=VALUES(active);