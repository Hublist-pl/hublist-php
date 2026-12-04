<?php
declare(strict_types=1);
// This offline schema printer never connects to or modifies a database.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
CREATE TABLE IF NOT EXISTS winverli_worker_identities (
    worker_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    next_version INT UNSIGNED NOT NULL
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS winverli_worker_keys (
    worker_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    key_version INT UNSIGNED NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    public_key TEXT NOT NULL,
    status ENUM('active','retiring') NOT NULL,
    approved_by VARCHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    approved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (worker_id,key_version),
    UNIQUE KEY uq_wvp_key_fingerprint (fingerprint),
    CONSTRAINT fk_wvp_key_worker FOREIGN KEY (worker_id) REFERENCES winverli_worker_identities(worker_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS winverli_worker_pair_requests (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    worker_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    public_key TEXT NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    challenge_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    status ENUM('pending','proved','approved') NOT NULL,
    expires_at DATETIME NOT NULL,
    proof_verified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS winverli_worker_pair_rate_limits (
    bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    KEY idx_wvp_rate_expiry (expires_at)
) ENGINE=InnoDB;
SQL;
