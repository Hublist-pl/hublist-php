<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
CREATE TABLE IF NOT EXISTS winverli_recovery_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    message TEXT NOT NULL,
    status ENUM('open','closed') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at DATETIME NULL,
    KEY idx_wvr_order_status (order_id,status),
    KEY idx_wvr_status_created (status,created_at),
    CONSTRAINT fk_wvr_order FOREIGN KEY (order_id) REFERENCES winverli_orders(id),
    CONSTRAINT fk_wvr_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;
