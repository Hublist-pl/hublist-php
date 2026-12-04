<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function demo_response(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function demo_license_expiry(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        demo_response(400, ['error' => 'Podaj poprawną datę ważności (RRRR-MM-DD).']);
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
    if ($date === false || $date->format('Y-m-d') !== $value) {
        demo_response(400, ['error' => 'Podaj poprawną datę ważności (RRRR-MM-DD).']);
    }
    return $value . ' 23:59:59';
}

function demo_installation_type(mixed $value): string
{
    if (!is_string($value) || !in_array($value, ['hub', 'dc_client'], true)) {
        demo_response(400, ['error' => 'Podaj poprawny rodzaj demo: hub albo dc_client.']);
    }
    return $value;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    demo_response(405, ['error' => 'Wymagany POST.']);
}
if ((!isset($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')
    && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    demo_response(403, ['error' => 'Wymagane HTTPS.']);
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 131072) {
    demo_response(413, ['error' => 'Za duże żądanie.']);
}

try {
    $input = json_decode(file_get_contents('php://input') ?: '', true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        demo_response(400, ['error' => 'Nieprawidłowe dane JSON.']);
    }
    $action = $input['action'] ?? null;
    $pdo = db();
    upgrade_demo($pdo);
    if ($action === 'start_trial') {
        $name = $input['name'] ?? null;
        $demoType = demo_installation_type($input['demo_type'] ?? null);
        if (!is_string($name) || trim($name) === '' || strlen($name) > 100) {
            demo_response(400, ['error' => 'Podaj nazwę instalacji (do 100 znaków).']);
        }
        $token = bin2hex(random_bytes(32));
        $licenseKey = bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO demo_installations (display_name,demo_type,token_hash,license_key,last_seen_at,last_ip,license_expires_at)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), ?, UTC_TIMESTAMP() + INTERVAL 1 DAY)')->execute([
                trim($name), $demoType, hash('sha256', $token), $licenseKey,
                normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? '')),
            ]);
        $expiry = $pdo->prepare('SELECT license_expires_at FROM demo_installations WHERE token_hash=?');
        $expiry->execute([hash('sha256', $token)]);
        $expiresAt = $expiry->fetchColumn();
        demo_response(200, ['token' => $token, 'installation_key' => $licenseKey,
            'demo_type' => $demoType, 'active' => true, 'license_expires_at' => $expiresAt]);
    }
    if ($action === 'activate') {
        $code = $input['code'] ?? null;
        $name = $input['name'] ?? null;
        $demoType = demo_installation_type($input['demo_type'] ?? null);
        if (!is_string($code) || !preg_match('/^[a-f0-9]{64}$/i', $code)
            || !is_string($name) || trim($name) === '' || strlen($name) > 100) {
            demo_response(400, ['error' => 'Podaj poprawny kod i nazwę instalacji (do 100 znaków).']);
        }
        $pdo->beginTransaction();
        try {
            $lookup = $pdo->prepare('SELECT id,license_expires_at FROM demo_invites WHERE code_hash=? AND used_at IS NULL
                AND expires_at > UTC_TIMESTAMP() AND (license_expires_at IS NULL OR license_expires_at > UTC_TIMESTAMP()) FOR UPDATE');
            $lookup->execute([hash('sha256', strtolower($code))]);
            $invite = $lookup->fetch();
            if ($invite === false) {
                $pdo->rollBack();
                demo_response(403, ['error' => 'Kod jest nieprawidłowy, wykorzystany lub wygasł.']);
            }
            $token = bin2hex(random_bytes(32));
            $licenseKey = bin2hex(random_bytes(16));
            $pdo->prepare('INSERT INTO demo_installations (display_name,demo_type,token_hash,license_key,last_seen_at,last_ip,license_expires_at)
                VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?)')->execute([
                    trim($name), $demoType, hash('sha256', $token), $licenseKey, normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? '')),
                    $invite['license_expires_at'],
                ]);
            $pdo->prepare('UPDATE demo_invites SET used_at=UTC_TIMESTAMP(),code_encrypted=NULL WHERE id=?')
                ->execute([$invite['id']]);
            $pdo->commit();
            demo_response(200, ['token' => $token, 'installation_key' => $licenseKey, 'demo_type' => $demoType, 'active' => true,
                'license_expires_at' => $invite['license_expires_at']]);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    $authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer ([a-f0-9]{64})$/i', $authorization, $matches)) {
        demo_response(401, ['error' => 'Wymagany token dostępu.']);
    }
    $tokenHash = hash('sha256', strtolower($matches[1]));
    if (in_array($action, ['list', 'invite', 'revoke', 'restore', 'set_expiry', 'set_type'], true)) {
        $management = $pdo->prepare('SELECT id FROM demo_management WHERE id=1 AND token_hash=?');
        $management->execute([$tokenHash]);
        if ($management->fetchColumn() === false) {
            demo_response(403, ['error' => 'Brak uprawnień zarządzania demo.']);
        }
        if ($action === 'list') {
            $rows = $pdo->query('SELECT id,display_name,demo_type,license_key,created_at,last_seen_at,last_ip,revoked_at,license_expires_at,
                network_ports_json,hub_running,dc_client_running,winverlihub_instances_json,
                (revoked_at IS NULL AND (license_expires_at IS NULL OR license_expires_at > UTC_TIMESTAMP())
                    AND last_seen_at >= UTC_TIMESTAMP()-INTERVAL 5 MINUTE) AS online
                FROM demo_installations ORDER BY id DESC LIMIT 1000')->fetchAll();
            $invites = $pdo->query('SELECT id,code_encrypted,created_at,expires_at,used_at,license_expires_at,
                (expires_at <= UTC_TIMESTAMP() OR license_expires_at IS NOT NULL
                    AND license_expires_at <= UTC_TIMESTAMP()) AS expired
                FROM demo_invites ORDER BY id DESC LIMIT 1000')->fetchAll();
            foreach ($invites as &$invite) {
                $invite['code'] = $invite['used_at'] === null && !(bool) $invite['expired']
                    && $invite['code_encrypted'] !== null
                    ? decrypt_secret_value($invite['code_encrypted']) : null;
                unset($invite['code_encrypted']);
            }
            unset($invite);
            $active = (int) $pdo->query('SELECT COUNT(*) FROM demo_installations WHERE revoked_at IS NULL
                AND (license_expires_at IS NULL OR license_expires_at > UTC_TIMESTAMP())
                AND last_seen_at >= UTC_TIMESTAMP()-INTERVAL 5 MINUTE')->fetchColumn();
            demo_response(200, ['active_count' => $active, 'installations' => $rows, 'invites' => $invites]);
        }
        if ($action === 'invite') {
            $licenseExpiry = demo_license_expiry($input['license_expires_on'] ?? null);
            if ($licenseExpiry !== null && $licenseExpiry <= gmdate('Y-m-d H:i:s')) {
                demo_response(400, ['error' => 'Data ważności licencji musi być w przyszłości.']);
            }
            $code = bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO demo_invites (code_hash,code_encrypted,expires_at,license_expires_at)
                VALUES (?,?,UTC_TIMESTAMP()+INTERVAL 7 DAY,?)')->execute([
                    hash('sha256', $code), encrypt_secret_value($code), $licenseExpiry,
                ]);
            demo_response(200, ['code' => $code, 'expires_in_days' => 7,
                'license_expires_at' => $licenseExpiry]);
        }
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            demo_response(400, ['error' => 'Nieprawidłowy identyfikator instalacji.']);
        }
        $exists = $pdo->prepare('SELECT id FROM demo_installations WHERE id=?');
        $exists->execute([$id]);
        if ($exists->fetchColumn() === false) {
            demo_response(404, ['error' => 'Nie znaleziono instalacji demo.']);
        }
        if ($action === 'set_type') {
            $demoType = demo_installation_type($input['demo_type'] ?? null);
            $pdo->prepare('UPDATE demo_installations SET demo_type=? WHERE id=?')->execute([$demoType, $id]);
            demo_response(200, ['demo_type' => $demoType]);
        }
        if ($action === 'set_expiry') {
            $licenseExpiry = demo_license_expiry($input['license_expires_on'] ?? null);
            $pdo->prepare('UPDATE demo_installations SET license_expires_at=? WHERE id=?')
                ->execute([$licenseExpiry, $id]);
            demo_response(200, ['license_expires_at' => $licenseExpiry]);
        }
        if ($action === 'restore') {
            $pdo->prepare('UPDATE demo_installations SET revoked_at=NULL WHERE id=?')->execute([$id]);
            demo_response(200, ['restored' => true]);
        }
        $pdo->prepare('UPDATE demo_installations SET revoked_at=UTC_TIMESTAMP() WHERE id=? AND revoked_at IS NULL')
            ->execute([$id]);
        demo_response(200, ['revoked' => true]);
    }
    if ($action === 'heartbeat') {
        $lookup = $pdo->prepare('SELECT id,demo_type,revoked_at,license_expires_at,license_key FROM demo_installations WHERE token_hash=?');
        $lookup->execute([$tokenHash]);
        $installation = $lookup->fetch();
        if (!$installation) {
            demo_response(403, ['active' => false, 'error' => 'Nieznana instalacja.']);
        }
        if ($installation['license_key'] === null) {
            $pdo->prepare('UPDATE demo_installations SET license_key=? WHERE id=? AND license_key IS NULL')
                ->execute([bin2hex(random_bytes(16)), $installation['id']]);
            $keyLookup = $pdo->prepare('SELECT license_key FROM demo_installations WHERE id=?');
            $keyLookup->execute([$installation['id']]);
            $installation['license_key'] = $keyLookup->fetchColumn();
            if (!is_string($installation['license_key']) || !preg_match('/^[a-f0-9]{32}$/', $installation['license_key'])) {
                throw new RuntimeException('Nie można potwierdzić klucza instalacji demo.');
            }
        }
        if ($installation['revoked_at'] !== null) {
            demo_response(403, ['active' => false, 'installation_key' => $installation['license_key'], 'license_expires_at' => $installation['license_expires_at'],
                'error' => 'Dostęp do demo został cofnięty.']);
        }
        if ($installation['license_expires_at'] !== null
            && $installation['license_expires_at'] <= gmdate('Y-m-d H:i:s')) {
            demo_response(403, ['active' => false, 'installation_key' => $installation['license_key'], 'license_expires_at' => $installation['license_expires_at'],
                'error' => 'Ważność licencji demo wygasła.']);
        }
        $reportsNetwork = array_key_exists('network_ports', $input)
            && array_key_exists('hub_running', $input);
        $ports = $input['network_ports'] ?? null;
        $hubRunning = $input['hub_running'] ?? false;
        if (!is_bool($hubRunning) || ($ports !== null && (!is_array($ports)
            || !array_is_list($ports) || count($ports) > 16))) {
            demo_response(400, ['error' => 'Nieprawidłowy stan portów demo.']);
        }
        if ($ports !== null) {
            foreach ($ports as $port) {
                if (!is_array($port)
                    || !is_string($port['service'] ?? null)
                    || !preg_match('/^[a-zA-Z0-9 _-]{1,40}$/', $port['service'])
                    || !is_int($port['port'] ?? null) || $port['port'] < 1 || $port['port'] > 65535
                    || !in_array($port['protocol'] ?? null, ['TCP', 'UDP'], true)
                    || !is_bool($port['enabled'] ?? null)) {
                    demo_response(400, ['error' => 'Nieprawidłowa pozycja portu demo.']);
                }
            }
        }
        $winHubs = $input['winverlihub_instances'] ?? null;
        if ($winHubs !== null) {
            if (!is_array($winHubs) || !array_is_list($winHubs) || count($winHubs) > 512) {
                demo_response(400, ['error' => 'Nieprawidłowa lista hubów WinVerliHub.']);
            }
            foreach ($winHubs as $hub) {
                if (!is_array($hub) || array_diff(array_keys($hub), ['name', 'running', 'ip', 'port', 'users']) !== []
                    || !is_string($hub['name'] ?? null)
                    || strlen($hub['name']) < 1 || strlen($hub['name']) > 80
                    || !is_bool($hub['running'] ?? null)
                    || !array_key_exists('ip', $hub) || !array_key_exists('port', $hub)
                    || !array_key_exists('users', $hub)
                    || ($hub['ip'] !== null && (!is_string($hub['ip'])
                        || filter_var($hub['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false))
                    || ($hub['port'] !== null && (!is_int($hub['port']) || $hub['port'] < 1 || $hub['port'] > 65535))
                    || ($hub['users'] !== null && (!is_int($hub['users']) || $hub['users'] < 0))
                    || (!$hub['running'] && ($hub['ip'] !== null || $hub['port'] !== null || $hub['users'] !== null))) {
                    demo_response(400, ['error' => 'Nieprawidłowy stan huba WinVerliHub.']);
                }
            }
        }
        $clientIp = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($installation['demo_type'] === 'dc_client') {
            $clientRunning = $input['dc_client_running'] ?? null;
            if (!is_bool($clientRunning) || array_key_exists('network_ports', $input)
                || array_key_exists('hub_running', $input) || array_key_exists('winverlihub_instances', $input)) {
                demo_response(400, ['error' => 'Nieprawidłowy stan klienta demo.']);
            }
            $pdo->prepare('UPDATE demo_installations SET last_seen_at=UTC_TIMESTAMP(),last_ip=?,
                dc_client_running=?,hub_running=0,network_ports_json=NULL,winverlihub_instances_json=NULL WHERE id=?')
                ->execute([$clientIp, $clientRunning ? 1 : 0, $installation['id']]);
        } elseif ($reportsNetwork) {
            $portsJson = $ports === null ? null : json_encode($ports, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $winHubsJson = $winHubs === null ? null : json_encode($winHubs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $pdo->prepare('UPDATE demo_installations SET last_seen_at=UTC_TIMESTAMP(),last_ip=?,
                network_ports_json=?,hub_running=?,winverlihub_instances_json=? WHERE id=?')
                ->execute([$clientIp, $portsJson, $hubRunning ? 1 : 0, $winHubsJson, $installation['id']]);
        } else {
            $pdo->prepare('UPDATE demo_installations SET last_seen_at=UTC_TIMESTAMP(),last_ip=?,
                winverlihub_instances_json=NULL WHERE id=?')
                ->execute([$clientIp, $installation['id']]);
        }
        demo_response(200, ['active' => true, 'installation_key' => $installation['license_key'], 'demo_type' => $installation['demo_type'],
            'winverlihub_supported' => true,
            'license_expires_at' => $installation['license_expires_at']]);
    }
    demo_response(400, ['error' => 'Nieznana operacja.']);
} catch (JsonException $exception) {
    demo_response(400, ['error' => 'Nieprawidłowe dane JSON.']);
} catch (Throwable $exception) {
    error_log('Demo API: ' . $exception->getMessage());
    demo_response(500, ['error' => 'Serwer demo jest chwilowo niedostępny.']);
}