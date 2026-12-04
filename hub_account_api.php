<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function hub_account_api_reply(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function hub_account_sync_request_is_valid(array $data, string $action, string $parameter): bool
{
    $timestamp = $data['timestamp'] ?? null;
    $signatureText = $data['signature'] ?? null;
    if ((!is_int($timestamp) && (!is_string($timestamp) || !ctype_digit($timestamp)))
        || !is_string($signatureText)) {
        return false;
    }
    $timestampValue = (int) $timestamp;
    if (abs(time() - $timestampValue) > 300) {
        return false;
    }
    $signature = base64_decode($signatureText, true);
    if (!is_string($signature)) {
        return false;
    }
    $pairingId = $data['pairing_id'] ?? '';
    if ($pairingId !== '') {
        if (!is_string($pairingId) || !preg_match('/^[a-f0-9]{32}$/', $pairingId)) {
            return false;
        }
        $stmt = db()->prepare("SELECT public_key FROM hub_account_sync_pairings
            WHERE id=? AND status='approved' LIMIT 1");
        $stmt->execute([$pairingId]);
        $publicKeyPem = $stmt->fetchColumn();
        if (!is_string($publicKeyPem) || trim($publicKeyPem) === '') {
            return false;
        }
    } else {
        $publicKeyPem = app_config()['hub_account_sync_public_key'] ?? '';
    }
    if (!is_string($publicKeyPem) || trim($publicKeyPem) === '') {
        return false;
    }
    $publicKey = openssl_pkey_get_public($publicKeyPem);
    if ($publicKey === false) {
        return false;
    }
    $keyDetails = openssl_pkey_get_details($publicKey);
    if (!is_array($keyDetails) || ($keyDetails['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
        || (int) ($keyDetails['bits'] ?? 0) < 2048) {
        return false;
    }
    $message = $action . "\n" . $timestampValue . "\n" . $parameter;
    if ($pairingId !== '') {
        $message .= "\n" . $pairingId;
    }
    return openssl_verify($message, $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    hub_account_api_reply(405, ['error' => 'method_not_allowed']);
}

if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) {
    hub_account_api_reply(413, ['error' => 'request_too_large']);
}
$raw = file_get_contents('php://input');
$data = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($data) || !is_string($data['action'] ?? null)) {
    hub_account_api_reply(400, ['error' => 'invalid_request']);
}

$action = $data['action'];
if ($action === 'pair_start') {
    $publicKeyPem = $data['public_key'] ?? null;
    $pollSecret = $data['poll_secret'] ?? null;
    if (!is_string($publicKeyPem) || strlen($publicKeyPem) > 8192
        || !is_string($pollSecret) || !preg_match('/^[a-f0-9]{64}$/', $pollSecret)) {
        hub_account_api_reply(400, ['error' => 'invalid_pairing_request']);
    }
    $publicKey = openssl_pkey_get_public($publicKeyPem);
    $keyDetails = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
    if (!is_array($keyDetails) || ($keyDetails['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
        || (int) ($keyDetails['bits'] ?? 0) < 2048) {
        hub_account_api_reply(400, ['error' => 'invalid_public_key']);
    }
    $remoteIp = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remoteIp === null) {
        hub_account_api_reply(400, ['error' => 'invalid_client_address']);
    }
    try {
        $pdo = db();
        $sourceIpHash = hash_hmac('sha256', "hub-account-pairing-v1\0" . $remoteIp, app_secret());
        $attempts = $pdo->prepare('SELECT COUNT(*) FROM hub_account_sync_pairings
            WHERE source_ip_hash=? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        $attempts->execute([$sourceIpHash]);
        if ((int) $attempts->fetchColumn() >= 5) {
            header('Retry-After: 3600');
            hub_account_api_reply(429, ['error' => 'pairing_rate_limited']);
        }
        $pdo->exec("DELETE FROM hub_account_sync_pairings
            WHERE status='pending' AND expires_at <= UTC_TIMESTAMP()");
        $pairingId = bin2hex(random_bytes(16));
        $approvalCode = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare("INSERT INTO hub_account_sync_pairings
            (id,public_key,approval_code_hash,poll_secret_hash,source_ip_hash,status,created_at,expires_at)
            VALUES (?,?,?,?,?,'pending',UTC_TIMESTAMP(),UTC_TIMESTAMP() + INTERVAL 10 MINUTE)");
        $stmt->execute([
            $pairingId,
            $publicKeyPem,
            hash('sha256', $approvalCode),
            hash('sha256', $pollSecret),
            $sourceIpHash,
        ]);
        $approvalUrl = 'https://hublist.pl/hub_account_pairing.php?'
            . http_build_query([
                'request_id' => $pairingId,
            ], '', '&', PHP_QUERY_RFC3986)
            . '#code=' . $approvalCode;
        hub_account_api_reply(201, [
            'request_id' => $pairingId,
            'approval_url' => $approvalUrl,
            'expires_in' => 600,
        ]);
    } catch (Throwable $exception) {
        error_log('Hub account pairing request failed: ' . $exception->getMessage());
        hub_account_api_reply(500, ['error' => 'pairing_request_failed']);
    }
}

if ($action === 'pair_status') {
    $pairingId = $data['request_id'] ?? null;
    $pollSecret = $data['poll_secret'] ?? null;
    if (!is_string($pairingId) || !preg_match('/^[a-f0-9]{32}$/', $pairingId)
        || !is_string($pollSecret) || !preg_match('/^[a-f0-9]{64}$/', $pollSecret)) {
        hub_account_api_reply(400, ['error' => 'invalid_pairing_request']);
    }
    try {
        $stmt = db()->prepare('SELECT status,expires_at,poll_secret_hash FROM hub_account_sync_pairings
            WHERE id=? LIMIT 1');
        $stmt->execute([$pairingId]);
        $pairing = $stmt->fetch();
        if (!is_array($pairing)
            || !hash_equals((string) $pairing['poll_secret_hash'], hash('sha256', $pollSecret))) {
            hub_account_api_reply(404, ['error' => 'pairing_request_not_found']);
        }
        $status = (string) $pairing['status'];
        if ($status === 'pending'
            && strtotime((string) $pairing['expires_at'] . ' UTC') <= time()) {
            $status = 'expired';
        }
        hub_account_api_reply(200, ['status' => $status]);
    } catch (Throwable $exception) {
        error_log('Hub account pairing status failed: ' . $exception->getMessage());
        hub_account_api_reply(500, ['error' => 'pairing_status_failed']);
    }
}

if (in_array($action, ['sync_list', 'sync_poll', 'sync_ack'], true)) {
    $parameter = '';
    if ($action === 'sync_list') {
        $parameter = $data['cursor'] ?? '';
        if (!is_string($parameter) || strlen($parameter) > 32) {
            hub_account_api_reply(400, ['error' => 'invalid_cursor']);
        }
    } elseif ($action === 'sync_ack') {
        $parameter = $data['event_id'] ?? '';
        if ((!is_string($parameter) && !is_int($parameter))
            || !ctype_digit((string) $parameter) || strlen((string) $parameter) > 19) {
            hub_account_api_reply(400, ['error' => 'invalid_event_id']);
        }
        $parameter = (string) $parameter;
    }
    try {
        $signatureIsValid = hub_account_sync_request_is_valid($data, $action, $parameter);
    } catch (Throwable $exception) {
        error_log('Hub account sync signature validation failed: ' . $exception->getMessage());
        hub_account_api_reply(500, ['error' => 'sync_signature_validation_failed']);
    }
    if (!$signatureIsValid) {
        hub_account_api_reply(401, ['error' => 'invalid_sync_signature']);
    }

    try {
        $pdo = db();
        if ($action === 'sync_list') {
            $stmt = $pdo->prepare('SELECT username,status,role,created_at FROM users
                WHERE username>? ORDER BY username LIMIT 201');
            $stmt->execute([$parameter]);
            $rows = $stmt->fetchAll();
            $hasMore = count($rows) > 200;
            if ($hasMore) {
                array_pop($rows);
            }
            hub_account_api_reply(200, [
                'users' => array_map(static function (array $row): array {
                    return [
                        'username' => (string) $row['username'],
                        'status' => (string) $row['status'],
                        'role' => (string) $row['role'],
                        'created_at' => (string) $row['created_at'],
                    ];
                }, $rows),
                'next_cursor' => $hasMore && $rows !== []
                    ? (string) $rows[array_key_last($rows)]['username'] : null,
            ]);
        }
        if ($action === 'sync_poll') {
            $stmt = $pdo->query('SELECT id,encrypted_payload,created_at
                FROM hub_account_sync_events WHERE delivered_at IS NULL
                ORDER BY id LIMIT 50');
            $events = [];
            foreach ($stmt->fetchAll() as $row) {
                $payload = json_decode((string) $row['encrypted_payload'], true);
                if (!is_array($payload)) {
                    throw new RuntimeException('Zdarzenie synchronizacji kont ma nieprawidłowy format.');
                }
                $events[] = [
                    'id' => (string) $row['id'],
                    'payload' => $payload,
                    'created_at' => (string) $row['created_at'],
                ];
            }
            hub_account_api_reply(200, ['events' => $events]);
        }

        $ack = $pdo->prepare('UPDATE hub_account_sync_events
            SET delivered_at=COALESCE(delivered_at,UTC_TIMESTAMP()) WHERE id=?');
        $ack->execute([$parameter]);
        $exists = $pdo->prepare('SELECT id FROM hub_account_sync_events WHERE id=? LIMIT 1');
        $exists->execute([$parameter]);
        if ($exists->fetchColumn() === false) {
            hub_account_api_reply(404, ['error' => 'sync_event_not_found']);
        }
        hub_account_api_reply(200, ['acknowledged' => true]);
    } catch (Throwable $exception) {
        error_log('Hub account sync request failed: ' . $exception->getMessage());
        hub_account_api_reply(500, ['error' => 'sync_request_failed']);
    }
}

if (!is_string($data['username'] ?? null) || !is_string($data['password'] ?? null)) {
    hub_account_api_reply(400, ['error' => 'invalid_request']);
}
$username = strtolower(trim($data['username']));
$password = $data['password'];
$email = strtolower(trim(is_string($data['email'] ?? null) ? $data['email'] : ''));
if (!valid_member_username($username) || strlen($password) < 12 || strlen($password) > 4096) {
    hub_account_api_reply(400, ['error' => 'invalid_credentials']);
}
if ($action === 'register'
    && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
    hub_account_api_reply(400, ['error' => 'invalid_email']);
}
$remoteIp = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
if ($remoteIp === null) {
    hub_account_api_reply(400, ['error' => 'invalid_client_address']);
}

try {
    $pdo = db();
    $ipHash = hash_hmac('sha256', "hub-account-api-v1\0" . $remoteIp, app_secret());

    if ($action === 'register') {
        $attempts = $pdo->prepare('SELECT COUNT(*) FROM user_registration_attempts
            WHERE ip_hash=? AND attempted_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        $attempts->execute([$ipHash]);
        if ((int) $attempts->fetchColumn() >= 5) {
            header('Retry-After: 3600');
            hub_account_api_reply(429, ['error' => 'registration_rate_limited']);
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO users (email,username,display_name,password_hash,status,role)
                VALUES (?,?,?,?, 'approved','user')");
            $stmt->execute([$email, $username, $username, password_hash($password, PASSWORD_DEFAULT)]);
            $userId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO user_registration_attempts (ip_hash) VALUES (?)')
                ->execute([$ipHash]);
            $pdo->commit();
            hub_account_api_reply(201, ['status' => 'approved', 'role' => 'user', 'user_id' => $userId]);
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $exception->getCode() === '23000') {
                hub_account_api_reply(409, ['error' => 'username_or_email_taken']);
            }
            throw $exception;
        }
    }

    if ($action === 'authenticate') {
        $attempts = $pdo->prepare('SELECT COUNT(*) FROM user_login_attempts
            WHERE ip_hash=? AND attempted_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE');
        $attempts->execute([$ipHash]);
        if ((int) $attempts->fetchColumn() >= 8) {
            header('Retry-After: 900');
            hub_account_api_reply(429, ['error' => 'login_rate_limited']);
        }
        $stmt = $pdo->prepare('SELECT password_hash,status FROM users WHERE username=? LIMIT 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        $pdo->prepare('INSERT INTO user_login_attempts (ip_hash) VALUES (?)')->execute([$ipHash]);
        if (!is_array($user) || !password_verify($password, (string) $user['password_hash'])) {
            hub_account_api_reply(401, ['error' => 'invalid_credentials']);
        }
        $status = (string) $user['status'];
        if ($status !== 'approved') {
            hub_account_api_reply(403, ['error' => $status === 'pending' ? 'account_pending' : 'account_unavailable']);
        }
        hub_account_api_reply(200, ['status' => 'approved']);
    }

    hub_account_api_reply(400, ['error' => 'unsupported_action']);
} catch (Throwable $exception) {
    error_log('Hub account API request failed: ' . $exception->getMessage());
    hub_account_api_reply(500, ['error' => 'request_failed']);
}
