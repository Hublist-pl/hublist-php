<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
CREATE TABLE IF NOT EXISTS winverli_port_forwarding (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    port SMALLINT UNSIGNED NOT NULL,
    confirmed TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_wvh_port_order FOREIGN KEY (order_id) REFERENCES winverli_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;
