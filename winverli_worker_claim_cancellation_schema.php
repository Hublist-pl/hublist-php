<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
CREATE TABLE IF NOT EXISTS winverli_worker_claim_cancellations (
    request_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    cancelled_at DATETIME NOT NULL,
    CONSTRAINT fk_wvo_cancel_claim FOREIGN KEY (request_id)
        REFERENCES winverli_worker_claim_requests(request_id)
) ENGINE=InnoDB;
SQL;
