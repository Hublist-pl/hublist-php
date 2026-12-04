<?php
declare(strict_types=1);
// Explicit offline migration: this file prints SQL only and never connects to a database.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
CREATE TABLE IF NOT EXISTS winverli_order_limits (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    hub_limit INT UNSIGNED NOT NULL DEFAULT 1,
    CONSTRAINT fk_wvo_limit_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS winverli_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    username VARCHAR(32) NOT NULL,
    name VARCHAR(64) NOT NULL,
    hub_host VARCHAR(253) NULL,
    hub_port SMALLINT UNSIGNED NULL,
    order_request_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    claim_request_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    lease_nonce CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    lease_until DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    UNIQUE KEY uq_wvo_order_request (order_request_id),
    UNIQUE KEY uq_wvo_claim_request (claim_request_id),
    KEY idx_wvo_user (user_id),
    KEY idx_wvo_status (status,id),
    CONSTRAINT fk_wvo_order_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;
