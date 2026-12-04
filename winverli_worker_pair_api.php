<?php
declare(strict_types=1);
require __DIR__ . '/common.php';
require __DIR__ . '/winverli_worker_pairing_lib.php';
require __DIR__ . '/winverli_orders_lib.php';
require __DIR__ . '/winverli_orders_secure_lib.php';
require __DIR__ . '/winverli_hosting_lib.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function wvp_reply(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    wvp_reply(405, ['error' => 'method_not_allowed']);
}
if (!wvo_https($_SERVER)) {
    wvp_reply(403, ['error' => 'https_required']);
}
try {
    if (!is_file(__DIR__ . '/config.php')) {
        wvp_reply(503, ['error' => 'not_configured']);
    }
    $pdo = db();
    $config = wvp_config(wvh_config($pdo, app_config()));
    if ($config === null) {
        wvp_reply(503, ['error' => 'not_configured']);
    }
    $ip = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($ip === null) {
        wvp_reply(400, ['error' => 'invalid_client_address']);
    }
    if (!wvp_rate_limit($pdo, $config['bearer_secret'], [
        ['api-ip', $ip, 600, 100], ['api-global', '', 600, 500],
    ])) {
        header('Retry-After: 600');
        wvp_reply(429, ['error' => 'rate_limited']);
    }
} catch (Throwable $e) {
    error_log('WinVerliHub worker pairing API unavailable');
    wvp_reply(503, ['error' => 'temporarily_unavailable']);
}
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (!is_string($authorization) || !preg_match('/\ABearer ([a-f0-9]{64})\z/', $authorization, $match)
    || !hash_equals($config['bearer_secret'], $match[1])) {
    wvp_reply(401, ['error' => 'unauthorized']);
}
if (!preg_match('/\Aapplication\/json(?:\s*;.*)?\z/i', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))) {
    wvp_reply(415, ['error' => 'json_required']);
}
$raw = file_get_contents('php://input', false, null, 0, 12289);
if (!is_string($raw) || strlen($raw) > 12288) {
    wvp_reply(413, ['error' => 'request_too_large']);
}
$data = json_decode($raw, true);
if (!is_array($data) || !is_string($data['action'] ?? null)) {
    wvp_reply(400, ['error' => 'invalid_request']);
}
try {
    if ($data['action'] === 'claim_cancel' && count($data) === 6
        && is_string($data['worker_id'] ?? null) && wvp_valid_hex($data['worker_id'], 32)
        && is_int($data['key_version'] ?? null) && $data['key_version'] > 0
        && is_string($data['claim_request_id'] ?? null) && wvp_valid_hex($data['claim_request_id'], 64)
        && is_int($data['signed_at'] ?? null) && $data['signed_at'] > 0
        && is_string($data['signature'] ?? null) && strlen($data['signature']) <= 1024) {
        wvo_cancel_unconsumed_claim($pdo, $data['worker_id'], $data['key_version'],
            $data['claim_request_id'], $data['signed_at'], $data['signature']);
        wvp_reply(200, ['status' => 'cancelled', 'worker_id' => $data['worker_id'],
            'key_version' => $data['key_version'], 'claim_request_id' => $data['claim_request_id']]);
    }
    if ($data['action'] === 'pair_begin' && count($data) === 3
        && is_string($data['worker_id'] ?? null) && is_string($data['public_key'] ?? null)) {
        if (!wvp_rate_limit($pdo, $config['bearer_secret'], [['begin-ip', $ip, 3600, 5], ['begin-global', '', 3600, 50]])) {
            header('Retry-After: 3600');
            wvp_reply(429, ['error' => 'rate_limited']);
        }
        $pdo->exec("DELETE FROM winverli_worker_pair_requests WHERE status IN ('pending','proved')
            AND expires_at < UTC_TIMESTAMP() - INTERVAL 1 HOUR");
        $pair = wvp_begin($pdo, $data['worker_id'], $data['public_key']);
        wvp_reply(201, ['status' => 'pending', 'request_id' => $pair['pairing_id'],
            'worker_id' => $pair['worker_id'], 'fingerprint' => $pair['fingerprint'],
            'challenge' => $pair['challenge'], 'expires_in' => 600]);
    }
    if ($data['action'] === 'pair_prove' && count($data) === 4
        && is_string($data['request_id'] ?? null) && wvp_valid_hex($data['request_id'], 32)
        && is_string($data['challenge'] ?? null) && is_string($data['signature'] ?? null)) {
        if (!wvp_rate_limit($pdo, $config['bearer_secret'], [
            ['prove-ip', $ip, 600, 30], ['prove-request', $data['request_id'], 600, 5],
        ])) {
            header('Retry-After: 600');
            wvp_reply(429, ['error' => 'rate_limited']);
        }
        wvp_prove($pdo, $data['request_id'], $data['challenge'], $data['signature']);
        wvp_reply(200, ['status' => 'proved']);
    }
    if ($data['action'] === 'pair_status' && count($data) === 2
        && is_string($data['request_id'] ?? null) && wvp_valid_hex($data['request_id'], 32)) {
        $stmt = $pdo->prepare("SELECT r.status,r.expires_at > UTC_TIMESTAMP() AS valid_time,k.key_version
            FROM winverli_worker_pair_requests r LEFT JOIN winverli_worker_keys k
            ON k.worker_id=r.worker_id AND k.fingerprint=r.fingerprint
            WHERE r.id=?");
        $stmt->execute([$data['request_id']]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            wvp_reply(404, ['error' => 'not_found']);
        }
        $status = $row['status'] !== 'approved' && !(int) $row['valid_time'] ? 'expired' : $row['status'];
        $result = ['status' => $status];
        if ($status === 'approved' && $row['key_version'] !== null) {
            $result['key_version'] = (int) $row['key_version'];
        }
        wvp_reply(200, $result);
    }
    if ($data['action'] === 'worker_inventory' && count($data) === 2
        && is_string($data['worker_id'] ?? null) && wvp_valid_hex($data['worker_id'], 32)) {
        $stmt = $pdo->prepare('SELECT key_version,fingerprint,status FROM winverli_worker_keys
            WHERE worker_id=? ORDER BY key_version');
        $stmt->execute([$data['worker_id']]);
        $keys = [];
        $activeVersion = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $key) {
            if (count($keys) >= 1000) {
                wvp_reply(503, ['error' => 'inventory_too_large']);
            }
            $keys[] = ['key_version' => (int) $key['key_version'],
                'fingerprint' => $key['fingerprint'], 'status' => $key['status']];
            if ($key['status'] === 'active') {
                if ($activeVersion !== null) {
                    wvp_reply(503, ['error' => 'invalid_worker_inventory']);
                }
                $activeVersion = (int) $key['key_version'];
            }
        }
        wvp_reply(200, ['worker_id' => $data['worker_id'], 'keys' => $keys,
            'active_key_version' => $activeVersion]);
    }
    wvp_reply(400, ['error' => 'invalid_request']);
} catch (InvalidArgumentException $e) {
    wvp_reply(400, ['error' => 'invalid_request']);
} catch (DomainException $e) {
    wvp_reply(409, ['error' => 'pairing_rejected']);
} catch (Throwable $e) {
    error_log('WinVerliHub worker pairing API operation failed');
    wvp_reply(503, ['error' => 'temporarily_unavailable']);
}
