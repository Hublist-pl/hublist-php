<?php
declare(strict_types=1);
// Explicit offline migration; review the target table before executing this SQL.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
echo <<<'SQL'
ALTER TABLE winverli_orders
    ADD COLUMN hub_host VARCHAR(253) NULL AFTER name,
    ADD COLUMN hub_port SMALLINT UNSIGNED NULL AFTER hub_host;
SQL;
