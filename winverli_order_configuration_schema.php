<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
CREATE TABLE IF NOT EXISTS winverli_order_configuration (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    configuration TEXT NOT NULL,
    CONSTRAINT fk_wvo_configuration_order FOREIGN KEY (order_id) REFERENCES winverli_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;
