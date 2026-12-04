<?php
declare(strict_types=1);
// For an existing isolated-pairing schema only; prints SQL, never connects.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
ALTER TABLE winverli_worker_pair_requests
    MODIFY status ENUM('pending','proved','approved') NOT NULL,
    ADD COLUMN proof_verified_at DATETIME NULL AFTER expires_at;
CREATE TABLE IF NOT EXISTS winverli_worker_pair_rate_limits (
    bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    KEY idx_wvp_rate_expiry (expires_at)
) ENGINE=InnoDB;
SQL;
