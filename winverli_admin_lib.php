<?php
declare(strict_types=1);
require_once __DIR__ . '/winverli_orders_secure_lib.php';
require_once __DIR__ . '/winverli_admin_settings.php';

function wva_configuration(array $input): array
{
    $keys = ['hub_name', 'hub_desc', 'hub_topic', 'hub_owner', 'hub_category', 'hub_security', 'opchat_name'];
    if (count($input) !== count($keys) || array_diff($keys, array_keys($input)) !== []
        || !is_string($input['hub_name']) || !wvo_valid_name($input['hub_name'])) {
        throw new InvalidArgumentException('invalid_configuration');
    }
    $validated = wvo_validate_configuration($input);
    $result = ['hub_name' => $input['hub_name']];
    foreach (array_slice($keys, 1) as $key) {
        $result[$key] = $validated[$key];
    }
    return $result;
}

function wva_snapshot(array $input): array
{
    if (!in_array(count($input), [3, 6], true) || !is_bool($input['running'] ?? null)
        || !is_array($input['configuration'] ?? null)
        || !is_string($input['revision'] ?? null) || !wvp_valid_hex($input['revision'], 64)) {
        throw new InvalidArgumentException('invalid_snapshot');
    }
    $configuration = wva_configuration($input['configuration']);
    if ($configuration != $input['configuration']) throw new InvalidArgumentException('invalid_snapshot');
    $result = ['running' => $input['running'], 'configuration' => $configuration, 'revision' => $input['revision']];
    if (count($input) === 6) {
        if (!is_array($input['settings'] ?? null) || !is_string($input['settings_revision'] ?? null)
            || !wvp_valid_hex($input['settings_revision'], 64) || !is_string($input['settings_schema'] ?? null)
            || !hash_equals(wva_settings_schema(), $input['settings_schema'])) {
            throw new InvalidArgumentException('invalid_settings_snapshot');
        }
        $settings = wva_settings($input['settings']);
        foreach ($configuration as $name => $value) {
            if (($settings[$name] ?? null) !== $value) throw new InvalidArgumentException('invalid_settings_snapshot');
        }
        $result += ['settings' => $settings, 'settings_revision' => $input['settings_revision'],
            'settings_schema' => $input['settings_schema']];
    }
    if (strlen(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 60000) {
        throw new InvalidArgumentException('snapshot_too_large');
    }
    return $result;
}

function wva_owned_hub(PDO $pdo, int $userId, int $orderId, bool $lock = false): array
{
    $stmt = $pdo->prepare("SELECT o.id,o.user_id,o.name,o.status,o.hub_host,o.hub_port,c.worker_id
        FROM winverli_orders o JOIN users u ON u.id=o.user_id
        JOIN winverli_order_credentials c ON c.order_id=o.id
        WHERE o.id=? AND o.user_id=? AND u.status='approved'" . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$orderId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        throw new DomainException('hub_unavailable');
    }
    return $row;
}

function wva_enqueue(PDO $pdo, int $userId, int $orderId, string $requestId, string $action, array $input): int
{
    if (!wvp_valid_hex($requestId, 64) || !in_array($action, ['refresh', 'start', 'stop', 'restart', 'configure', 'settings'], true)) {
        throw new InvalidArgumentException('invalid_command');
    }
    $payload = [];
    if ($action === 'configure') {
        if (count($input) !== 2 || !is_array($input['configuration'] ?? null)
            || !is_string($input['revision'] ?? null) || !wvp_valid_hex($input['revision'], 64)) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        $payload = ['configuration' => wva_configuration($input['configuration']), 'revision' => $input['revision']];
    } elseif ($action === 'settings') {
        if (count($input) !== 3 || !is_array($input['settings'] ?? null)
            || !is_string($input['revision'] ?? null) || !wvp_valid_hex($input['revision'], 64)
            || !is_string($input['schema'] ?? null) || !hash_equals(wva_settings_schema(), $input['schema'])) {
            throw new InvalidArgumentException('invalid_settings');
        }
        $payload = ['settings' => wva_settings($input['settings'], true),
            'revision' => $input['revision'], 'schema' => $input['schema']];
    } elseif ($input !== []) {
        throw new InvalidArgumentException('invalid_command');
    }
    $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    if (strlen($json) > 60000) throw new InvalidArgumentException('settings_too_large');
    $pdo->beginTransaction();
    try {
        $hub = wva_owned_hub($pdo, $userId, $orderId, true);
        if ($hub['status'] !== 'awaiting_access') {
            throw new DomainException('installation_unresolved');
        }
        $stmt = $pdo->prepare('SELECT id,order_id,user_id,action,payload FROM winverli_admin_jobs WHERE request_id=?');
        $stmt->execute([$requestId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if ((int) $existing['order_id'] !== $orderId || (int) $existing['user_id'] !== $userId
                || $existing['action'] !== $action || $existing['payload'] !== $json) {
                throw new DomainException('request_conflict');
            }
            $pdo->commit();
            return (int) $existing['id'];
        }
        $stmt = $pdo->prepare("UPDATE winverli_admin_jobs SET status='expired',busy_order=NULL,
            completed_at=UTC_TIMESTAMP(),result_code='expired'
            WHERE order_id=? AND status='queued' AND created_at<UTC_TIMESTAMP()-INTERVAL 10 MINUTE");
        $stmt->execute([$orderId]);
        $stmt = $pdo->prepare('SELECT id FROM winverli_admin_jobs WHERE busy_order=?');
        $stmt->execute([$orderId]);
        if ($stmt->fetchColumn() !== false) {
            throw new DomainException('hub_busy');
        }
        if ($action === 'configure' || $action === 'settings') {
            $stmt = $pdo->prepare('SELECT snapshot FROM winverli_admin_state WHERE order_id=?
                AND reported_at>UTC_TIMESTAMP()-INTERVAL 10 MINUTE');
            $stmt->execute([$orderId]);
            $snapshot = $stmt->fetchColumn();
            $state = is_string($snapshot) ? json_decode($snapshot, true, 16, JSON_THROW_ON_ERROR) : null;
            $revisionKey = $action === 'settings' ? 'settings_revision' : 'revision';
            if (!is_array($state) || ($state['running'] ?? null) !== false
                || ($state[$revisionKey] ?? null) !== $payload['revision']) {
                throw new DomainException('refresh_stopped_hub');
            }
            if ($action === 'settings') {
                if (($state['settings_schema'] ?? null) !== $payload['schema']) {
                    throw new DomainException('settings_worker_required');
                }
                $merged = $state['settings'];
                foreach ($payload['settings'] as $name => $value) {
                    if (!array_key_exists($name, $merged)) throw new InvalidArgumentException('unknown_setting');
                    $merged[$name] = $value;
                }
                wva_settings($merged);
                $basic = wva_configuration(array_intersect_key($merged, $state['configuration']));
                foreach ($basic as $name => $value) {
                    if ($value !== $merged[$name]) throw new InvalidArgumentException('invalid_configuration');
                }
                $changed = array_filter($payload['settings'], static fn(string $value, string $name): bool =>
                    $value !== $state['settings'][$name], ARRAY_FILTER_USE_BOTH);
                if ($changed === []) throw new DomainException('settings_unchanged');
            }
        }
        $stmt = $pdo->prepare("INSERT INTO winverli_admin_jobs
            (order_id,user_id,worker_id,request_id,action,payload,status,busy_order,created_at)
            VALUES (?,?,?,?,?,?,'queued',?,UTC_TIMESTAMP())");
        $stmt->execute([$orderId, $userId, $hub['worker_id'], $requestId, $action, $json, $orderId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function wva_worker_request(PDO $pdo, array $envelope): array
{
    if (count($envelope) !== 6 || !is_string($envelope['worker_id'] ?? null)
        || !wvp_valid_hex($envelope['worker_id'], 32) || !is_int($envelope['key_version'] ?? null)
        || $envelope['key_version'] < 1 || $envelope['key_version'] > 2147483647
        || !is_string($envelope['request_id'] ?? null) || !wvp_valid_hex($envelope['request_id'], 64)
        || !is_int($envelope['signed_at'] ?? null) || $envelope['signed_at'] < 1
        || !is_string($envelope['payload'] ?? null) || strlen($envelope['payload']) > 131072
        || !is_string($envelope['signature'] ?? null) || strlen($envelope['signature']) > 1024) {
        throw new InvalidArgumentException('invalid_request');
    }
    $payload = json_decode($envelope['payload'], true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !in_array($payload['action'] ?? null, ['claim', 'complete'], true)) {
        throw new InvalidArgumentException('invalid_request');
    }
    $signature = base64_decode($envelope['signature'], true);
    $message = "winverli-admin-v1\n" . $envelope['worker_id'] . "\n" . $envelope['key_version']
        . "\n" . $envelope['request_id'] . "\n" . $envelope['signed_at'] . "\n"
        . hash('sha256', $envelope['payload']);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT worker_id FROM winverli_worker_identities WHERE worker_id=? FOR UPDATE');
        $stmt->execute([$envelope['worker_id']]);
        if ($stmt->fetchColumn() === false) throw new DomainException('unauthorized_worker');
        $stmt = $pdo->prepare("SELECT public_key,fingerprint FROM winverli_worker_keys
            WHERE worker_id=? AND key_version=? AND status='active' FOR UPDATE");
        $stmt->execute([$envelope['worker_id'], $envelope['key_version']]);
        $key = $stmt->fetch(PDO::FETCH_ASSOC);
        $now = (int) $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        if (!is_array($key) || abs($now - $envelope['signed_at']) > 300 || !is_string($signature)
            || openssl_verify($message, $signature, $key['public_key'], OPENSSL_ALGO_SHA256) !== 1) {
            throw new DomainException('unauthorized_worker');
        }
        $details = wvp_key_details($key['public_key']);
        if (!hash_equals($key['fingerprint'], $details['fingerprint'])) {
            throw new DomainException('unauthorized_worker');
        }
        $stmt = $pdo->prepare('INSERT INTO winverli_admin_requests VALUES (?,UTC_TIMESTAMP())');
        $stmt->execute([$envelope['request_id']]);
        $result = $payload['action'] === 'claim'
            ? wva_claim($pdo, $envelope['worker_id'], $payload)
            : wva_complete($pdo, $envelope['worker_id'], $payload);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
            throw new DomainException('request_replayed');
        }
        throw $e;
    }
}

function wva_claim(PDO $pdo, string $workerId, array $payload): array
{
    if (count($payload) !== 1) throw new InvalidArgumentException('invalid_request');
    $stmt = $pdo->prepare("UPDATE winverli_admin_jobs SET status='expired',busy_order=NULL,
        completed_at=UTC_TIMESTAMP(),result_code='expired' WHERE worker_id=? AND status='queued'
        AND created_at<UTC_TIMESTAMP()-INTERVAL 10 MINUTE");
    $stmt->execute([$workerId]);
    $stmt = $pdo->prepare("SELECT j.* FROM winverli_admin_jobs j
        JOIN winverli_orders o ON o.id=j.order_id JOIN users u ON u.id=o.user_id
        JOIN winverli_order_credentials c ON c.order_id=o.id
        WHERE j.worker_id=? AND j.status='queued' AND o.status='awaiting_access'
        AND j.user_id=o.user_id AND u.status='approved' AND c.worker_id=j.worker_id
        ORDER BY j.id LIMIT 1 FOR UPDATE");
    $stmt->execute([$workerId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($job)) return ['status' => 'empty'];
    $token = bin2hex(random_bytes(32));
    $stmt = $pdo->prepare("UPDATE winverli_admin_jobs SET status='claimed',lease_hash=?,claimed_at=UTC_TIMESTAMP() WHERE id=?");
    $stmt->execute([hash('sha256', $token), $job['id']]);
    return ['status' => 'claimed', 'job' => [
        'id' => (int) $job['id'], 'order_id' => (int) $job['order_id'], 'action' => $job['action'],
        'payload' => (object) json_decode($job['payload'], true, 16, JSON_THROW_ON_ERROR), 'lease_token' => $token,
    ]];
}

function wva_complete(PDO $pdo, string $workerId, array $payload): array
{
    if (count($payload) !== 6 || !is_int($payload['id'] ?? null) || $payload['id'] < 1
        || !is_string($payload['lease_token'] ?? null) || !wvp_valid_hex($payload['lease_token'], 64)
        || !in_array($payload['result'] ?? null, ['succeeded', 'failed'], true)
        || !in_array($payload['code'] ?? null, ['ok', 'execution_failed'], true)
        || ($payload['result'] === 'succeeded'
            ? ($payload['code'] !== 'ok' || !is_array($payload['snapshot'] ?? null))
            : ($payload['code'] !== 'execution_failed' || ($payload['snapshot'] ?? null) !== null))) {
        throw new InvalidArgumentException('invalid_result');
    }
    $snapshot = $payload['result'] === 'succeeded' ? wva_snapshot($payload['snapshot']) : null;
    $stmt = $pdo->prepare('SELECT * FROM winverli_admin_jobs WHERE id=? AND worker_id=? FOR UPDATE');
    $stmt->execute([$payload['id'], $workerId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($job) || !is_string($job['lease_hash'])
        || !hash_equals($job['lease_hash'], hash('sha256', $payload['lease_token']))) {
        throw new DomainException('job_conflict');
    }
    if ($job['status'] === $payload['result']) return ['status' => 'recorded'];
    if ($job['status'] !== 'claimed') throw new DomainException('job_conflict');
    $stmt = $pdo->prepare('UPDATE winverli_admin_jobs SET status=?,result_code=?,completed_at=UTC_TIMESTAMP(),
        busy_order=? WHERE id=?');
    $stmt->execute([$payload['result'], $payload['code'],
        $payload['result'] === 'succeeded' ? null : $job['order_id'], $job['id']]);
    if ($snapshot !== null) {
        $stmt = $pdo->prepare('INSERT INTO winverli_admin_state (order_id,job_id,snapshot,reported_at)
            VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE job_id=VALUES(job_id),
            snapshot=VALUES(snapshot),reported_at=VALUES(reported_at)');
        $stmt->execute([$job['order_id'], $job['id'], json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }
    return ['status' => 'recorded'];
}
