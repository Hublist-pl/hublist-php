<?php
declare(strict_types=1);
require __DIR__ . '/common.php';
require __DIR__ . '/winverli_hosting_lib.php';
require __DIR__ . '/winverli_admin_lib.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function wva_reply(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    wva_reply(405, ['error' => 'method_not_allowed']);
}
if (!wvo_https($_SERVER)) wva_reply(403, ['error' => 'https_required']);
try {
    $fileConfig = app_config();
    if (($fileConfig['winverli_admin']['enabled'] ?? false) !== true) {
        wva_reply(503, ['error' => 'management_disabled']);
    }
    $config = wvh_config(db(), $fileConfig);
    $bearer = $config['winverli_orders']['bearer_secret'] ?? null;
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($bearer) || !wvp_valid_hex($bearer, 64) || !is_string($authorization)
        || !preg_match('/\ABearer ([a-f0-9]{64})\z/i', $authorization, $match)
        || !hash_equals($bearer, $match[1])) {
        wva_reply(401, ['error' => 'unauthorized']);
    }
    if (!preg_match('/\Aapplication\/json(?:\s*;.*)?\z/i', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))) {
        wva_reply(415, ['error' => 'json_required']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 262145);
    if (!is_string($raw) || strlen($raw) > 262144) wva_reply(413, ['error' => 'request_too_large']);
    $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new InvalidArgumentException('invalid_request');
    wva_reply(200, wva_worker_request(db(), $data));
} catch (InvalidArgumentException|JsonException $e) {
    wva_reply(400, ['error' => 'invalid_request']);
} catch (DomainException $e) {
    wva_reply(409, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('WinVerliAdmin API unavailable; check schema and configuration.');
    wva_reply(503, ['error' => 'temporarily_unavailable']);
}
