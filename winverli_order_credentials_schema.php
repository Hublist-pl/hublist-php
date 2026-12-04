<?php
declare(strict_types=1);
// Offline schema printer; install only after reviewing the prerequisites.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
CREATE TABLE IF NOT EXISTS winverli_order_credentials (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    worker_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    key_version INT UNSIGNED NOT NULL,
    envelope TEXT CHARACTER SET ascii COLLATE ascii_bin NULL,
    expires_at DATETIME NOT NULL,
    cleared_at DATETIME NULL,
    KEY idx_wvo_credentials_expiry (expires_at),
    CONSTRAINT fk_wvo_credential_order FOREIGN KEY (order_id) REFERENCES winverli_orders(id),
    CONSTRAINT fk_wvo_credential_key FOREIGN KEY (worker_id,key_version)
        REFERENCES winverli_worker_keys(worker_id,key_version)
) ENGINE=InnoDB;
SQL;
