<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = getopt('', ['job:', 'order:', 'operator:', 'note:', 'verified-stopped']);
$job = filter_var($options['job'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$order = filter_var($options['order'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$operator = $options['operator'] ?? '';
$note = $options['note'] ?? '';
if ($job === false || $order === false || !is_string($operator)
    || !preg_match('/\Aadmin:[1-9][0-9]{0,19}\z/', $operator) || !is_string($note)
    || strlen(trim($note)) < 5 || strlen($note) > 500 || !preg_match('//u', $note)
    || preg_match('/[\x00-\x1f\x7f]/', $note) || !array_key_exists('verified-stopped', $options)) {
    fwrite(STDERR, "Print-only recovery SQL. First stop the worker and verify the stopped hub locally.\n"
        . "Usage: php winverli_admin_reconcile.php --job=ID --order=ID --operator=admin:ID --note=\"Verification details\" --verified-stopped\n");
    exit(1);
}
$noteHex = bin2hex(trim($note));
echo "START TRANSACTION;\n"
    . "UPDATE winverli_admin_jobs SET status='reconciled',busy_order=NULL,reconciled_at=UTC_TIMESTAMP(),"
    . "reconciled_by='$operator',reconciliation_note=CONVERT(0x$noteHex USING utf8mb4)\n"
    . "WHERE id=$job AND order_id=$order AND busy_order=$order AND status IN ('claimed','failed');\n"
    . "SET @wva_reconciled=ROW_COUNT();\n"
    . "DELETE FROM winverli_admin_state WHERE order_id=$order AND @wva_reconciled=1;\n"
    . "SELECT @wva_reconciled AS reconciled_expect_one;\nCOMMIT;\n";
