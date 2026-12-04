<?php
declare(strict_types=1);

require_once __DIR__ . '/winverli_orders_lib.php';
require_once __DIR__ . '/winverli_worker_pairing_lib.php';
require_once __DIR__ . '/WinVerliOrderCrypto.php';

function wvo_valid_master_password(#[\SensitiveParameter] string $password): bool
{
    $length = strlen($password);
    return $length >= 6 && $length <= 256
        && preg_match('/\A[\x20-\x23\x25-\x7b\x7d-\x7e]+\z/D', $password) === 1;
}

function wvo_validate_configuration(array $input): array
{
    $result = [];
    foreach (['hub_desc' => 500, 'hub_topic' => 500, 'hub_owner' => 150,
        'hub_category' => 150, 'hub_security' => 32, 'opchat_name' => 32,
        'hub_icon_url' => 500, 'hub_logo_url' => 500] as $key => $max) {
        $value = $input[$key] ?? '';
        if (!is_string($value)) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        $value = trim($value);
        $encoded = @iconv('UTF-8', 'Windows-1250', $value);
        if (strlen($value) > $max || $encoded === false || strpbrk($value, "\r\n|$") !== false
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        if (($key === 'hub_icon_url' || $key === 'hub_logo_url') && $value !== ''
            && (!filter_var($value, FILTER_VALIDATE_URL)
                || strtolower((string) parse_url($value, PHP_URL_SCHEME)) !== 'https'
                || parse_url($value, PHP_URL_USER) !== null
                || preg_match('/[^\x21-\x7e]/', $value))) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        if (($key === 'hub_security' || $key === 'opchat_name') && $value !== ''
            && !preg_match('/\A[A-Za-z0-9_\-\[\]]{1,32}\z/', $value)) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        $result[$key] = $value;
    }
    $result['hub_security'] = $result['hub_security'] ?: 'HubBot';
    $result['opchat_name'] = $result['opchat_name'] ?: 'OpChat';
    if (strcasecmp($result['hub_security'], $result['opchat_name']) === 0
        || strcasecmp($result['hub_security'], 'HubAdmin') === 0
        || strcasecmp($result['opchat_name'], 'HubAdmin') === 0) {
        throw new InvalidArgumentException('invalid_configuration');
    }
    foreach (['max_users' => [1, 6000], 'min_share' => [0, 1048576]] as $key => [$min, $max]) {
        $value = $input[$key] ?? '';
        if ($value === '' || $value === null) {
            $result[$key] = '';
        } elseif ((is_string($value) || is_int($value)) && preg_match('/\A[0-9]{1,7}\z/', (string) $value)
            && (int) $value >= $min && (int) $value <= $max) {
            $result[$key] = (string) (int) $value;
        } else {
            throw new InvalidArgumentException('invalid_configuration');
        }
    }
    return $result;
}

// Isolated service layer only: no public endpoint calls this function. A retry with
// the same request ID returns the original binding and never replaces its password.
// The caller must not log request bodies, traces or arguments containing secrets.
function wvo_create_protected_order(PDO $pdo, int $userId, string $name, string $requestId,
    string $workerId, #[\SensitiveParameter] string $masterPassword, ?array $configuration = null): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !wvo_https($_SERVER)) {
        throw new DomainException('https_post_required');
    }
    if ($userId < 1 || !wvo_valid_name($name) || !wvp_valid_hex($requestId, 64)
        || !wvp_valid_hex($workerId, 32) || !wvo_valid_master_password($masterPassword)) {
        throw new InvalidArgumentException('invalid_order');
    }
    $configurationJson = $configuration === null ? null
        : json_encode(wvo_validate_configuration($configuration), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT username,status FROM users WHERE id=? FOR UPDATE');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($user) || $user['status'] !== 'approved') {
            throw new DomainException('not_approved');
        }
        $stmt = $pdo->prepare('SELECT o.id,o.user_id,o.name,c.worker_id,c.key_version,cfg.configuration
            FROM winverli_orders o LEFT JOIN winverli_order_credentials c ON c.order_id=o.id
            LEFT JOIN winverli_order_configuration cfg ON cfg.order_id=o.id
            WHERE o.order_request_id=?');
        $stmt->execute([$requestId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if ((int) $existing['user_id'] !== $userId || $existing['name'] !== $name
                || !is_string($existing['worker_id']) || !hash_equals($existing['worker_id'], $workerId)
                || $existing['configuration'] !== $configurationJson) {
                throw new DomainException('request_conflict');
            }
            $pdo->commit();
            return ['id' => (int) $existing['id'], 'worker_id' => $existing['worker_id'],
                'key_version' => (int) $existing['key_version']];
        }
        $stmt = $pdo->prepare('SELECT hub_limit FROM winverli_order_limits WHERE user_id=?');
        $stmt->execute([$userId]);
        $limit = $stmt->fetchColumn();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM winverli_orders WHERE user_id=?');
        $stmt->execute([$userId]);
        if ((int) $stmt->fetchColumn() >= ($limit === false ? 1 : (int) $limit)) {
            throw new DomainException('limit_reached');
        }
        // Rotation takes this same identity lock before changing the active key.
        $stmt = $pdo->prepare('SELECT worker_id FROM winverli_worker_identities WHERE worker_id=? FOR UPDATE');
        $stmt->execute([$workerId]);
        if ($stmt->fetchColumn() === false) {
            throw new DomainException('worker_unavailable');
        }
        $stmt = $pdo->prepare("SELECT key_version,public_key,fingerprint FROM winverli_worker_keys
            WHERE worker_id=? AND status='active' ORDER BY key_version");
        $stmt->execute([$workerId]);
        $keys = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($keys) !== 1 || (int) $keys[0]['key_version'] < 1 || (int) $keys[0]['key_version'] > 2147483647) {
            throw new DomainException('worker_unavailable');
        }
        $key = wvp_key_details($keys[0]['public_key']);
        if (!hash_equals($keys[0]['fingerprint'], $key['fingerprint'])) {
            throw new DomainException('worker_unavailable');
        }
        $version = (int) $keys[0]['key_version'];
        try {
            $envelope = winverli_order_encrypt_master($key['pem'], $requestId, (string) $userId,
                $workerId, (string) $version, $masterPassword);
        } catch (InvalidArgumentException|RuntimeException $e) {
            throw new DomainException('encryption_unavailable');
        } finally {
            unset($masterPassword);
        }
        $stmt = $pdo->prepare("INSERT INTO winverli_orders (user_id,username,name,order_request_id,status)
            VALUES (?,?,?,?,'queued')");
        $stmt->execute([$userId, $user['username'], $name, $requestId]);
        $id = (int) $pdo->lastInsertId();
        if ($configurationJson !== null) {
            $stmt = $pdo->prepare('INSERT INTO winverli_order_configuration (order_id,configuration) VALUES (?,?)');
            $stmt->execute([$id, $configurationJson]);
        }
        $stmt = $pdo->prepare('INSERT INTO winverli_order_credentials
            (order_id,worker_id,key_version,envelope,expires_at)
            VALUES (?,?,?,?,UTC_TIMESTAMP() + INTERVAL 7 DAY)');
        $stmt->execute([$id, $workerId, $version, $envelope]);
        $pdo->commit();
        return ['id' => $id, 'worker_id' => $workerId, 'key_version' => $version];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062) {
            throw new DomainException('request_conflict');
        }
        throw $e;
    }
}

// Internal only. The caller must authenticate the worker identity before invoking
// this function. A repeated claim ID is never permission to run the task again.
function wvo_claim_protected_order(PDO $pdo, string $secret, string $workerId, string $claimRequestId): array
{
    if (!wvp_valid_hex($secret, 64) || !wvp_valid_hex($workerId, 32)
        || !wvp_valid_hex($claimRequestId, 64)) {
        throw new InvalidArgumentException('invalid_request');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM winverli_orders WHERE claim_request_id=? FOR UPDATE');
        $stmt->execute([$claimRequestId]);
        if ($stmt->fetchColumn() !== false) {
            throw new DomainException('claim_reconciliation_required');
        }
        $stmt = $pdo->prepare("SELECT o.id FROM winverli_orders o
            JOIN winverli_order_credentials c ON c.order_id=o.id
            WHERE c.worker_id=? AND o.status='claimed'
            LIMIT 1 FOR UPDATE");
        $stmt->execute([$workerId]);
        if ($stmt->fetchColumn() !== false) {
            throw new DomainException('worker_reconciliation_required');
        }
        $stmt = $pdo->prepare("SELECT o.id,o.user_id,o.username,o.name,o.order_request_id,
                c.worker_id,c.key_version,c.envelope,cfg.configuration
            FROM winverli_orders o
            JOIN users u ON u.id=o.user_id
            JOIN winverli_order_credentials c ON c.order_id=o.id
            JOIN winverli_worker_keys k ON k.worker_id=c.worker_id AND k.key_version=c.key_version
            LEFT JOIN winverli_order_configuration cfg ON cfg.order_id=o.id
            WHERE o.status='queued' AND u.status='approved' AND c.worker_id=?
                AND k.status IN ('active','retiring')
                AND c.envelope IS NOT NULL AND c.expires_at > UTC_TIMESTAMP()
            ORDER BY o.id LIMIT 1 FOR UPDATE");
        $stmt->execute([$workerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $pdo->commit();
            return ['status' => 'empty'];
        }
        $nonce = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare("UPDATE winverli_orders SET status='claimed',claim_request_id=?,lease_nonce=?,
            lease_until=UTC_TIMESTAMP() + INTERVAL 10 MINUTE WHERE id=? AND status='queued'");
        $stmt->execute([$claimRequestId, $nonce, $row['id']]);
        if ($stmt->rowCount() !== 1) {
            throw new DomainException('claim_reconciliation_required');
        }
        $stmt = $pdo->prepare('SELECT lease_until FROM winverli_orders WHERE id=?');
        $stmt->execute([$row['id']]);
        $expires = $stmt->fetchColumn();
        if (!is_string($expires)) {
            throw new RuntimeException('claim_expiry_unavailable');
        }
        $response = [
            'status' => 'claimed',
            'order' => [
                'id' => (int) $row['id'],
                'user_id' => (string) $row['user_id'],
                'user' => $row['username'],
                'name' => $row['name'],
                'order_request_id' => $row['order_request_id'],
                'worker_id' => $row['worker_id'],
                'key_version' => (int) $row['key_version'],
                'envelope' => $row['envelope'],
            ],
            'lease_token' => wvo_lease_token($secret, $nonce, (int) $row['id'], $claimRequestId),
            'lease_expires_at' => $expires . ' UTC',
        ];
        if ($row['configuration'] !== null) {
            $configuration = json_decode($row['configuration'], true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($configuration) || wvo_validate_configuration($configuration) !== $configuration) {
                throw new RuntimeException('invalid_saved_configuration');
            }
            $response['order']['configuration'] = $configuration;
        }
        $pdo->commit();
        return $response;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
            throw new DomainException('claim_reconciliation_required');
        }
        throw $e;
    }
}

function wvo_claim_proof_message(string $workerId, int $keyVersion, string $claimRequestId, int $signedAt): string
{
    if (!wvp_valid_hex($workerId, 32) || !wvp_valid_hex($claimRequestId, 64)
        || $keyVersion < 1 || $keyVersion > 2147483647 || $signedAt < 1 || $signedAt > 9999999999) {
        throw new InvalidArgumentException('invalid_request');
    }
    return "winverli-order-claim-v1\n" . $workerId . "\n" . $keyVersion
        . "\n" . $claimRequestId . "\n" . $signedAt;
}

function wvo_cancel_claim_proof_message(string $workerId, int $keyVersion, string $claimRequestId, int $signedAt): string
{
    $claim = wvo_claim_proof_message($workerId, $keyVersion, $claimRequestId, $signedAt);
    return 'winverli-order-cancel-v1' . substr($claim, strlen('winverli-order-claim-v1'));
}

// Atomically reserve the original ID before acknowledging its cancellation.
// A previously consumed claim is never treated as a successful cancellation.
function wvo_cancel_unconsumed_claim(PDO $pdo, string $workerId, int $keyVersion,
    string $claimRequestId, int $signedAt, string $signature): void
{
    $message = wvo_cancel_claim_proof_message($workerId, $keyVersion, $claimRequestId, $signedAt);
    $signatureBytes = base64_decode($signature, true);
    if (strlen($signature) > 1024 || !is_string($signatureBytes) || $signatureBytes === ''
        || base64_encode($signatureBytes) !== $signature) {
        throw new InvalidArgumentException('invalid_request');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT public_key,fingerprint FROM winverli_worker_keys
            WHERE worker_id=? AND key_version=? AND status='active' FOR UPDATE");
        $stmt->execute([$workerId, $keyVersion]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $now = $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        if (!is_array($row) || !is_numeric($now) || abs((int) $now - $signedAt) > 300) {
            throw new DomainException('worker_authentication_failed');
        }
        $key = wvp_key_details($row['public_key']);
        if (!hash_equals($row['fingerprint'], $key['fingerprint'])
            || openssl_verify($message, $signatureBytes, $key['pem'], OPENSSL_ALGO_SHA256) !== 1) {
            throw new DomainException('worker_authentication_failed');
        }
        $stmt = $pdo->prepare('SELECT id FROM winverli_orders WHERE claim_request_id=? FOR UPDATE');
        $stmt->execute([$claimRequestId]);
        if ($stmt->fetchColumn() !== false) {
            throw new DomainException('claim_reconciliation_required');
        }
        $stmt = $pdo->prepare('SELECT r.worker_id,r.key_version FROM winverli_worker_claim_cancellations c
            JOIN winverli_worker_claim_requests r ON r.request_id=c.request_id WHERE c.request_id=?');
        $stmt->execute([$claimRequestId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if ($existing['worker_id'] !== $workerId || (int) $existing['key_version'] !== $keyVersion) {
                throw new DomainException('claim_reconciliation_required');
            }
        } else {
            $stmt = $pdo->prepare('INSERT INTO winverli_worker_claim_requests
                (request_id,worker_id,key_version,signed_at,consumed_at) VALUES (?,?,?,?,UTC_TIMESTAMP())');
            $stmt->execute([$claimRequestId, $workerId, $keyVersion, $signedAt]);
            $stmt = $pdo->prepare('INSERT INTO winverli_worker_claim_cancellations (request_id,cancelled_at)
                VALUES (?,UTC_TIMESTAMP())');
            $stmt->execute([$claimRequestId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
            throw new DomainException('claim_reconciliation_required');
        }
        throw $e;
    }
}

// Internal only. Consumption is committed before the claim: a crash or error
// between these steps requires reconciliation, never an automatic retry.
function wvo_claim_authenticated_order(PDO $pdo, string $secret, string $workerId,
    int $keyVersion, string $claimRequestId, int $signedAt, string $signature): array
{
    $message = wvo_claim_proof_message($workerId, $keyVersion, $claimRequestId, $signedAt);
    if (!wvp_valid_hex($secret, 64) || strlen($signature) > 1024) {
        throw new InvalidArgumentException('invalid_request');
    }
    $signatureBytes = base64_decode($signature, true);
    if (!is_string($signatureBytes) || $signatureBytes === ''
        || base64_encode($signatureBytes) !== $signature) {
        throw new InvalidArgumentException('invalid_request');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT public_key,fingerprint FROM winverli_worker_keys
            WHERE worker_id=? AND key_version=? AND status='active' FOR UPDATE");
        $stmt->execute([$workerId, $keyVersion]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $now = $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        if (!is_array($row) || !is_numeric($now) || abs((int) $now - $signedAt) > 300) {
            throw new DomainException('worker_authentication_failed');
        }
        $key = wvp_key_details($row['public_key']);
        if (!hash_equals($row['fingerprint'], $key['fingerprint'])
            || openssl_verify($message, $signatureBytes, $key['pem'], OPENSSL_ALGO_SHA256) !== 1) {
            throw new DomainException('worker_authentication_failed');
        }
        $stmt = $pdo->prepare('INSERT INTO winverli_worker_claim_requests
            (request_id,worker_id,key_version,signed_at,consumed_at) VALUES (?,?,?,?,UTC_TIMESTAMP())');
        $stmt->execute([$claimRequestId, $workerId, $keyVersion, $signedAt]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
            throw new DomainException('claim_reconciliation_required');
        }
        throw $e;
    }
    return wvo_claim_protected_order($pdo, $secret, $workerId, $claimRequestId);
}

// A future scheduler must invoke this regularly; expiry alone does not erase data.
// Physical database logs and backups need their own retention policy.
function wvo_purge_expired_credentials(PDO $pdo, int $batch = 100): int
{
    if ($batch < 1 || $batch > 1000) {
        throw new InvalidArgumentException('invalid_batch');
    }
    $ids = $pdo->query("SELECT order_id FROM winverli_order_credentials
        WHERE envelope IS NOT NULL AND expires_at <= UTC_TIMESTAMP() ORDER BY expires_at,order_id LIMIT " . $batch)
        ->fetchAll(PDO::FETCH_COLUMN);
    $cleared = 0;
    foreach ($ids as $id) {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT status FROM winverli_orders WHERE id=? FOR UPDATE');
            $stmt->execute([$id]);
            $status = $stmt->fetchColumn();
            $stmt = $pdo->prepare('SELECT envelope IS NOT NULL AND expires_at <= UTC_TIMESTAMP()
                FROM winverli_order_credentials WHERE order_id=? FOR UPDATE');
            $stmt->execute([$id]);
            if ((int) $stmt->fetchColumn() === 1) {
                if ($status === 'queued' || $status === 'claimed') {
                    $stmt = $pdo->prepare("UPDATE winverli_orders SET status='reconciliation_required' WHERE id=?");
                    $stmt->execute([$id]);
                }
                $stmt = $pdo->prepare('UPDATE winverli_order_credentials
                    SET envelope=NULL,cleared_at=UTC_TIMESTAMP() WHERE order_id=?');
                $stmt->execute([$id]);
                $cleared++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
    return $cleared;
}

// For a future authenticated lifecycle that has explicitly resolved the order.
function wvo_clear_order_credential(PDO $pdo, int $orderId): bool
{
    if ($orderId < 1) {
        throw new InvalidArgumentException('invalid_order');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT status FROM winverli_orders WHERE id=? FOR UPDATE');
        $stmt->execute([$orderId]);
        $status = $stmt->fetchColumn();
        if ($status === false || !in_array($status, ['awaiting_access', 'reconciliation_required'], true)) {
            throw new DomainException('credential_still_required');
        }
        $stmt = $pdo->prepare('UPDATE winverli_order_credentials SET envelope=NULL,cleared_at=UTC_TIMESTAMP()
            WHERE order_id=? AND envelope IS NOT NULL');
        $stmt->execute([$orderId]);
        $changed = $stmt->rowCount() === 1;
        $pdo->commit();
        return $changed;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
