<?php
declare(strict_types=1);
// Offline schema printer; install only after reviewing the prerequisites.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
CREATE TABLE IF NOT EXISTS winverli_worker_claim_requests (
    request_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    worker_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    key_version INT UNSIGNED NOT NULL,
    signed_at BIGINT UNSIGNED NOT NULL,
    consumed_at DATETIME NOT NULL,
    CONSTRAINT fk_wvo_claim_worker_key FOREIGN KEY (worker_id,key_version)
        REFERENCES winverli_worker_keys(worker_id,key_version)
) ENGINE=InnoDB;
SQL;
