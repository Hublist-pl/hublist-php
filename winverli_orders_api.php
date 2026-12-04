<?php
declare(strict_types=1);
require __DIR__ . '/common.php';
require __DIR__ . '/winverli_orders_lib.php';
require __DIR__ . '/winverli_orders_secure_lib.php';
require __DIR__ . '/winverli_hosting_lib.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function wvo_reply(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    wvo_reply(405, ['error' => 'method_not_allowed']);
}
if (!wvo_https($_SERVER)) {
    wvo_reply(403, ['error' => 'https_required']);
}
if (!is_file(__DIR__ . '/config.php')) {
    wvo_reply(503, ['error' => 'not_configured']);
}
try {
    $config = wvo_config(wvh_config(db(), app_config()));
} catch (Throwable $e) {
    error_log('WinVerliHub order API configuration error');
    wvo_reply(503, ['error' => 'not_configured']);
}
if ($config === null) {
    wvo_reply(503, ['error' => 'not_configured']);
}
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (!is_string($authorization) || !preg_match('/\ABearer ([a-f0-9]{64})\z/i', $authorization, $match)
    || !hash_equals($config['bearer_secret'], $match[1])) {
    wvo_reply(401, ['error' => 'unauthorized']);
}
if (!preg_match('/\Aapplication\/json(?:\s*;.*)?\z/i', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))) {
    wvo_reply(415, ['error' => 'json_required']);
}
$raw = file_get_contents('php://input', false, null, 0, 4097);
if (!is_string($raw) || strlen($raw) > 4096) {
    wvo_reply(413, ['error' => 'request_too_large']);
}
$data = json_decode($raw, true);
if (!is_array($data) || !is_string($data['action'] ?? null)) {
    wvo_reply(400, ['error' => 'invalid_request']);
}
if ($data['action'] === 'availability') {
    if (count($data) !== 2 || !is_string($data['worker_id'] ?? null)
        || !wvp_valid_hex($data['worker_id'], 32)) {
        wvo_reply(400, ['error' => 'invalid_request']);
    }
    if (!is_string($config['worker_id'] ?? null) || !is_string($config['hub_server_host'] ?? null)
        || !hash_equals($config['worker_id'], $data['worker_id'])) {
        wvo_reply(503, ['error' => 'not_configured']);
    }
    try {
        db()->query('SELECT order_id,configuration FROM winverli_order_configuration WHERE 1=0');
    } catch (Throwable $e) {
        error_log('WinVerliHub order configuration schema unavailable');
        wvo_reply(503, ['error' => 'temporarily_unavailable']);
    }
    wvo_reply(200, ['status' => 'enabled', 'configuration_version' => 1]);
}
if ($data['action'] === 'claim') {
    if (count($data) !== 6 || !is_string($data['worker_id'] ?? null)
        || !wvp_valid_hex($data['worker_id'], 32)
        || !is_int($data['key_version'] ?? null) || $data['key_version'] < 1
        || !is_string($data['claim_request_id'] ?? null)
        || !wvp_valid_hex($data['claim_request_id'], 64)
        || !is_int($data['signed_at'] ?? null) || $data['signed_at'] < 1
        || !is_string($data['signature'] ?? null) || strlen($data['signature']) > 1024) {
        wvo_reply(400, ['error' => 'invalid_request']);
    }
    try {
        $result = wvo_claim_authenticated_order(db(), $config['bearer_secret'],
            $data['worker_id'], $data['key_version'], $data['claim_request_id'],
            $data['signed_at'], $data['signature']);
        wvo_reply(200, $result);
    } catch (DomainException $e) {
        wvo_reply(409, ['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('WinVerliHub order API claim failed');
        wvo_reply(503, ['error' => 'temporarily_unavailable']);
    }
}
if ($data['action'] !== 'complete'
    || !is_int($data['id'] ?? null) || $data['id'] < 1
    || !is_string($data['lease_token'] ?? null)
    || !preg_match('/\A[a-f0-9]{64}\z/', $data['lease_token'])
    || !in_array($data['result'] ?? null, ['success', 'failed'], true)
    || ($data['result'] === 'success'
        ? (count($data) !== 5 || !is_int($data['port'] ?? null)
            || $data['port'] < 1 || $data['port'] > 65535
            || !is_string($config['hub_server_host'] ?? null))
        : (count($data) !== 4 || array_key_exists('port', $data)))) {
    wvo_reply(400, ['error' => 'invalid_request']);
}
try {
    $status = wvo_complete(db(), $config['bearer_secret'], $data['id'], $data['lease_token'],
        $data['result'], $data['result'] === 'success' ? $config['hub_server_host'] : null,
        $data['result'] === 'success' ? $data['port'] : null);
    wvo_reply(200, ['status' => $status]);
} catch (DomainException $e) {
    wvo_reply(409, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    // Do not log request content, tokens, credentials or exception details.
    error_log('WinVerliHub order API database error');
    wvo_reply(503, ['error' => 'temporarily_unavailable']);
}
