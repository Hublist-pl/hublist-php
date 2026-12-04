<?php
declare(strict_types=1);

// The web layer must authenticate administrators and enforce CSRF.
function wvp_key_details(string $pem): array
{
    if (strlen($pem) > 8192 || !preg_match('/\A-----BEGIN PUBLIC KEY-----\r?\n[A-Za-z0-9+\/=\r\n]+-----END PUBLIC KEY-----\s*\z/', $pem)) {
        throw new InvalidArgumentException('invalid_public_key');
    }
    $key = openssl_pkey_get_public($pem);
    $details = $key === false ? false : openssl_pkey_get_details($key);
    if (!is_array($details) || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) {
        throw new InvalidArgumentException('invalid_public_key');
    }
    $canonical = $details['key'];
    $encoded = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s/', '', $canonical);
    $der = is_string($encoded) ? base64_decode($encoded, true) : false;
    if (!is_string($der) || $der === '') {
        throw new InvalidArgumentException('invalid_public_key');
    }
    return ['pem' => $canonical, 'fingerprint' => hash('sha256', $der)];
}

function wvp_valid_hex(string $value, int $length): bool
{
    return strlen($value) === $length && preg_match('/\A[a-f0-9]+\z/', $value) === 1;
}

function wvp_config(array $config): ?array
{
    $c = $config['winverli_worker_pairing'] ?? null;
    if (!is_array($c) || ($c['enabled'] ?? false) !== true
        || !is_string($c['bearer_secret'] ?? null)
        || !wvp_valid_hex($c['bearer_secret'], 64)) {
        return null;
    }
    return $c;
}

function wvp_rate_limit(PDO $pdo, string $secret, array $limits): bool
{
    $buckets = [];
    foreach ($limits as [$name, $subject, $window, $maximum]) {
        $slot = intdiv(time(), $window);
        $key = hash_hmac('sha256', "wvp-rate-v1\0$name\0$subject\0$slot", $secret);
        $buckets[$key] = $maximum;
    }
    ksort($buckets);
    $pdo->beginTransaction();
    try {
        $allowed = true;
        foreach ($buckets as $key => $maximum) {
            $stmt = $pdo->prepare('INSERT INTO winverli_worker_pair_rate_limits (bucket,attempts,expires_at)
                VALUES (?,1,UTC_TIMESTAMP() + INTERVAL 2 HOUR)
                ON DUPLICATE KEY UPDATE attempts=attempts+1');
            $stmt->execute([$key]);
            $stmt = $pdo->prepare('SELECT attempts FROM winverli_worker_pair_rate_limits WHERE bucket=?');
            $stmt->execute([$key]);
            if ((int) $stmt->fetchColumn() > $maximum) {
                $allowed = false;
            }
        }
        $pdo->commit();
        if (random_int(1, 100) === 1) {
            try {
                $pdo->exec('DELETE FROM winverli_worker_pair_rate_limits WHERE expires_at < UTC_TIMESTAMP() LIMIT 1000');
            } catch (Throwable $e) {
                error_log('WinVerliHub worker pairing rate cleanup failed');
            }
        }
        return $allowed;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function wvp_proof_message(string $pairingId, string $workerId, string $fingerprint, string $challenge): string
{
    if (!wvp_valid_hex($pairingId, 32) || !wvp_valid_hex($workerId, 32)
        || !wvp_valid_hex($fingerprint, 64) || !wvp_valid_hex($challenge, 64)) {
        throw new InvalidArgumentException('invalid_pairing');
    }
    return "winverli-order-worker-pair-v1\n" . $pairingId . "\n" . $workerId . "\n" . $fingerprint . "\n" . $challenge;
}

function wvp_begin(PDO $pdo, string $workerId, string $publicKey): array
{
    if (!wvp_valid_hex($workerId, 32)) {
        throw new InvalidArgumentException('invalid_worker');
    }
    $key = wvp_key_details($publicKey);
    $pairingId = bin2hex(random_bytes(16));
    $challenge = bin2hex(random_bytes(32));
    $stmt = $pdo->prepare("INSERT INTO winverli_worker_pair_requests
        (id,worker_id,public_key,fingerprint,challenge_hash,status,expires_at)
        VALUES (?,?,?,?,?,'pending',UTC_TIMESTAMP() + INTERVAL 10 MINUTE)");
    $stmt->execute([$pairingId, $workerId, $key['pem'], $key['fingerprint'], hash('sha256', $challenge)]);
    return ['pairing_id' => $pairingId, 'worker_id' => $workerId,
        'fingerprint' => $key['fingerprint'], 'challenge' => $challenge];
}

function wvp_prove(PDO $pdo, string $pairingId, string $challenge, string $signature): void
{
    if (!wvp_valid_hex($pairingId, 32) || !wvp_valid_hex($challenge, 64)
        || strlen($signature) > 1024) {
        throw new InvalidArgumentException('invalid_pairing');
    }
    $signatureBytes = base64_decode($signature, true);
    if (!is_string($signatureBytes) || $signatureBytes === '') {
        throw new InvalidArgumentException('invalid_pairing');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT *, expires_at > UTC_TIMESTAMP() AS valid_time
            FROM winverli_worker_pair_requests WHERE id=? FOR UPDATE');
        $stmt->execute([$pairingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['status'] !== 'pending' || !(int) $row['valid_time']
            || !is_string($row['challenge_hash'])
            || !hash_equals($row['challenge_hash'], hash('sha256', $challenge))) {
            throw new DomainException('pairing_rejected');
        }
        $key = wvp_key_details($row['public_key']);
        if (!hash_equals($row['fingerprint'], $key['fingerprint'])
            || openssl_verify(wvp_proof_message($pairingId, $row['worker_id'], $row['fingerprint'], $challenge),
                $signatureBytes, $key['pem'], OPENSSL_ALGO_SHA256) !== 1) {
            throw new DomainException('pairing_rejected');
        }
        $stmt = $pdo->prepare("UPDATE winverli_worker_pair_requests SET status='proved',
            proof_verified_at=UTC_TIMESTAMP(),challenge_hash=NULL WHERE id=?");
        $stmt->execute([$pairingId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function wvp_approve(PDO $pdo, string $pairingId, string $comparedWorkerId,
    string $comparedFingerprint, string $administratorId): array
{
    if (!wvp_valid_hex($pairingId, 32) || !wvp_valid_hex($comparedWorkerId, 32)
        || !wvp_valid_hex($comparedFingerprint, 64)
        || !preg_match('/\A(?:admin|member):[1-9][0-9]{0,18}\z/', $administratorId)) {
        throw new InvalidArgumentException('invalid_pairing');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT *, expires_at > UTC_TIMESTAMP() AS valid_time
            FROM winverli_worker_pair_requests WHERE id=? FOR UPDATE');
        $stmt->execute([$pairingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['status'] !== 'proved' || !(int) $row['valid_time']
            || $row['proof_verified_at'] === null
            || !hash_equals($row['worker_id'], $comparedWorkerId)
            || !hash_equals($row['fingerprint'], $comparedFingerprint)) {
            throw new DomainException('pairing_rejected');
        }
        $key = wvp_key_details($row['public_key']);
        if (!hash_equals($row['fingerprint'], $key['fingerprint'])) {
            throw new DomainException('pairing_rejected');
        }
        $stmt = $pdo->prepare('INSERT INTO winverli_worker_identities (worker_id,next_version)
            VALUES (?,1) ON DUPLICATE KEY UPDATE worker_id=VALUES(worker_id)');
        $stmt->execute([$row['worker_id']]);
        $stmt = $pdo->prepare('SELECT next_version FROM winverli_worker_identities WHERE worker_id=? FOR UPDATE');
        $stmt->execute([$row['worker_id']]);
        $version = (int) $stmt->fetchColumn();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM winverli_worker_keys WHERE fingerprint=?');
        $stmt->execute([$row['fingerprint']]);
        if ((int) $stmt->fetchColumn() !== 0) {
            throw new DomainException('key_already_registered');
        }
        $stmt = $pdo->prepare("UPDATE winverli_worker_keys SET status='retiring'
            WHERE worker_id=? AND status='active'");
        $stmt->execute([$row['worker_id']]);
        $stmt = $pdo->prepare("INSERT INTO winverli_worker_keys
            (worker_id,key_version,fingerprint,public_key,status,approved_by)
            VALUES (?,?,?,?,'active',?)");
        $stmt->execute([$row['worker_id'], $version, $row['fingerprint'], $key['pem'], $administratorId]);
        $stmt = $pdo->prepare('UPDATE winverli_worker_identities SET next_version=? WHERE worker_id=?');
        $stmt->execute([$version + 1, $row['worker_id']]);
        $stmt = $pdo->prepare("UPDATE winverli_worker_pair_requests
            SET status='approved',challenge_hash=NULL WHERE id=?");
        $stmt->execute([$pairingId]);
        $pdo->commit();
        return ['worker_id' => $row['worker_id'], 'key_version' => $version, 'fingerprint' => $row['fingerprint']];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
