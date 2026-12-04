<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
CREATE TABLE IF NOT EXISTS winverli_admin_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    worker_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    action VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload TEXT NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    busy_order BIGINT UNSIGNED NULL UNIQUE,
    lease_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    created_at DATETIME NOT NULL,
    claimed_at DATETIME NULL,
    completed_at DATETIME NULL,
    result_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    reconciled_at DATETIME NULL,
    reconciled_by VARCHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
    reconciliation_note VARCHAR(500) NULL,
    INDEX idx_wva_worker (worker_id,status,id),
    CONSTRAINT fk_wva_job_order FOREIGN KEY (order_id) REFERENCES winverli_orders(id),
    CONSTRAINT fk_wva_job_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS winverli_admin_state (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    job_id BIGINT UNSIGNED NOT NULL,
    snapshot TEXT NOT NULL,
    reported_at DATETIME NOT NULL,
    CONSTRAINT fk_wva_state_order FOREIGN KEY (order_id) REFERENCES winverli_orders(id),
    CONSTRAINT fk_wva_state_job FOREIGN KEY (job_id) REFERENCES winverli_admin_jobs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS winverli_admin_requests (
    request_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    consumed_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;
