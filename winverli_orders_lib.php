<?php
declare(strict_types=1);

// This module never transports or stores master/database credentials.
function wvo_https(array $server): bool
{
    $https = $server['HTTPS'] ?? '';
    return is_string($https) && in_array(strtolower($https), ['on', '1'], true);
}

function wvo_config(array $config): ?array
{
    $c = $config['winverli_orders'] ?? null;
    if (!is_array($c) || ($c['enabled'] ?? false) !== true
        || !is_string($c['bearer_secret'] ?? null)
        || !preg_match('/\A[a-f0-9]{64}\z/', $c['bearer_secret'])) {
        return null;
    }
    if (array_key_exists('hub_server_host', $c)) {
        $host = $c['hub_server_host'];
        if (!is_string($host) || !wvo_valid_hub_host($host)) {
            return null;
        }
    }
    if (array_key_exists('worker_id', $c)
        && (!is_string($c['worker_id']) || !preg_match('/\A[a-f0-9]{32}\z/', $c['worker_id']))) {
        return null;
    }
    return $c;
}

function wvo_valid_hub_host(string $host): bool
{
    return strlen($host) <= 253
        && (filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/\A(?=.{1,253}\z)[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*\z/', $host) === 1);
}

function wvo_valid_name(string $name): bool
{
    return preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9 ._-]{2,63}\z/', $name) === 1;
}

function wvo_lease_token(string $secret, string $nonce, int $id, string $requestId): string
{
    return hash_hmac('sha256', "winverli-lease-v1\0" . $nonce . "\0" . $id . "\0" . $requestId, $secret);
}

function wvo_create_order(PDO $pdo, int $userId, string $name, string $requestId): int
{
    if (!wvo_valid_name($name) || !preg_match('/\A[a-f0-9]{64}\z/', $requestId)) {
        throw new InvalidArgumentException('invalid_order');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT username,status FROM users WHERE id=? FOR UPDATE');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($user) || $user['status'] !== 'approved') {
            throw new DomainException('not_approved');
        }
        $stmt = $pdo->prepare('SELECT id,user_id,name FROM winverli_orders WHERE order_request_id=?');
        $stmt->execute([$requestId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if ((int) $existing['user_id'] !== $userId || $existing['name'] !== $name) {
                throw new DomainException('request_conflict');
            }
            $pdo->commit();
            return (int) $existing['id'];
        }
        $stmt = $pdo->prepare('SELECT hub_limit FROM winverli_order_limits WHERE user_id=?');
        $stmt->execute([$userId]);
        $limit = $stmt->fetchColumn();
        $limit = $limit === false ? 1 : (int) $limit;
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM winverli_orders WHERE user_id=?');
        $stmt->execute([$userId]);
        if ((int) $stmt->fetchColumn() >= $limit) {
            throw new DomainException('limit_reached');
        }
        $stmt = $pdo->prepare("INSERT INTO winverli_orders (user_id,username,name,order_request_id,status)
            VALUES (?,?,?,?,'queued')");
        $stmt->execute([$userId, $user['username'], $name, $requestId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function wvo_set_limit(PDO $pdo, int $userId, int $limit): void
{
    if ($userId < 1 || $limit < 0 || $limit > 100) {
        throw new InvalidArgumentException('invalid_limit');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
        $stmt->execute([$userId]);
        if ($stmt->fetchColumn() === false) {
            throw new DomainException('user_not_found');
        }
        $stmt = $pdo->prepare('INSERT INTO winverli_order_limits (user_id,hub_limit) VALUES (?,?)
            ON DUPLICATE KEY UPDATE hub_limit=VALUES(hub_limit)');
        $stmt->execute([$userId, $limit]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function wvo_claim(PDO $pdo, string $secret, string $requestId): array
{
    if (!preg_match('/\A[a-f0-9]{64}\z/', $requestId)) {
        throw new InvalidArgumentException('invalid_request');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT *, lease_until > UTC_TIMESTAMP() AS lease_valid
            FROM winverli_orders WHERE claim_request_id=? FOR UPDATE');
        $stmt->execute([$requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if ($row['status'] !== 'claimed' || !(int) $row['lease_valid']) {
                throw new DomainException('lease_expired_reconciliation_required');
            }
        } else {
            $row = $pdo->query("SELECT o.* FROM winverli_orders o JOIN users u ON u.id=o.user_id
                WHERE o.status='queued' AND u.status='approved' ORDER BY o.id LIMIT 1 FOR UPDATE")
                ->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $pdo->commit();
                return ['status' => 'empty'];
            }
            $nonce = bin2hex(random_bytes(32));
            $stmt = $pdo->prepare("UPDATE winverli_orders SET status='claimed',claim_request_id=?,lease_nonce=?,
                lease_until=UTC_TIMESTAMP() + INTERVAL 10 MINUTE WHERE id=?");
            $stmt->execute([$requestId, $nonce, $row['id']]);
            $row['claim_request_id'] = $requestId;
            $row['lease_nonce'] = $nonce;
            $stmt = $pdo->prepare('SELECT lease_until FROM winverli_orders WHERE id=?');
            $stmt->execute([$row['id']]);
            $row['lease_until'] = $stmt->fetchColumn();
        }
        $response = [
            'status' => 'claimed',
            'order' => ['id' => (int) $row['id'], 'name' => $row['name'],
                'user' => $row['username']],
            'lease_token' => wvo_lease_token($secret, $row['lease_nonce'], (int) $row['id'], $requestId),
            'lease_expires_at' => $row['lease_until'] . ' UTC',
        ];
        $pdo->commit();
        return $response;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function wvo_complete(PDO $pdo, string $secret, int $id, string $token, string $result,
    ?string $hubHost = null, ?int $hubPort = null): string
{
    if ($id < 1 || !preg_match('/\A[a-f0-9]{64}\z/', $token)
        || !in_array($result, ['success', 'failed'], true)) {
        throw new InvalidArgumentException('invalid_request');
    }
    if (($result === 'success' && ($hubHost === null || !wvo_valid_hub_host($hubHost)
            || $hubPort === null || $hubPort < 1 || $hubPort > 65535))
        || ($result === 'failed' && ($hubHost !== null || $hubPort !== null))) {
        throw new InvalidArgumentException('invalid_install_result');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT *, lease_until > UTC_TIMESTAMP() AS lease_valid
            FROM winverli_orders WHERE id=? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['lease_nonce']) || !is_string($row['claim_request_id'])
            || !hash_equals(wvo_lease_token($secret, $row['lease_nonce'], $id, $row['claim_request_id']), $token)) {
            throw new DomainException('invalid_lease');
        }
        $status = $result === 'success' ? 'awaiting_access' : 'reconciliation_required';
        if ($row['status'] === $status) {
            if ($result === 'success'
                && ($row['hub_host'] !== $hubHost || (int) $row['hub_port'] !== $hubPort)) {
                throw new DomainException('result_conflict');
            }
            $pdo->commit();
            return $status;
        }
        if ($row['status'] !== 'claimed') {
            throw new DomainException('result_conflict');
        }
        if (!(int) $row['lease_valid']) {
            throw new DomainException('lease_expired_reconciliation_required');
        }
        $stmt = $pdo->prepare('UPDATE winverli_orders
            SET status=?,hub_host=?,hub_port=?,completed_at=UTC_TIMESTAMP() WHERE id=?');
        $stmt->execute([$status, $hubHost, $hubPort, $id]);
        $pdo->commit();
        return $status;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
