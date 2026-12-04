<?php
declare(strict_types=1);

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/pinger.php';
require_once __DIR__ . '/imports.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function pinger_api_reply(int $status, array $payload): never
{
    $payload['base_url'] = site_base_url();
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function pinger_api_log_activity(PDO $pdo, string $component, string $message): void
{
    try {
        log_application_event($pdo, 'info', $component, $message);
    } catch (Throwable $exception) {
        error_log('Hublist could not save remote pinger activity: ' . $exception->getMessage());
    }
}

function pinger_api_diagnostic_events(array $data): array
{
    $events = $data['diagnostic_events'] ?? [];
    if (!is_array($events) || !array_is_list($events) || count($events) > 100) {
        pinger_api_reply(400, ['error' => 'invalid_diagnostic_events']);
    }
    $durationMs = array_key_exists('diagnostic_duration_ms', $data)
        ? pinger_api_integer($data, 'diagnostic_duration_ms', 0, 1800000, false) : 0;
    $allowedTypes = [
        'cycle_started', 'connection_attempt', 'connected', 'handshake_complete',
        'protocol_fallback', 'retry', 'attempt_finished', 'myinfo_received',
        'hubinfo_received', 'nicklist_received', 'getinfo_requested',
        'share_collection_finished', 'binf_received',
        'client_compatible_fallback', 'client_compatible_fallback_finished',
    ];
    $validated = [];
    foreach ($events as $event) {
        if (!is_array($event)) {
            pinger_api_reply(400, ['error' => 'invalid_diagnostic_event']);
        }
        $eventType = $event['event_type'] ?? null;
        $message = $event['message'] ?? null;
        $elapsedMs = $event['elapsed_ms'] ?? null;
        if (!is_string($eventType) || !in_array($eventType, $allowedTypes, true)
            || !is_string($message) || strlen($message) > 4000
            || !is_int($elapsedMs) || $elapsedMs < 0 || $elapsedMs > $durationMs
            || utf8_length($message) === null) {
            pinger_api_reply(400, ['error' => 'invalid_diagnostic_event']);
        }
        $message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $message);
        if (!is_string($message)) {
            pinger_api_reply(400, ['error' => 'invalid_diagnostic_event']);
        }
        $message = trim(utf8_truncate($message, 1000));
        if ($message === '') {
            pinger_api_reply(400, ['error' => 'invalid_diagnostic_event']);
        }
        $validated[] = [
            'event_type' => $eventType,
            'message' => $message,
            'elapsed_ms' => $elapsedMs,
        ];
    }
    return ['duration_ms' => $durationMs, 'events' => $validated];
}

function pinger_api_record_diagnostic_event(
    PDO $pdo,
    int $hubId,
    string $eventType,
    string $message,
    int $ageMs = 0
): void {
    $ageMicroseconds = max(0, $ageMs) * 1000;
    $insert = $pdo->prepare(
        'INSERT INTO remote_pinger_events (hub_id,event_type,message,occurred_at)
         VALUES (?,?,?,DATE_SUB(UTC_TIMESTAMP(3), INTERVAL '
            . $ageMicroseconds . ' MICROSECOND))'
    );
    $insert->execute([$hubId, $eventType, $message]);
}

function pinger_api_save_diagnostic_events(
    PDO $pdo,
    int $hubId,
    array $diagnostics,
    ?array $finalEvent = null
): void {
    foreach ($diagnostics['events'] as $event) {
        pinger_api_record_diagnostic_event(
            $pdo,
            $hubId,
            $event['event_type'],
            $event['message'],
            $diagnostics['duration_ms'] - $event['elapsed_ms']
        );
    }
    if ($finalEvent !== null) {
        pinger_api_record_diagnostic_event(
            $pdo,
            $hubId,
            $finalEvent['event_type'],
            $finalEvent['message']
        );
    }
    $pdo->exec("DELETE FROM remote_pinger_events
        WHERE occurred_at < UTC_TIMESTAMP(3) - INTERVAL 7 DAY LIMIT 500");
}

function pinger_api_utc_timestamp(?string $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d\TH:i:s\Z');
}

function pinger_api_body(): array
{
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length < 1 || $length > 32 * 1024 * 1024) {
        pinger_api_reply(400, ['error' => 'invalid_request_size']);
    }
    $body = file_get_contents('php://input');
    if (!is_string($body)) {
        pinger_api_reply(400, ['error' => 'invalid_request']);
    }
    try {
        $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        pinger_api_reply(400, ['error' => 'invalid_json']);
    }
    if (!is_array($data)) {
        pinger_api_reply(400, ['error' => 'invalid_request']);
    }
    return $data;
}

function pinger_api_string(array $data, string $key, int $maximum, bool $required = false): ?string
{
    $value = $data[$key] ?? null;
    if ($value === null && !$required) {
        return null;
    }
    if (!is_string($value) || ($required && trim($value) === '') || strlen($value) > $maximum) {
        pinger_api_reply(400, ['error' => 'invalid_' . $key]);
    }
    return $value;
}

function pinger_api_integer(array $data, string $key, int $minimum, int $maximum, bool $nullable = true): ?int
{
    $value = $data[$key] ?? null;
    if ($value === null && $nullable) {
        return null;
    }
    if (!is_int($value) || $value < $minimum || $value > $maximum) {
        pinger_api_reply(400, ['error' => 'invalid_' . $key]);
    }
    return $value;
}

function pinger_api_observed_users(array $data): ?array
{
    $users = $data['observed_users'] ?? null;
    if ($users === null) return null;
    if (!is_array($users) || !array_is_list($users) || count($users) > 50000) {
        pinger_api_reply(400, ['error' => 'invalid_observed_users']);
    }
    $observed = [];
    foreach ($users as $user) {
        if (!is_array($user) || !is_string($user['nick'] ?? null)) {
            pinger_api_reply(400, ['error' => 'invalid_observed_users']);
        }
        $nick = $user['nick'];
        $share = $user['share_bytes'] ?? null;
        $isOperator = $user['is_operator'] ?? null;
        $clientName = $user['client_name'] ?? null;
        $clientVersion = $user['client_version'] ?? '';
        if ($nick === '' || strlen($nick) > 255 || utf8_length($nick) === null
            || preg_match('/[\x00-\x1F\x7F|]/', $nick)
            || ($share !== null && (!is_int($share) || $share < 0))
            || ($isOperator !== null && !is_bool($isOperator))
            || ($clientName !== null && (!is_string($clientName) || strlen($clientName) > 80
                || utf8_length($clientName) === null))
            || !is_string($clientVersion) || strlen($clientVersion) > 40
            || utf8_length($clientVersion) === null) {
            pinger_api_reply(400, ['error' => 'invalid_observed_users']);
        }
        $observed[$nick] = [
            'share_bytes' => $share,
            'is_operator' => $isOperator,
            'client_name' => $clientName,
            'client_version' => $clientVersion,
        ];
    }
    return $observed;
}

function pinger_api_observed_user_ips(array $data): ?array
{
    $ips = $data['observed_user_ips'] ?? null;
    if ($ips === null) return null;
    if (!is_array($ips) || !array_is_list($ips) || count($ips) > 50000) {
        pinger_api_reply(400, ['error' => 'invalid_observed_user_ips']);
    }
    $validated = [];
    foreach ($ips as $ip) {
        if (!is_string($ip) || strlen($ip) > 45
            || ($normalized = normalize_ip_address($ip)) === null) {
            pinger_api_reply(400, ['error' => 'invalid_observed_user_ips']);
        }
        $validated[] = $normalized;
    }
    return $validated;
}

function pinger_api_observed_clients(array $data): ?array
{
    $clients = $data['observed_clients'] ?? null;
    if ($clients === null) {
        return null;
    }
    if (!is_array($clients) || !array_is_list($clients) || count($clients) > 1000) {
        pinger_api_reply(400, ['error' => 'invalid_observed_clients']);
    }
    $validated = [];
    $totalUsers = 0;
    foreach ($clients as $entry) {
        if (!is_array($entry) || !is_string($entry['client'] ?? null)
            || !is_string($entry['version'] ?? null) || !is_int($entry['count'] ?? null)
            || $entry['count'] < 1 || $entry['count'] > 50000) {
            pinger_api_reply(400, ['error' => 'invalid_observed_clients']);
        }
        $identity = dc_client_identity($entry['client'], $entry['version']);
        if ($identity === null) {
            pinger_api_reply(400, ['error' => 'invalid_observed_clients']);
        }
        $totalUsers += $entry['count'];
        if ($totalUsers > 50000) {
            pinger_api_reply(400, ['error' => 'invalid_observed_clients']);
        }
        $validated[] = [
            'client' => $identity['client'],
            'version' => $identity['version'],
            'count' => $entry['count'],
        ];
    }
    return $validated;
}

function pinger_api_custom_source_data(array $data): ?array
{
    $sourceData = $data['custom_source_data'] ?? null;
    if ($sourceData === null) {
        return null;
    }
    if (!is_array($sourceData) || ($sourceData !== [] && array_is_list($sourceData)) || count($sourceData) > 64) {
        pinger_api_reply(400, ['error' => 'invalid_custom_source_data']);
    }
    $validated = [];
    $totalBytes = 0;
    foreach ($sourceData as $key => $value) {
        if (!is_string($key) || !preg_match('/^(?:hubinfo\.(?:[0-9]|[12][0-9]|3[01])|iinf\.[A-Z]{2})$/', $key)
            || !is_string($value) || $value === '' || strlen($value) > 2000
            || ($valueLength = utf8_length($value)) === null || $valueLength > 500
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            pinger_api_reply(400, ['error' => 'invalid_custom_source_data']);
        }
        $totalBytes += strlen($key) + strlen($value);
        if ($totalBytes > 16384) {
            pinger_api_reply(400, ['error' => 'custom_source_data_too_large']);
        }
        $validated[$key] = $value;
    }
    return $validated;
}

function pinger_api_advertised_endpoints(array $data): ?array
{
    $rawEndpoints = $data['advertised_endpoints'] ?? null;
    if ($rawEndpoints === null) {
        return null;
    }
    if (!is_array($rawEndpoints) || count($rawEndpoints) > 4
        || ($rawEndpoints !== [] && !array_is_list($rawEndpoints))) {
        pinger_api_reply(400, ['error' => 'invalid_advertised_endpoints']);
    }
    $endpoints = [];
    $seen = [];
    foreach ($rawEndpoints as $endpoint) {
        if (!is_array($endpoint)) {
            pinger_api_reply(400, ['error' => 'invalid_advertised_endpoint']);
        }
        $protocol = strtoupper((string) pinger_api_string($endpoint, 'protocol', 8, true));
        $host = strtolower((string) pinger_api_string($endpoint, 'host', 253, true));
        $port = pinger_api_integer($endpoint, 'port', 1, 65535, false);
        $host = trim($host, '[]');
        if (!in_array($protocol, ['NMDC', 'NMDCS', 'ADC', 'ADCS'], true)
            || !valid_host($host)) {
            pinger_api_reply(400, ['error' => 'invalid_advertised_endpoint']);
        }
        $key = $protocol . "\0" . $host . "\0" . $port;
        if (isset($seen[$key])) {
            pinger_api_reply(400, ['error' => 'duplicate_advertised_endpoint']);
        }
        $seen[$key] = true;
        $endpoints[] = ['protocol' => $protocol, 'host' => $host, 'port' => $port];
    }
    return $endpoints;
}

function pinger_api_https_url(array $data, string $key): ?string
{
    $value = pinger_api_string($data, $key, 500);
    if ($value === null) {
        return null;
    }
    $parts = parse_url($value);
    if (filter_var($value, FILTER_VALIDATE_URL) === false
        || !is_array($parts)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || preg_match('/[\x00-\x20\x7F|$]/', $value)) {
        pinger_api_reply(400, ['error' => 'invalid_' . $key]);
    }
    return $value;
}

function pinger_api_save_observed_users(PDO $pdo, array $hub, string $status, ?array $observed, ?int $onlineUsers): void
{
    save_observed_hub_users($pdo, $hub, $status, $observed, $onlineUsers);
}

function pinger_api_save_observed_user_ips(PDO $pdo, array $hub, string $status, ?array $ips): void
{
    save_observed_hub_ip_stats($pdo, $hub, $status, $ips);
}

function pinger_api_save_observed_clients(PDO $pdo, array $hub, string $status, ?array $clients): void
{
    save_observed_hub_client_stats($pdo, $hub, $status, $clients);
}

function pinger_api_client(PDO $pdo): array
{
    $authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer ([a-f0-9]{64})$/i', $authorization, $match)) {
        pinger_api_reply(401, ['error' => 'unauthorized']);
    }
    $tokenHash = hash('sha256', strtolower($match[1]));
    $statement = $pdo->prepare('SELECT id,is_enabled FROM remote_pinger_clients
        WHERE token_hash=? AND revoked_at IS NULL LIMIT 1');
    $statement->execute([$tokenHash]);
    $client = $statement->fetch();
    if (!is_array($client)) {
        pinger_api_reply(401, ['error' => 'unauthorized']);
    }
    if ((int) $client['is_enabled'] !== 1) {
        pinger_api_reply(403, ['error' => 'client_disabled']);
    }
    $clientId = (int) $client['id'];
    $ip = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $touch = $pdo->prepare('UPDATE remote_pinger_clients SET last_seen_at=UTC_TIMESTAMP(),last_ip=? WHERE id=?');
    $touch->execute([$ip, $clientId]);
    return ['id' => $clientId];
}

function pinger_api_measurement_enabled(PDO $pdo, string $settingKey): bool
{
    if (!in_array($settingKey, [
        'local_hub_measurements_enabled',
        'global_hub_measurements_enabled',
        'polish_hub_measurements_enabled',
    ], true)) {
        throw new InvalidArgumentException('Nieznane ustawienie pomiarów pingera.');
    }
    $statement = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');
    $statement->execute([$settingKey]);
    $value = $statement->fetchColumn();
    return $value === false || (string) $value !== '0';
}

function pinger_api_worker_heartbeat(PDO $pdo, int $clientId, array $request): void
{
    $workerRunning = $request['worker_running'] ?? null;
    if (!is_bool($workerRunning)) {
        pinger_api_reply(400, ['error' => 'invalid_worker_running']);
    }
    $update = $pdo->prepare('UPDATE remote_pinger_clients
        SET worker_running=?,worker_seen_at=UTC_TIMESTAMP() WHERE id=?');
    $update->execute([$workerRunning ? 1 : 0, $clientId]);
    $overview = pinger_api_overview($pdo, $clientId);
    $overview['worker_running'] = $workerRunning;
    pinger_api_reply(200, $overview);
}

function pinger_api_profile(PDO $pdo, ?int $clientId = null, ?int $hubId = null): array
{
    $settings = $pdo->query("SELECT setting_key,setting_value FROM app_settings
        WHERE setting_key IN ('pinger_nick','pinger_description','pinger_password','pinger_version','pinger_email','pinger_connection','pinger_interval','pinger_pending_interval','pinger_global_interval','pinger_reconnect_seconds','pinger_presence_seconds',
            'pinger_tag_client','pinger_tag_version','pinger_tag_mode','pinger_tag_hubs','pinger_tag_slots')")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $profile = [
        'nick' => (string) ($settings['pinger_nick'] ?? 'Hublist-Pinger'),
        'description' => (string) ($settings['pinger_description'] ?? 'Hublist pinger'),
        'password' => decrypt_secret_value((string) ($settings['pinger_password'] ?? '')),
        'version' => (string) ($settings['pinger_version'] ?? '1,0091'),
        'email' => (string) ($settings['pinger_email'] ?? ''),
        'connection' => (string) ($settings['pinger_connection'] ?? 'DSL'),
        'tag_client' => (string) ($settings['pinger_tag_client'] ?? 'HublistPinger'),
        'tag_version' => (string) ($settings['pinger_tag_version'] ?? '1.0'),
        'tag_mode' => (string) ($settings['pinger_tag_mode'] ?? 'P'),
        'tag_hubs' => (string) ($settings['pinger_tag_hubs'] ?? '1/0/0'),
        'tag_slots' => (string) ($settings['pinger_tag_slots'] ?? '1'),
        'share_bytes' => 0,
        'interval' => (int) ($settings['pinger_interval'] ?? 48),
        'global_interval_minutes' => (int) ($settings['pinger_global_interval'] ?? 180),
        'reconnect_delay_seconds' => (int) ($settings['pinger_reconnect_seconds'] ?? 90),
        'presence_seconds' => (int) ($settings['pinger_presence_seconds'] ?? 10),
    ];
    $hubNick = null;
    if ($hubId !== null) {
        $hubNickQuery = $pdo->prepare('SELECT pinger_nick FROM hubs WHERE id=?');
        $hubNickQuery->execute([$hubId]);
        $hubNickValue = $hubNickQuery->fetchColumn();
        $hubNick = $hubNickValue !== false && $hubNickValue !== null
            ? (string) $hubNickValue : null;
    }
    if ($hubNick !== null && $hubNick !== '') {
        $profile['nick'] = $hubNick;
    }
    if ($clientId !== null && $hubId !== null) {
        $override = $pdo->prepare('SELECT pinger_nick,pinger_description,pinger_password,pinger_version,pinger_email,pinger_connection,
            pinger_tag_client,pinger_tag_version,pinger_tag_mode,pinger_tag_hubs,pinger_tag_slots,pinger_share_bytes
            FROM remote_pinger_hubs WHERE hub_id=? AND client_id=?');
        $override->execute([$hubId, $clientId]);
        $stored = $override->fetch();
        if (is_array($stored)) {
            $keys = [
                'pinger_nick' => 'nick', 'pinger_description' => 'description', 'pinger_password' => 'password',
                'pinger_version' => 'version',
                'pinger_email' => 'email', 'pinger_connection' => 'connection',
                'pinger_tag_client' => 'tag_client', 'pinger_tag_version' => 'tag_version',
                'pinger_tag_mode' => 'tag_mode', 'pinger_tag_hubs' => 'tag_hubs', 'pinger_tag_slots' => 'tag_slots',
                'pinger_share_bytes' => 'share_bytes',
            ];
            foreach ($keys as $storedKey => $profileKey) {
                if ($stored[$storedKey] !== null && $stored[$storedKey] !== '') {
                    $profile[$profileKey] = $storedKey === 'pinger_password'
                        ? decrypt_secret_value((string) $stored[$storedKey]) : (string) $stored[$storedKey];
                }
            }
        }
    }
    $nick = sanitize_nmdc_nick($profile['nick']);
    return [
        'nick' => is_string($nick) && strlen($nick) >= 3 ? $nick : 'Hublist-Pinger',
        'description' => sanitize_nmdc_profile_field($profile['description']),
        'password' => $profile['password'],
        'version' => sanitize_nmdc_profile_field($profile['version']) ?: '1,0091',
        'email' => sanitize_nmdc_profile_field($profile['email']),
        'connection' => sanitize_nmdc_profile_field($profile['connection']),
        'nmdc_tag' => nmdc_client_tag([
            'pinger_tag_client' => $profile['tag_client'],
            'pinger_tag_version' => $profile['tag_version'],
            'pinger_tag_mode' => $profile['tag_mode'],
            'pinger_tag_hubs' => $profile['tag_hubs'],
            'pinger_tag_slots' => $profile['tag_slots'],
        ]),
        'tag_client' => $profile['tag_client'],
        'tag_version' => $profile['tag_version'],
        'tag_mode' => $profile['tag_mode'],
        'tag_hubs' => $profile['tag_hubs'],
        'tag_slots' => $profile['tag_slots'],
        'share_bytes' => (int) $profile['share_bytes'],
        'interval' => $profile['interval'],
        'global_interval_minutes' => $profile['global_interval_minutes'],
        'reconnect_delay_seconds' => $profile['reconnect_delay_seconds'],
        'presence_seconds' => $profile['presence_seconds'],
    ];
}

function pinger_api_claim(PDO $pdo, int $clientId, ?int $requestedHubId = null): ?array
{
    if (!windows_pinger_enabled($pdo)
        || !pinger_api_measurement_enabled($pdo, 'local_hub_measurements_enabled')) {
        return null;
    }

    $interval = filter_var(
        $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_interval'")->fetchColumn() ?: '48',
        FILTER_VALIDATE_INT
    );
    if ($interval === false || $interval < 5 || $interval > 10080) {
        $interval = 48;
    }
    $pendingInterval = filter_var(
        $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_pending_interval'")->fetchColumn() ?: '1440',
        FILTER_VALIDATE_INT
    );
    if ($pendingInterval === false || $pendingInterval < 60 || $pendingInterval > 10080) {
        $pendingInterval = 1440;
    }
    $reconnectDelay = (int) ($pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_reconnect_seconds'")->fetchColumn() ?: 90);
    if ($reconnectDelay < 10 || $reconnectDelay > 600) {
        $reconnectDelay = 90;
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM remote_pinger_leases WHERE lease_until < UTC_TIMESTAMP() LIMIT 100');
        $targetCondition = $requestedHubId === null
            ? "(h.last_ping_at IS NULL OR
                (h.status='pending' AND h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $pendingInterval MINUTE) OR
                (h.status='approved' AND h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $interval MINUTE))"
            : 'h.id=?';
        $cooldownCondition = $requestedHubId === null
            ? "AND (h.last_ping_at IS NULL OR h.last_ping_at < UTC_TIMESTAMP() - INTERVAL $reconnectDelay SECOND)
               AND NOT EXISTS (SELECT 1 FROM global_hubs other WHERE LOWER(TRIM(other.host))=LOWER(TRIM(h.host))
                   AND other.last_ping_at >= UTC_TIMESTAMP() - INTERVAL $reconnectDelay SECOND)
               AND NOT EXISTS (SELECT 1 FROM hubs recent
                   WHERE recent.id<>h.id AND recent.status IN ('approved','pending')
                     AND recent.last_ping_at >= UTC_TIMESTAMP() - INTERVAL $reconnectDelay SECOND
                     AND (LOWER(TRIM(recent.host))=LOWER(TRIM(h.host))
                       OR (h.country_ip IS NOT NULL AND recent.country_ip=h.country_ip)))"
            : '';
        $exclusionCondition = $requestedHubId === null
            ? 'NOT EXISTS (
                   SELECT 1 FROM remote_pinger_exclusions exclusion
                   WHERE exclusion.hub_id=h.id AND exclusion.client_id=?
               )'
            : '1=1';
        $scheduledQuery = $pdo->prepare(
            "SELECT h.* FROM hubs h
             LEFT JOIN remote_pinger_leases l ON l.hub_id=h.id
             WHERE h.status IN ('approved','pending') AND l.hub_id IS NULL
               AND NOT EXISTS (
                   SELECT 1
                   FROM remote_pinger_leases active_lease
                   JOIN hubs active_hub ON active_hub.id=active_lease.hub_id
                   WHERE active_lease.lease_until>=UTC_TIMESTAMP()
                     AND active_hub.id<>h.id
                     AND LOWER(TRIM(TRAILING '.' FROM TRIM(active_hub.host)))
                         =LOWER(TRIM(TRAILING '.' FROM TRIM(h.host)))
                     AND active_hub.port=h.port
               )
               AND (h.local_only=0 OR EXISTS (SELECT 1 FROM remote_pinger_hubs owner
                   WHERE owner.hub_id=h.id AND owner.client_id=? AND owner.is_owned=1))
               AND $exclusionCondition
               $cooldownCondition
               AND $targetCondition
             ORDER BY h.last_ping_at IS NULL DESC,h.last_ping_at ASC LIMIT 1 FOR UPDATE"
        );
        $parameters = [$clientId];
        if ($requestedHubId === null) {
            $parameters[] = $clientId;
        }
        if ($requestedHubId !== null) {
            $parameters[] = $requestedHubId;
        }
        $scheduledQuery->execute($parameters);
        $hub = $scheduledQuery->fetch();
        if (!$hub) {
            $pdo->commit();
            return null;
        }
        $lease = $pdo->prepare(
            'INSERT INTO remote_pinger_leases (hub_id,client_id,lease_until)
             VALUES (?,?,UTC_TIMESTAMP()+INTERVAL 30 MINUTE)'
        );
        $ownerQuery = $pdo->prepare(
            'SELECT 1 FROM remote_pinger_hubs WHERE hub_id=? AND client_id=? AND is_owned=1 LIMIT 1'
        );
        $ownerQuery->execute([(int) $hub['id'], $clientId]);
        $ownedByClient = $ownerQuery->fetchColumn() !== false;
        $lease->execute([(int) $hub['id'], $clientId]);
        pinger_api_record_diagnostic_event(
            $pdo,
            (int) $hub['id'],
            'claimed',
            'Serwer przydzielił ten hub do pomiaru przez aplikację Windows.'
        );
        $endpointQuery = $pdo->prepare('SELECT protocol,host,port FROM hub_endpoints
            WHERE hub_id=? ORDER BY sort_order,id');
        $endpointQuery->execute([(int) $hub['id']]);
        $probeEndpoints = $endpointQuery->fetchAll();
        $pdo->commit();
        return [
            'id' => (int) $hub['id'],
            'name' => (string) $hub['name'],
            'protocol' => (string) $hub['protocol'],
            'host' => (string) $hub['host'],
            'port' => (int) $hub['port'],
            'connect_ms' => $hub['connect_ms'] !== null ? (int) $hub['connect_ms'] : null,
            'local_only' => (bool) $hub['local_only'],
            'owned_by_client' => $ownedByClient,
            'tls_trusted_fingerprint' => $hub['tls_trusted_fingerprint'] ?? null,
            'hub_extra_port' => $hub['hub_extra_port'] === null ? null : (int) $hub['hub_extra_port'],
            'hub_encoding' => $hub['hub_encoding'] ?? null,
            'protocol_probe_enabled' => (bool) ($hub['protocol_probe_enabled'] ?? false),
            'probe_endpoints' => array_map(static fn(array $endpoint): array => [
                'protocol' => (string) $endpoint['protocol'],
                'host' => (string) $endpoint['host'],
                'port' => (int) $endpoint['port'],
            ], $probeEndpoints),
            'moderation_status' => (string) $hub['status'],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function pinger_api_overview(PDO $pdo, int $clientId): array
{
    $interval = filter_var(
        $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_interval'")->fetchColumn() ?: '48',
        FILTER_VALIDATE_INT
    );
    if ($interval === false || $interval < 5 || $interval > 10080) {
        $interval = 48;
    }
    $pendingInterval = filter_var(
        $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_pending_interval'")->fetchColumn() ?: '1440',
        FILTER_VALIDATE_INT
    );
    if ($pendingInterval === false || $pendingInterval < 60 || $pendingInterval > 10080) {
        $pendingInterval = 1440;
    }
    $endpointAvailable = "NOT EXISTS (
        SELECT 1
        FROM remote_pinger_leases active_lease
        JOIN hubs active_hub ON active_hub.id=active_lease.hub_id
        WHERE active_lease.lease_until>=UTC_TIMESTAMP()
          AND active_hub.id<>h.id
          AND LOWER(TRIM(TRAILING '.' FROM TRIM(active_hub.host)))
              =LOWER(TRIM(TRAILING '.' FROM TRIM(h.host)))
          AND active_hub.port=h.port
    )";

    $excludedForClient = (int) $clientId;
    $countsQuery = $pdo->prepare(
        "SELECT SUM(h.status='approved') AS approved_count,
            SUM(h.status='pending') AS pending_count,
            SUM(h.status='pending'
                AND (h.last_ping_at IS NULL OR h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $pendingInterval MINUTE)
                AND NOT EXISTS (SELECT 1 FROM remote_pinger_leases l WHERE l.hub_id=h.id)
                AND NOT EXISTS (SELECT 1 FROM remote_pinger_exclusions x WHERE x.hub_id=h.id AND x.client_id=$excludedForClient)
                AND $endpointAvailable) AS pending_due_count,
            SUM(((h.status='approved' AND
                    (h.last_ping_at IS NULL OR h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $interval MINUTE))
                OR (h.status='pending' AND
                    (h.last_ping_at IS NULL OR h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $pendingInterval MINUTE)))
                AND NOT EXISTS (SELECT 1 FROM remote_pinger_leases l WHERE l.hub_id=h.id)
                AND NOT EXISTS (SELECT 1 FROM remote_pinger_exclusions x WHERE x.hub_id=h.id AND x.client_id=$excludedForClient)
                AND $endpointAvailable) AS due_count
         FROM hubs h
         LEFT JOIN remote_pinger_hubs rph ON rph.hub_id=h.id AND rph.client_id=?
                 WHERE h.status IN ('approved','pending')
                     AND (h.local_only=0 OR rph.is_owned=1)"
    );
    $countsQuery->execute([$clientId]);
    $counts = $countsQuery->fetch();
    $hubQuery = $pdo->prepare(
        "SELECT h.id,h.name,h.protocol,h.host,h.port,h.local_only,h.country,h.description,h.software,h.website,h.icon_url,h.status,
            h.pinger_status,h.pinger_error,h.ping_ms,h.connect_ms,h.online_users,h.shared_bytes,h.hub_topic,h.last_ping_at,
            h.hub_server_description,h.hub_max_users,
            h.hub_min_share,h.hub_min_slots,h.hub_max_hubs,h.hub_server_version,h.hub_owner,h.hub_category,
            h.hub_encoding,h.hub_advertised_host,h.protocol_probe_enabled,h.tls_trusted_fingerprint,
            COALESCE(NULLIF(rph.pinger_nick,''),NULLIF(h.pinger_nick,'')) AS pinger_nick,
            rph.pinger_description,rph.pinger_password,rph.pinger_version,rph.pinger_email,rph.pinger_connection,
            rph.pinger_tag_client,rph.pinger_tag_version,rph.pinger_tag_mode,rph.pinger_tag_hubs,rph.pinger_tag_slots,
            rph.pinger_show_stats_link,rph.pinger_share_bytes,
            IF(rph.is_owned=1,1,0) AS manageable
         FROM hubs h
         LEFT JOIN remote_pinger_hubs rph ON rph.hub_id=h.id AND rph.client_id=?
         WHERE h.status IN ('approved','pending')
             AND (h.local_only=0 OR rph.is_owned=1)
         ORDER BY h.last_ping_at IS NULL DESC,h.last_ping_at ASC,h.id ASC LIMIT 500"
    );
    $hubQuery->execute([$clientId]);
    $hubs = $hubQuery->fetchAll();
    $defaultProfile = pinger_api_profile($pdo);

    return [
        'approved_count' => (int) ($counts['approved_count'] ?? 0),
        'pending_count' => (int) ($counts['pending_count'] ?? 0),
        'pending_due_count' => (int) ($counts['pending_due_count'] ?? 0),
        'due_count' => (int) ($counts['due_count'] ?? 0),
        'windows_pinger_enabled' => windows_pinger_enabled($pdo),
        'display_limit' => 500,
        'hubs' => array_map(static function (array $hub): array {
            return [
                'id' => (int) $hub['id'],
                'name' => (string) $hub['name'],
                'protocol' => (string) $hub['protocol'],
                'host' => (string) $hub['host'],
                'port' => (int) $hub['port'],
                'local_only' => (bool) $hub['local_only'],
                'country' => $hub['country'],
                'description' => $hub['description'],
                'software' => $hub['software'],
                'website' => $hub['website'],
                'icon_url' => $hub['icon_url'],
                'moderation_status' => (string) $hub['status'],
                'manageable' => (bool) $hub['manageable'],
                'pinger_nick' => $hub['pinger_nick'],
                'pinger_description' => $hub['pinger_description'],
                'pinger_password' => $hub['pinger_password'] !== null
                    ? decrypt_secret_value((string) $hub['pinger_password']) : null,
                'pinger_version' => $hub['pinger_version'],
                'pinger_email' => $hub['pinger_email'],
                'pinger_connection' => $hub['pinger_connection'],
                'pinger_tag_client' => $hub['pinger_tag_client'],
                'pinger_tag_version' => $hub['pinger_tag_version'],
                'pinger_tag_mode' => $hub['pinger_tag_mode'],
                'pinger_tag_hubs' => $hub['pinger_tag_hubs'],
                'pinger_tag_slots' => $hub['pinger_tag_slots'],
                'pinger_show_stats_link' => $hub['pinger_show_stats_link'] !== null
                    ? (string) $hub['pinger_show_stats_link'] : null,
                'pinger_share_bytes' => $hub['pinger_share_bytes'],
                'status' => $hub['pinger_status'] !== null ? (string) $hub['pinger_status'] : 'not_checked',
                'error' => $hub['pinger_error'],
                'ping_ms' => $hub['ping_ms'] !== null ? (int) $hub['ping_ms'] : null,
                'online_users' => $hub['online_users'] !== null ? (int) $hub['online_users'] : null,
                'shared_bytes' => $hub['shared_bytes'] !== null ? (int) $hub['shared_bytes'] : null,
                'hub_topic' => $hub['hub_topic'],
                'hub_server_description' => $hub['hub_server_description'],
                'hub_max_users' => $hub['hub_max_users'] !== null ? (int) $hub['hub_max_users'] : null,
                'hub_min_share' => $hub['hub_min_share'] !== null ? (int) $hub['hub_min_share'] : null,
                'hub_min_slots' => $hub['hub_min_slots'] !== null ? (int) $hub['hub_min_slots'] : null,
                'hub_max_hubs' => $hub['hub_max_hubs'],
                'hub_server_version' => $hub['hub_server_version'],
                'hub_owner' => $hub['hub_owner'],
                'hub_category' => $hub['hub_category'],
                'hub_encoding' => $hub['hub_encoding'],
                'hub_advertised_host' => $hub['hub_advertised_host'],
                'protocol_probe_enabled' => (bool) $hub['protocol_probe_enabled'],
                'tls_trusted_fingerprint' => $hub['tls_trusted_fingerprint'],
                'last_ping_at' => pinger_api_utc_timestamp($hub['last_ping_at']),
            ];
        }, $hubs),
        'default_profile' => $defaultProfile,
    ];
}

function pinger_api_pending_checks(PDO $pdo, int $clientId): array
{
    $interval = filter_var(
        $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_interval'")->fetchColumn() ?: '48',
        FILTER_VALIDATE_INT
    );
    if ($interval === false || $interval < 5 || $interval > 10080) {
        $interval = 48;
    }
    $pendingInterval = filter_var(
        $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_pending_interval'")->fetchColumn() ?: '1440',
        FILTER_VALIDATE_INT
    );
    if ($pendingInterval === false || $pendingInterval < 60 || $pendingInterval > 10080) {
        $pendingInterval = 1440;
    }
    $visibleHubCondition = "(h.local_only=0 OR owner.is_owned=1)";
    $queueQuery = $pdo->prepare(
        "SELECT h.id,h.name,h.protocol,h.host,h.port,h.status,h.pinger_status,h.pinger_error,h.last_ping_at,
            lease.lease_until
         FROM hubs h
         LEFT JOIN remote_pinger_hubs owner ON owner.hub_id=h.id AND owner.client_id=?
         LEFT JOIN remote_pinger_leases lease ON lease.hub_id=h.id AND lease.lease_until>=UTC_TIMESTAMP()
         WHERE h.status IN ('approved','pending') AND $visibleHubCondition
           AND NOT EXISTS (SELECT 1 FROM remote_pinger_exclusions x
               WHERE x.hub_id=h.id AND x.client_id=?)
           AND ((h.status='approved' AND
                    (h.last_ping_at IS NULL OR h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $interval MINUTE))
                OR (h.status='pending' AND
                    (h.last_ping_at IS NULL OR h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $pendingInterval MINUTE)))
         ORDER BY lease.lease_until IS NOT NULL DESC,h.last_ping_at IS NULL DESC,h.last_ping_at ASC,h.id ASC
         LIMIT 500"
    );
    $queueQuery->execute([$clientId, $clientId]);
    $excludedQuery = $pdo->prepare(
        'SELECT h.id,h.name,h.protocol,h.host,h.port,x.excluded_at
         FROM remote_pinger_exclusions x
         JOIN hubs h ON h.id=x.hub_id
         WHERE x.client_id=? AND h.status IN (\'approved\',\'pending\')
         ORDER BY x.excluded_at DESC,h.id DESC LIMIT 500'
    );
    $excludedQuery->execute([$clientId]);
    $mapHub = static function (array $hub, bool $excluded): array {
        $mapped = [
            'id' => (int) $hub['id'],
            'name' => (string) $hub['name'],
            'protocol' => (string) $hub['protocol'],
            'host' => (string) $hub['host'],
            'port' => (int) $hub['port'],
        ];
        if ($excluded) {
            $mapped['excluded_at'] = pinger_api_utc_timestamp((string) $hub['excluded_at']);
        } else {
            $mapped['moderation_status'] = (string) $hub['status'];
            $mapped['status'] = $hub['pinger_status'] !== null
                ? (string) $hub['pinger_status'] : 'not_checked';
            $mapped['error'] = $hub['pinger_error'] !== null ? (string) $hub['pinger_error'] : '';
            $mapped['last_ping_at'] = pinger_api_utc_timestamp($hub['last_ping_at']);
            $mapped['lease_until'] = pinger_api_utc_timestamp($hub['lease_until']);
        }
        return $mapped;
    };
    $queue = array_map(static function (array $hub) use ($mapHub): array {
        return $mapHub($hub, false);
    }, $queueQuery->fetchAll());
    $excluded = array_map(static function (array $hub) use ($mapHub): array {
        return $mapHub($hub, true);
    }, $excludedQuery->fetchAll());
    return ['queue' => $queue, 'excluded' => $excluded];
}

function pinger_api_create_hub(PDO $pdo, int $clientId, array $data): int
{
    $protocol = strtoupper(trim((string) pinger_api_string($data, 'protocol', 10, true)));
    $name = pinger_api_string($data, 'name', 150);
    $host = pinger_api_string($data, 'host', 253, true);
    $localOnly = valid_local_hub_ip($host);
    if ($localOnly && ($name === null || trim($name) === '')) {
        $name = 'Hub lokalny';
    }
    $port = pinger_api_integer($data, 'port', 1, 65535);
    $country = pinger_api_string($data, 'country', 2);
    $description = pinger_api_string($data, 'description', 5000);
    $software = pinger_api_string($data, 'software', 120);
    $website = pinger_api_string($data, 'website', 500);
    $iconUrl = pinger_api_string($data, 'icon_url', 500);
    $profile = pinger_api_hub_profile_input($data);

    try {
        $hub = normalize_hub_input([
            'name' => $name,
            'protocol' => $protocol,
            'host' => $host,
            'port' => $port !== null ? (string) $port : '',
            'country' => $country,
            'description' => $description,
            'software' => $software,
            'website' => $website,
            'icon_url' => $iconUrl,
        ], $localOnly);
    } catch (InvalidArgumentException $exception) {
        pinger_api_reply(400, ['error' => 'invalid_hub', 'message' => $exception->getMessage()]);
    }

    $countrySource = $hub['country'] === null ? null : 'manual';
    $countryIp = null;
    if ($hub['country'] === null && !$localOnly) {
        try {
            $location = hub_country_from_host($hub['host']);
            $hub['country'] = $location['country'];
            $countryIp = $location['ip'];
            $countrySource = 'ip';
        } catch (Throwable $exception) {
            error_log('Hublist country lookup failed: ' . $exception->getMessage());
            $countrySource = null;
        }
    }

    $pdo->beginTransaction();
    try {
        $duplicate = $pdo->prepare("SELECT id FROM hubs
            WHERE host=? AND port=? AND protocol=? AND status<>'rejected' LIMIT 1 FOR UPDATE");
        $duplicate->execute([$hub['host'], $hub['port'], $hub['protocol']]);
        if ($duplicate->fetchColumn()) {
            $pdo->rollBack();
            pinger_api_reply(409, ['error' => 'duplicate_hub', 'message' => 'Ten adres jest już zgłoszony lub znajduje się na liście.']);
        }
        $submissionSource = ($data['submission_source'] ?? null) === 'reg' ? 'reg' : 'pinger';
        $insert = $pdo->prepare(
            'INSERT INTO hubs (name,protocol,host,port,local_only,country,country_source,country_ip,description,software,website,icon_url,submission_source,status)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,\'pending\')'
        );
        $insert->execute([
            $hub['name'], $hub['protocol'], $hub['host'], $hub['port'], $localOnly ? 1 : 0,
            $hub['country'], $countrySource, $countryIp, $hub['description'], $hub['software'],
            $hub['website'], $hub['icon_url'], $submissionSource,
        ]);
        $hubId = (int) $pdo->lastInsertId();
        $ownership = $pdo->prepare('INSERT INTO remote_pinger_hubs (
            hub_id,client_id,pinger_nick,pinger_description,pinger_password,pinger_version,pinger_email,pinger_connection,
            pinger_tag_client,pinger_tag_version,pinger_tag_mode,pinger_tag_hubs,pinger_tag_slots,pinger_show_stats_link,pinger_share_bytes
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $storedProfile = $profile;
        $storedProfile['pinger_password'] = $profile['pinger_password'] !== null
            ? encrypt_secret_value($profile['pinger_password']) : null;
        $ownership->execute(array_merge([$hubId, $clientId], array_values($storedProfile)));
        $pdo->commit();
        return $hubId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function pinger_api_hub_profile_input(array $data): array
{
    $profile = [
        'pinger_nick' => pinger_api_string($data, 'pinger_nick', 32),
        'pinger_description' => pinger_api_string($data, 'pinger_description', 80),
        'pinger_password' => pinger_api_string($data, 'pinger_password', 128),
        'pinger_version' => pinger_api_string($data, 'pinger_version', 40),
        'pinger_email' => pinger_api_string($data, 'pinger_email', 254),
        'pinger_connection' => pinger_api_string($data, 'pinger_connection', 32),
        'pinger_tag_client' => pinger_api_string($data, 'pinger_tag_client', 32),
        'pinger_tag_version' => pinger_api_string($data, 'pinger_tag_version', 24),
        'pinger_tag_mode' => pinger_api_string($data, 'pinger_tag_mode', 1),
        'pinger_tag_hubs' => pinger_api_string($data, 'pinger_tag_hubs', 11),
        'pinger_tag_slots' => pinger_api_string($data, 'pinger_tag_slots', 2),
        'pinger_show_stats_link' => pinger_api_string($data, 'pinger_show_stats_link', 1),
        'pinger_share_bytes' => pinger_api_string($data, 'pinger_share_bytes', 16),
    ];
    foreach ($profile as &$value) {
        if ($value === '') {
            $value = null;
        }
    }
    unset($value);
    if ($profile['pinger_share_bytes'] !== null
        && (!preg_match('/^\d{1,16}$/', $profile['pinger_share_bytes'])
            || (int) $profile['pinger_share_bytes'] > 1073741824000000)) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_share_bytes']);
    }
    if ($profile['pinger_show_stats_link'] !== null
        && !in_array($profile['pinger_show_stats_link'], ['0', '1'], true)) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_show_stats_link']);
    }
    if ($profile['pinger_nick'] !== null && !valid_nmdc_nick($profile['pinger_nick'])) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_nick']);
    }
    if ($profile['pinger_tag_client'] !== null
        && !preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $profile['pinger_tag_client'])) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_tag_client']);
    }
    if ($profile['pinger_description'] !== null
        && (utf8_length($profile['pinger_description']) === null
            || preg_match('/[\x00-\x1F\x7F|$]/', $profile['pinger_description']))) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_description']);
    }
    if ($profile['pinger_password'] !== null
        && preg_match('/[\x00-\x1F\x7F|]/', $profile['pinger_password'])) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_password']);
    }
    if ($profile['pinger_version'] !== null
        && !preg_match('/^[A-Za-z0-9 ,._+()\-]{1,40}$/', $profile['pinger_version'])) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_version']);
    }
    if ($profile['pinger_email'] !== null && $profile['pinger_email'] !== ''
        && filter_var($profile['pinger_email'], FILTER_VALIDATE_EMAIL) === false) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_email']);
    }
    if ($profile['pinger_connection'] !== null
        && !preg_match('/^[A-Za-z0-9 ._+\/()-]{0,32}$/', $profile['pinger_connection'])) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_connection']);
    }
    if ($profile['pinger_tag_version'] !== null
        && !preg_match('/^[A-Za-z0-9._+-]{1,24}$/', $profile['pinger_tag_version'])) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_tag_version']);
    }
    if ($profile['pinger_tag_mode'] !== null && !in_array($profile['pinger_tag_mode'], ['A', 'P', '5'], true)) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_tag_mode']);
    }
    if ($profile['pinger_tag_hubs'] !== null
        && !preg_match('/^\d{1,3}\/\d{1,3}\/\d{1,3}$/', $profile['pinger_tag_hubs'])) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_tag_hubs']);
    }
    if ($profile['pinger_tag_slots'] !== null && !preg_match('/^\d{1,2}$/', $profile['pinger_tag_slots'])) {
        pinger_api_reply(400, ['error' => 'invalid_pinger_tag_slots']);
    }
    if (array_filter($profile, static fn(?string $value): bool => $value !== null) !== []) {
        try {
            nmdc_client_tag([
                'pinger_tag_client' => $profile['pinger_tag_client'] ?? 'HublistPinger',
                'pinger_tag_version' => $profile['pinger_tag_version'] ?? '1.0',
                'pinger_tag_mode' => $profile['pinger_tag_mode'] ?? 'P',
                'pinger_tag_hubs' => $profile['pinger_tag_hubs'] ?? '1/0/0',
                'pinger_tag_slots' => $profile['pinger_tag_slots'] ?? '1',
            ]);
        } catch (RuntimeException $exception) {
            pinger_api_reply(400, ['error' => 'invalid_pinger_tag']);
        }
    }
    return $profile;
}

function pinger_api_update_hub(PDO $pdo, int $clientId, array $data): void
{
    $hubId = pinger_api_integer($data, 'hub_id', 1, PHP_INT_MAX, false);
    $profile = pinger_api_hub_profile_input($data);
    $host = pinger_api_string($data, 'host', 253, true);
    $localOnly = valid_local_hub_ip($host);
    try {
        $hub = normalize_hub_input([
            'name' => pinger_api_string($data, 'name', 150, true),
            'protocol' => pinger_api_string($data, 'protocol', 10, true),
            'host' => $host,
            'port' => (string) pinger_api_integer($data, 'port', 1, 65535, false),
            'country' => pinger_api_string($data, 'country', 2),
            'description' => pinger_api_string($data, 'description', 5000),
            'software' => pinger_api_string($data, 'software', 120),
            'website' => pinger_api_string($data, 'website', 500),
            'icon_url' => pinger_api_string($data, 'icon_url', 500),
        ], $localOnly);
    } catch (InvalidArgumentException $exception) {
        pinger_api_reply(400, ['error' => 'invalid_hub', 'message' => $exception->getMessage()]);
    }

    $pdo->beginTransaction();
    try {
        $ownership = $pdo->prepare('SELECT h.protocol,h.host,h.port FROM remote_pinger_hubs rph
            JOIN hubs h ON h.id=rph.hub_id
            WHERE rph.hub_id=? AND rph.client_id=? AND rph.is_owned=1 FOR UPDATE');
        $ownership->execute([$hubId, $clientId]);
        $existing = $ownership->fetch();
        if (!$existing) {
            $pdo->rollBack();
            pinger_api_reply(404, ['error' => 'hub_not_owned', 'message' => 'Nie znaleziono huba w prywatnej liście tego klienta.']);
        }
        $duplicate = $pdo->prepare("SELECT id FROM hubs
            WHERE host=? AND port=? AND protocol=? AND status<>'rejected' AND id<>? LIMIT 1");
        $duplicate->execute([$hub['host'], $hub['port'], $hub['protocol'], $hubId]);
        if ($duplicate->fetchColumn()) {
            $pdo->rollBack();
            pinger_api_reply(409, ['error' => 'duplicate_hub', 'message' => 'Ten adres znajduje się już w katalogu.']);
        }
        $endpointChanged = $existing['protocol'] !== $hub['protocol']
            || $existing['host'] !== $hub['host'] || (int) $existing['port'] !== $hub['port'];
        $resetPing = $endpointChanged
            ? ',pinger_status=NULL,pinger_error=NULL,ping_ms=NULL,last_ping_at=NULL,tls_cert_valid=NULL,
                tls_cert_expires=NULL,tls_cert_issuer=NULL,tls_fingerprint=NULL,hub_name=NULL,hub_topic=NULL,
                online_users=NULL,shared_bytes=NULL,operators_online=NULL,hub_server_description=NULL,hub_max_users=NULL,
                hub_min_share=NULL,hub_min_slots=NULL,hub_max_hubs=NULL,hub_server_version=NULL,
                hub_owner=NULL,hub_category=NULL,hub_encoding=NULL,hub_advertised_host=NULL,
                country=IF(country_source="ip",NULL,country),country_ip=IF(country_source="ip",NULL,country_ip)'
            : '';
        $updateHub = $pdo->prepare('UPDATE hubs SET name=?,protocol=?,host=?,port=?,local_only=?,
            country=IF(? IS NULL,country,?),country_source=IF(? IS NULL,country_source,"manual"),
            country_ip=IF(? IS NULL,country_ip,NULL),description=?,software=?,website=?,icon_url=?'
            . $resetPing . ' WHERE id=?');
        $updateHub->execute([
            $hub['name'], $hub['protocol'], $hub['host'], $hub['port'], $localOnly ? 1 : 0,
            $hub['country'], $hub['country'], $hub['country'], $hub['country'],
            $hub['description'], $hub['software'], $hub['website'], $hub['icon_url'], $hubId,
        ]);
        $updateProfile = $pdo->prepare('UPDATE remote_pinger_hubs SET pinger_nick=?,pinger_description=?,pinger_password=?,
            pinger_version=?,pinger_email=?,pinger_connection=?,pinger_tag_client=?,pinger_tag_version=?,
            pinger_tag_mode=?,pinger_tag_hubs=?,pinger_tag_slots=?,pinger_show_stats_link=?,pinger_share_bytes=? WHERE hub_id=? AND client_id=?');
        $storedProfile = $profile;
        $storedProfile['pinger_password'] = $profile['pinger_password'] !== null
            ? encrypt_secret_value($profile['pinger_password']) : null;
        $updateProfile->execute(array_merge(array_values($storedProfile), [$hubId, $clientId]));
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function pinger_api_delete_hub(PDO $pdo, int $clientId, array $data): void
{
    $hubId = pinger_api_integer($data, 'hub_id', 1, PHP_INT_MAX, false);
    $pdo->beginTransaction();
    try {
        $ownership = $pdo->prepare('SELECT hub_id FROM remote_pinger_hubs
            WHERE hub_id=? AND client_id=? AND is_owned=1 FOR UPDATE');
        $ownership->execute([$hubId, $clientId]);
        if (!$ownership->fetchColumn()) {
            $pdo->rollBack();
            pinger_api_reply(404, ['error' => 'hub_not_owned', 'message' => 'Nie znaleziono huba dodanego z tej aplikacji.']);
        }
        delete_hub_ping_review_events($pdo, $hubId);
        $delete = $pdo->prepare('DELETE FROM hubs WHERE id=?');
        $delete->execute([$hubId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function pinger_api_endpoint_checks(array $data): array
{
    $checks = $data['endpoint_checks'] ?? [];
    if (!is_array($checks) || count($checks) > 20) {
        pinger_api_reply(400, ['error' => 'invalid_endpoint_checks']);
    }
    $normalized = [];
    $seen = [];
    foreach ($checks as $check) {
        if (!is_array($check)) {
            pinger_api_reply(400, ['error' => 'invalid_endpoint_check']);
        }
        $protocol = strtoupper((string) pinger_api_string($check, 'protocol', 8, true));
        $host = strtolower((string) pinger_api_string($check, 'host', 253, true));
        $port = pinger_api_integer($check, 'port', 1, 65535, false);
        $status = (string) pinger_api_string($check, 'status', 32, true);
        $error = pinger_api_string($check, 'error', 255);
        $pingMs = pinger_api_integer($check, 'ping_ms', 0, 900000);
        $tlsProtocol = pinger_api_string($check, 'tls_protocol', 32);
        $tlsValid = pinger_api_integer($check, 'tls_cert_valid', 0, 1);
        $tlsExpires = pinger_api_string($check, 'tls_cert_expires', 19);
        $tlsIssuer = pinger_api_string($check, 'tls_cert_issuer', 255);
        $tlsFingerprint = pinger_api_string($check, 'tls_fingerprint', 64);
        if (!in_array($protocol, ['DCHUB', 'NMDC', 'NMDCS', 'ADC', 'ADCS'], true)
            || !valid_host($host) || !in_array($status, [
                'online', 'offline', 'tls_error', 'auth_required', 'rejected',
                'redirected', 'dns_error', 'invalid_address', 'protocol_error',
            ], true)
            || ($tlsProtocol !== null && !in_array($tlsProtocol,
                ['TLS 1.0', 'TLS 1.1', 'TLS 1.2', 'TLS 1.3', 'SSL 3.0', 'Unknown'], true))
            || ($tlsExpires !== null && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $tlsExpires))
            || ($tlsFingerprint !== null && !preg_match('/^[a-f0-9]{64}$/i', $tlsFingerprint))) {
            pinger_api_reply(400, ['error' => 'invalid_endpoint_check']);
        }
        $key = $protocol . "\0" . $host . "\0" . $port;
        if (isset($seen[$key])) {
            pinger_api_reply(400, ['error' => 'duplicate_endpoint_check']);
        }
        $seen[$key] = true;
        $normalized[] = [
            'protocol' => $protocol, 'host' => $host, 'port' => $port, 'status' => $status,
            'error' => $error, 'ping_ms' => $pingMs, 'tls_protocol' => $tlsProtocol,
            'tls_cert_valid' => $tlsValid, 'tls_cert_expires' => $tlsExpires,
            'tls_cert_issuer' => $tlsIssuer, 'tls_fingerprint' => $tlsFingerprint,
        ];
    }
    return $normalized;
}

function pinger_api_save_endpoint_checks(
    PDO $pdo, int $hubId, array $hub, array $checks, ?int $advertisedExtraPort,
    ?array $advertisedEndpoints
): void
{
    if ($checks === []) {
        return;
    }
    $allowed = [];
    foreach (standard_protocol_probe_endpoints($hub) as $endpoint) {
        $allowed[$endpoint['protocol'] . "\0" . $endpoint['host'] . "\0" . $endpoint['port']] = true;
    }
    foreach (array_unique(array_filter([
        (int) ($hub['port'] ?? 0),
        (int) ($hub['hub_extra_port'] ?? 0),
        (int) ($advertisedExtraPort ?? 0),
    ], static fn(int $port): bool => $port >= 1 && $port <= 65535)) as $port) {
        foreach (protocol_probe_endpoints_for_port((string) $hub['host'], $port) as $endpoint) {
            $allowed[$endpoint['protocol'] . "\0" . $endpoint['host'] . "\0" . $endpoint['port']] = true;
        }
    }
    if ($advertisedExtraPort !== null && $advertisedExtraPort !== (int) $hub['port']) {
        $allowed['NMDC' . "\0" . strtolower((string) $hub['host']) . "\0" . $advertisedExtraPort] = true;
    }
    $configured = $pdo->prepare('SELECT protocol,host,port FROM hub_endpoints WHERE hub_id=?');
    $configured->execute([$hubId]);
    foreach ($configured->fetchAll() as $endpoint) {
        $allowed[strtoupper((string) $endpoint['protocol']) . "\0"
            . strtolower((string) $endpoint['host']) . "\0" . (int) $endpoint['port']] = true;
    }
    foreach ($advertisedEndpoints ?? [] as $endpoint) {
        $allowed[$endpoint['protocol'] . "\0" . strtolower($endpoint['host'])
            . "\0" . $endpoint['port']] = true;
    }
    if ((int) ($hub['protocol_probe_enabled'] ?? 0) !== 1) {
        $fallbackAllowed = [];
        foreach (array_unique(array_filter([
            (int) ($hub['port'] ?? 0),
            (int) ($hub['hub_extra_port'] ?? 0),
            (int) ($advertisedExtraPort ?? 0),
        ], static fn(int $port): bool => $port >= 1 && $port <= 65535)) as $port) {
            foreach (protocol_probe_endpoints_for_port((string) $hub['host'], $port) as $endpoint) {
                $fallbackAllowed[$endpoint['protocol'] . "\0" . $endpoint['host'] . "\0" . $endpoint['port']] = true;
            }
        }
        foreach ($checks as $check) {
            $key = $check['protocol'] . "\0" . $check['host'] . "\0" . $check['port'];
            if (!isset($fallbackAllowed[$key])) {
                pinger_api_reply(403, ['error' => 'protocol_probes_not_enabled']);
            }
        }
    }
    $save = $pdo->prepare('INSERT INTO hub_endpoint_checks
        (hub_id,protocol,host,port,status,error,ping_ms,tls_protocol,tls_cert_valid,
         tls_cert_expires,tls_cert_issuer,tls_fingerprint,checked_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE status=VALUES(status),error=VALUES(error),ping_ms=VALUES(ping_ms),
         tls_protocol=VALUES(tls_protocol),tls_cert_valid=VALUES(tls_cert_valid),
         tls_cert_expires=VALUES(tls_cert_expires),tls_cert_issuer=VALUES(tls_cert_issuer),
         tls_fingerprint=VALUES(tls_fingerprint),checked_at=UTC_TIMESTAMP()');
    foreach ($checks as $check) {
        $key = $check['protocol'] . "\0" . $check['host'] . "\0" . $check['port'];
        if (!isset($allowed[$key])) {
            pinger_api_reply(400, ['error' => 'unconfigured_probe_endpoint']);
        }
        $save->execute([
            $hubId, $check['protocol'], $check['host'], $check['port'], $check['status'],
            $check['error'], $check['ping_ms'], $check['tls_protocol'], $check['tls_cert_valid'],
            $check['tls_cert_expires'], $check['tls_cert_issuer'], $check['tls_fingerprint'],
        ]);
    }
}

function pinger_api_save_result(PDO $pdo, int $clientId, array $data): void
{
    $hubId = pinger_api_integer($data, 'hub_id', 1, PHP_INT_MAX, false);
    $status = pinger_api_string($data, 'status', 32, true);
    $allowedStatuses = ['online', 'offline', 'tls_error', 'auth_required', 'rejected', 'redirected',
        'dns_error', 'invalid_address', 'protocol_error'];
    if (!in_array($status, $allowedStatuses, true)) {
        pinger_api_reply(400, ['error' => 'invalid_status']);
    }
    $pingMs = pinger_api_integer($data, 'ping_ms', 0, 900000);
    $connectMs = pinger_api_integer($data, 'connect_ms', 0, 90000);
    $users = pinger_api_integer($data, 'online_users', 0, 100000000);
    $sharedBytes = pinger_api_integer($data, 'shared_bytes', 0, PHP_INT_MAX);
    $operatorsOnline = pinger_api_integer($data, 'operators_online', 0, 50000);
    $measurementValues = pinger_measurement_values($status, $users, $sharedBytes, $operatorsOnline);
    $observed = pinger_api_observed_users($data);
    $observedUserIps = pinger_api_observed_user_ips($data);
    $observedClients = pinger_api_observed_clients($data);
    $customSourceData = pinger_api_custom_source_data($data);
    $advertisedEndpoints = pinger_api_advertised_endpoints($data);
    $endpointChecks = pinger_api_endpoint_checks($data);
    $diagnostics = pinger_api_diagnostic_events($data);
    $tlsValid = pinger_api_integer($data, 'tls_cert_valid', 0, 1);
    $error = pinger_api_string($data, 'error', 255);
    $hubName = pinger_api_string($data, 'hub_name', 150);
    $hubTopic = pinger_api_string($data, 'hub_topic', 5000);
    $country = pinger_api_string($data, 'country', 2);
    $countryIp = pinger_api_string($data, 'country_ip', 45);
    $hubServerDescription = pinger_api_string($data, 'hub_server_description', 5000);
    $hubMaxUsers = pinger_api_integer($data, 'hub_max_users', 0, 100000000);
    $hubMinShare = pinger_api_integer($data, 'hub_min_share', 0, PHP_INT_MAX);
    $hubMinSlots = pinger_api_integer($data, 'hub_min_slots', 0, 65535);
    $hubMaxHubs = pinger_api_string($data, 'hub_max_hubs', 11);
    $hubServerVersion = pinger_api_string($data, 'hub_server_version', 80);
    $hubOwner = pinger_api_string($data, 'hub_owner', 150);
    $hubCategory = pinger_api_string($data, 'hub_category', 5000);
    $hubEncoding = pinger_api_string($data, 'hub_encoding', 40);
    $hubAdvertisedHost = pinger_api_string($data, 'hub_advertised_host', 253);
    $hubIconUrl = pinger_api_https_url($data, 'hub_icon_url');
    $hubLogoUrl = pinger_api_https_url($data, 'hub_logo_url');
    $hubExtraPort = pinger_api_integer($data, 'hub_extra_port', 1, 65535);
    $hasHubExtraPort = array_key_exists('hub_extra_port', $data);
    $tlsExpires = pinger_api_string($data, 'tls_cert_expires', 19);
    $tlsIssuer = pinger_api_string($data, 'tls_cert_issuer', 255);
    $tlsFingerprint = pinger_api_string($data, 'tls_fingerprint', 64);
    if ($tlsValid !== null && $tlsValid !== 0 && $tlsValid !== 1) {
        pinger_api_reply(400, ['error' => 'invalid_tls_cert_valid']);
    }
    if ($tlsFingerprint !== null && !preg_match('/^[a-f0-9]{64}$/i', $tlsFingerprint)) {
        pinger_api_reply(400, ['error' => 'invalid_tls_fingerprint']);
    }
    if ($tlsExpires !== null && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $tlsExpires)) {
        pinger_api_reply(400, ['error' => 'invalid_tls_cert_expires']);
    }
    if ($country !== null && !preg_match('/^[A-Z]{2}$/', $country)) {
        pinger_api_reply(400, ['error' => 'invalid_country']);
    }
    if ($countryIp !== null && filter_var($countryIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        pinger_api_reply(400, ['error' => 'invalid_country_ip']);
    }
    if ($hubMaxHubs !== null && !preg_match('/^\d{1,10}$/', $hubMaxHubs)) {
        pinger_api_reply(400, ['error' => 'invalid_hub_max_hubs']);
    }

    $pdo->beginTransaction();
    try {
        $lease = $pdo->prepare('SELECT hub_id FROM remote_pinger_leases
            WHERE hub_id=? AND client_id=? AND lease_until>=UTC_TIMESTAMP() FOR UPDATE');
        $lease->execute([$hubId, $clientId]);
        $leaseRow = $lease->fetch();
        if (!$leaseRow) {
            $pdo->rollBack();
            pinger_api_reply(409, ['error' => 'lease_expired']);
        }
        $hub = $pdo->prepare('SELECT h.protocol,h.host,h.port,h.local_only,h.protocol_probe_enabled,h.hub_extra_port,
                owner.is_owned
            FROM hubs h
            LEFT JOIN remote_pinger_hubs owner ON owner.hub_id=h.id AND owner.client_id=?
            WHERE h.id=?');
        $hub->execute([$clientId, $hubId]);
        $hubRow = $hub->fetch();
        if (!$hubRow) {
            $pdo->prepare('DELETE FROM remote_pinger_leases WHERE hub_id=?')->execute([$hubId]);
            $pdo->commit();
            pinger_api_reply(404, ['error' => 'hub_not_found']);
        }
        if ((bool) $hubRow['local_only'] && !(bool) $hubRow['is_owned']) {
            $pdo->rollBack();
            pinger_api_reply(403, ['error' => 'hub_not_owned']);
        }
        $observedExtraPort = $status === 'online' && $hasHubExtraPort
            ? $hubExtraPort : $hubRow['hub_extra_port'];
        if ($status === 'online' && $hasHubExtraPort && $hubRow['hub_extra_port'] !== null
            && (int) $hubRow['hub_extra_port'] !== $hubExtraPort) {
            $deleteOldExtraCheck = $pdo->prepare(
                'DELETE FROM hub_endpoint_checks WHERE hub_id=? AND protocol="NMDC" AND host=? AND port=?'
            );
            $deleteOldExtraCheck->execute([
                $hubId, strtolower((string) $hubRow['host']), (int) $hubRow['hub_extra_port'],
            ]);
        }
        if ($status === 'online' && $advertisedEndpoints !== null) {
            $existingAdvertised = $pdo->prepare(
                "SELECT protocol,host,port FROM hub_endpoints WHERE hub_id=? AND source='advertised'"
            );
            $existingAdvertised->execute([$hubId]);
            $advertisedKeys = [];
            foreach ($advertisedEndpoints as $endpoint) {
                $advertisedKeys[$endpoint['protocol'] . "\0" . $endpoint['host']
                    . "\0" . $endpoint['port']] = true;
            }
            $deleteStaleCheck = $pdo->prepare(
                'DELETE FROM hub_endpoint_checks WHERE hub_id=? AND protocol=? AND host=? AND port=?'
            );
            foreach ($existingAdvertised->fetchAll() as $oldEndpoint) {
                $oldKey = strtoupper((string) $oldEndpoint['protocol']) . "\0"
                    . strtolower((string) $oldEndpoint['host']) . "\0" . (int) $oldEndpoint['port'];
                if (!isset($advertisedKeys[$oldKey])) {
                    $deleteStaleCheck->execute([
                        $hubId, $oldEndpoint['protocol'], $oldEndpoint['host'], $oldEndpoint['port'],
                    ]);
                }
            }
            $pdo->prepare("DELETE FROM hub_endpoints WHERE hub_id=? AND source='advertised'")
                ->execute([$hubId]);
            $saveAdvertisedEndpoint = $pdo->prepare(
                "INSERT INTO hub_endpoints (hub_id,protocol,host,port,sort_order,source)
                 VALUES (?,?,?,?,100,'advertised')
                 ON DUPLICATE KEY UPDATE source=IF(source='manual','manual','advertised')"
            );
            foreach ($advertisedEndpoints as $endpoint) {
                $saveAdvertisedEndpoint->execute([
                    $hubId, $endpoint['protocol'], $endpoint['host'], $endpoint['port'],
                ]);
            }
        }
        pinger_api_save_endpoint_checks($pdo, $hubId, $hubRow, $endpointChecks,
            $observedExtraPort, $status === 'online' ? $advertisedEndpoints : null);
        $update = $pdo->prepare(
            'UPDATE hubs SET pinger_status=?,pinger_error=?,ping_ms=?,connect_ms=COALESCE(?,connect_ms),last_ping_at=UTC_TIMESTAMP(),last_ping_source="desktop",
                hub_extra_port=IF(?="online" AND ?=1,?,hub_extra_port),
                tls_cert_valid=?,tls_cert_expires=?,tls_cert_issuer=?,tls_fingerprint=?,
                name=COALESCE(NULLIF(TRIM(?),""),name),
                hub_name=COALESCE(?,hub_name),hub_topic=COALESCE(?,hub_topic),
                online_users=IF(?="online",COALESCE(?,online_users),online_users),
                shared_bytes=IF(?="online",COALESCE(?,shared_bytes),shared_bytes),
                operators_online=IF(?="online",COALESCE(?,operators_online),operators_online),
                country=IF(country_source="manual",country,COALESCE(?,country)),
                country_source=IF(country_source="manual",country_source,IF(? IS NULL,country_source,"ip")),
                country_ip=IF(country_source="manual",country_ip,COALESCE(?,country_ip)),
                hub_server_description=IF(hub_info_manual=1,hub_server_description,COALESCE(?,hub_server_description)),
                hub_max_users=IF(hub_info_manual=1,hub_max_users,COALESCE(?,hub_max_users)),
                hub_min_share=IF(hub_info_manual=1,hub_min_share,COALESCE(?,hub_min_share)),
                hub_min_slots=IF(hub_info_manual=1,hub_min_slots,COALESCE(?,hub_min_slots)),
                hub_max_hubs=IF(hub_info_manual=1,hub_max_hubs,COALESCE(?,hub_max_hubs)),
                hub_server_version=IF(hub_info_manual=1,hub_server_version,COALESCE(?,hub_server_version)),
                hub_owner=IF(hub_info_manual=1,hub_owner,COALESCE(?,hub_owner)),
                hub_category=IF(hub_info_manual=1,hub_category,COALESCE(?,hub_category)),
                hub_encoding=IF(hub_info_manual=1,hub_encoding,COALESCE(?,hub_encoding)),
                hub_advertised_host=IF(hub_info_manual=1,hub_advertised_host,COALESCE(?,hub_advertised_host)),
                icon_url=IF(icon_url IS NULL OR icon_url="",COALESCE(?,icon_url),icon_url),
                hub_logo_url=COALESCE(?,hub_logo_url)
             WHERE id=?'
        );
        $update->execute([
            $status, $error, $pingMs, $connectMs, $status, $hasHubExtraPort ? 1 : 0, $hubExtraPort,
            $tlsValid, $tlsExpires, $tlsIssuer, $tlsFingerprint,
            $hubName, $hubName, $hubTopic,
            $status, $measurementValues['online_users'],
            $status, $measurementValues['shared_bytes'],
            $status, $measurementValues['operators_online'],
            $country, $country,
            $countryIp, $hubServerDescription, $hubMaxUsers, $hubMinShare, $hubMinSlots,
            $hubMaxHubs, $hubServerVersion, $hubOwner, $hubCategory, $hubEncoding,
            $hubAdvertisedHost, $hubIconUrl, $hubLogoUrl, $hubId,
        ]);
        $history = $pdo->prepare(
            'INSERT INTO ping_history (hub_id,source,is_online,ping_ms,connect_ms,tls_cert_valid,tls_cert_expires,online_users,shared_bytes,operators_online)
             VALUES (?,"desktop",?,?,?,?,?,?,?,?)'
        );
        $history->execute([
            $hubId, $status === 'online' ? 1 : 0, $pingMs, $connectMs, $tlsValid, $tlsExpires,
            $measurementValues['online_users'], $measurementValues['shared_bytes'],
            $measurementValues['operators_online'],
        ]);
        prune_hub_metric_history($pdo);
        $resultMessages = [
            'online' => 'Pomiar zakończony: hub odpowiedział.',
            'offline' => 'Pomiar zakończony: hub nie odpowiedział.',
            'tls_error' => 'Pomiar zakończony błędem uzgadniania TLS.',
            'auth_required' => 'Pomiar zakończony: hub wymaga hasła.',
            'rejected' => 'Pomiar zakończony: hub odrzucił połączenie.',
            'redirected' => 'Pomiar zakończony: hub przekierował połączenie.',
            'dns_error' => 'Pomiar zakończony błędem rozwiązywania nazwy DNS.',
            'invalid_address' => 'Pomiar zakończony: adres huba jest niedozwolony.',
            'protocol_error' => 'Pomiar zakończony błędem protokołu.',
        ];
        $resultMessage = $resultMessages[$status];
        if ($error !== null && trim($error) !== '') {
            $resultMessage .= ' Powód: ' . $error;
        }
        pinger_api_save_diagnostic_events($pdo, $hubId, $diagnostics, [
            'event_type' => 'result_saved',
            'message' => $resultMessage,
        ]);
        pinger_api_save_observed_users($pdo, $hubRow, $status, $observed, $measurementValues['online_users']);
        pinger_api_save_observed_user_ips($pdo, $hubRow, $status, $observedUserIps);
        pinger_api_save_observed_clients($pdo, $hubRow, $status, $observedClients);
        if ($status === 'online' && $customSourceData !== null) {
            save_hub_info_sources($pdo, $hubId, (string) $hubRow['protocol'], $customSourceData);
        }

        $pdo->prepare('DELETE FROM remote_pinger_leases WHERE hub_id=? AND client_id=?')->execute([$hubId, $clientId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        pinger_api_reply(405, ['error' => 'method_not_allowed']);
    }
    $request = pinger_api_body();
    $action = is_string($request['action'] ?? null) ? $request['action'] : '';
    $pdo = db();

    if ($action === 'pair') {
        $pairCode = pinger_api_string($request, 'pair_code', 64, true);
        $clientName = trim((string) pinger_api_string($request, 'client_name', 100, true));
        if (!preg_match('/^[a-f0-9]{64}$/i', $pairCode)
            || utf8_length($clientName) === null || utf8_length($clientName) < 1) {
            pinger_api_reply(400, ['error' => 'invalid_pairing']);
        }
        $pdo->beginTransaction();
        $pairing = $pdo->query('SELECT token_hash,expires_at FROM remote_pinger_pairing WHERE id=1 FOR UPDATE')->fetch();
        if (!$pairing || strtotime($pairing['expires_at'] . ' UTC') < time()
            || !hash_equals((string) $pairing['token_hash'], hash('sha256', strtolower($pairCode)))) {
            $pdo->rollBack();
            pinger_api_reply(401, ['error' => 'pairing_expired_or_invalid']);
        }
        $pdo->exec('DELETE FROM remote_pinger_pairing WHERE id=1');
        $clientToken = bin2hex(random_bytes(32));
        $insert = $pdo->prepare('INSERT INTO remote_pinger_clients (client_name,token_hash) VALUES (?,?)');
        $insert->execute([$clientName, hash('sha256', $clientToken)]);
        $clientId = (int) $pdo->lastInsertId();
        $pdo->commit();
        pinger_api_reply(200, [
            'client_id' => $clientId,
            'client_token' => $clientToken,
            'profile' => pinger_api_profile($pdo),
        ]);
    }

    $client = pinger_api_client($pdo);
    if ($action === 'hub_info_rules') {
        $rules = $pdo->query('SELECT r.id,r.label,r.protocol,r.source_key,r.enabled,r.sort_order,
                COUNT(i.hub_id) AS populated_hubs
            FROM hub_info_rules r
            LEFT JOIN hub_info_sources i ON i.protocol=r.protocol AND i.source_key=r.source_key
            GROUP BY r.id ORDER BY r.sort_order,r.id')->fetchAll();
        pinger_api_reply(200, ['rules' => array_map(static fn(array $rule): array => [
            'id' => (int) $rule['id'],
            'label' => (string) $rule['label'],
            'protocol' => (string) $rule['protocol'],
            'source_key' => (string) $rule['source_key'],
            'enabled' => (bool) $rule['enabled'],
            'populated_hubs' => (int) $rule['populated_hubs'],
        ], $rules)]);
    }
    if ($action === 'worker_heartbeat') {
        pinger_api_worker_heartbeat($pdo, $client['id'], $request);
    }
    if ($action === 'hub_info_samples') {
        $samples = $pdo->query("SELECT s.hub_id,h.name AS hub_name,h.protocol,s.source_key,s.value,s.observed_at
            FROM hub_info_sources s JOIN hubs h ON h.id=s.hub_id
            WHERE h.status='approved'
            ORDER BY s.observed_at DESC,s.hub_id DESC,s.source_key ASC LIMIT 500")->fetchAll();
        pinger_api_reply(200, ['samples' => array_map(static fn(array $sample): array => [
            'hub_id' => (int) $sample['hub_id'],
            'hub_name' => (string) $sample['hub_name'],
            'protocol' => (string) $sample['protocol'],
            'source_key' => (string) $sample['source_key'],
            'value' => (string) $sample['value'],
            'observed_at' => (string) $sample['observed_at'],
        ], $samples)]);
    }
    if ($action === 'save_hub_info_rule') {
        $ruleId = pinger_api_integer($request, 'rule_id', 1, PHP_INT_MAX);
        $label = trim((string) pinger_api_string($request, 'label', 100, true));
        $protocol = pinger_api_string($request, 'protocol', 4, true);
        $sourceKey = pinger_api_string($request, 'source_key', 32, true);
        $enabled = pinger_api_integer($request, 'enabled', 0, 1, false);
        if (utf8_length($label) === null || utf8_length($label) < 1
            || preg_match('/[\x00-\x1F\x7F]/', $label)) {
            pinger_api_reply(400, ['error' => 'invalid_hub_info_rule_label']);
        }
        $validSource = ($protocol === 'NMDC' && preg_match('/^hubinfo\.(?:[0-9]|[12][0-9]|3[01])$/', $sourceKey))
            || ($protocol === 'ADC' && preg_match('/^iinf\.[A-Z]{2}$/', $sourceKey));
        if (!$validSource) {
            pinger_api_reply(400, ['error' => 'invalid_hub_info_rule_source']);
        }
        if ($ruleId === null && (int) $pdo->query('SELECT COUNT(*) FROM hub_info_rules')->fetchColumn() >= 50) {
            pinger_api_reply(409, ['error' => 'hub_info_rule_limit_reached']);
        }
        $duplicate = $pdo->prepare('SELECT id FROM hub_info_rules
            WHERE protocol=? AND source_key=?' . ($ruleId === null ? '' : ' AND id<>?') . ' LIMIT 1');
        $duplicate->execute($ruleId === null
            ? [$protocol, $sourceKey] : [$protocol, $sourceKey, $ruleId]);
        if ($duplicate->fetchColumn() !== false) {
            pinger_api_reply(409, ['error' => 'hub_info_rule_source_exists']);
        }
        if ($ruleId === null) {
            $insert = $pdo->prepare('INSERT INTO hub_info_rules (label,protocol,source_key,enabled)
                VALUES (?,?,?,?)');
            $insert->execute([$label, $protocol, $sourceKey, $enabled]);
            $ruleId = (int) $pdo->lastInsertId();
        } else {
            $existing = $pdo->prepare('SELECT protocol,source_key FROM hub_info_rules WHERE id=?');
            $existing->execute([$ruleId]);
            $oldRule = $existing->fetch();
            if (!$oldRule) {
                pinger_api_reply(404, ['error' => 'hub_info_rule_not_found']);
            }
            $update = $pdo->prepare('UPDATE hub_info_rules
                SET label=?,protocol=?,source_key=?,enabled=? WHERE id=?');
            $update->execute([$label, $protocol, $sourceKey, $enabled, $ruleId]);
        }
        pinger_api_reply(200, ['rule_id' => $ruleId]);
    }
    if ($action === 'delete_hub_info_rule') {
        $ruleId = pinger_api_integer($request, 'rule_id', 1, PHP_INT_MAX, false);
        $delete = $pdo->prepare('DELETE FROM hub_info_rules WHERE id=?');
        $delete->execute([$ruleId]);
        if ($delete->rowCount() === 0) {
            pinger_api_reply(404, ['error' => 'hub_info_rule_not_found']);
        }
        pinger_api_reply(200, ['deleted' => true]);
    }
    if ($action === 'pending_checks') {
        pinger_api_reply(200, pinger_api_pending_checks($pdo, (int) $client['id']));
    }
    if ($action === 'remove_from_queue') {
        $hubId = pinger_api_integer($request, 'hub_id', 1, PHP_INT_MAX, false);
        $visibleHub = $pdo->prepare(
            "SELECT 1 FROM hubs h
             LEFT JOIN remote_pinger_hubs owner ON owner.hub_id=h.id AND owner.client_id=?
             WHERE h.id=? AND h.status IN ('approved','pending')
               AND (h.local_only=0 OR owner.is_owned=1) LIMIT 1"
        );
        $visibleHub->execute([$client['id'], $hubId]);
        if (!$visibleHub->fetchColumn()) {
            pinger_api_reply(404, ['error' => 'hub_not_found']);
        }
        $exclude = $pdo->prepare(
            'INSERT IGNORE INTO remote_pinger_exclusions (hub_id,client_id) VALUES (?,?)'
        );
        $exclude->execute([$hubId, $client['id']]);
        pinger_api_reply(200, ['excluded' => true]);
    }
    if ($action === 'clear_pending_queue') {
        $interval = filter_var(
            $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_interval'")->fetchColumn() ?: '48',
            FILTER_VALIDATE_INT
        );
        if ($interval === false || $interval < 5 || $interval > 10080) {
            $interval = 48;
        }
        $pendingInterval = filter_var(
            $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_pending_interval'")->fetchColumn() ?: '1440',
            FILTER_VALIDATE_INT
        );
        if ($pendingInterval === false || $pendingInterval < 60 || $pendingInterval > 10080) {
            $pendingInterval = 1440;
        }
        $excludeDue = $pdo->prepare(
            "INSERT IGNORE INTO remote_pinger_exclusions (hub_id,client_id)
             SELECT h.id,? FROM hubs h
             LEFT JOIN remote_pinger_hubs owner ON owner.hub_id=h.id AND owner.client_id=?
             WHERE h.status IN ('approved','pending')
               AND (h.local_only=0 OR owner.is_owned=1)
               AND ((h.status='approved' AND
                        (h.last_ping_at IS NULL OR h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $interval MINUTE))
                    OR (h.status='pending' AND
                        (h.last_ping_at IS NULL OR h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $pendingInterval MINUTE)))"
        );
        $excludeDue->execute([$client['id'], $client['id']]);
        pinger_api_reply(200, ['excluded_count' => $excludeDue->rowCount()]);
    }
    if ($action === 'restore_from_queue') {
        $hubId = pinger_api_integer($request, 'hub_id', 1, PHP_INT_MAX, false);
        $restore = $pdo->prepare(
            'DELETE FROM remote_pinger_exclusions WHERE hub_id=? AND client_id=?'
        );
        $restore->execute([$hubId, $client['id']]);
        if ($restore->rowCount() === 0) {
            pinger_api_reply(404, ['error' => 'hub_not_excluded']);
        }
        pinger_api_reply(200, ['restored' => true]);
    }
    if ($action === 'claim') {
        $pdo->prepare('UPDATE remote_pinger_clients SET worker_running=1,worker_seen_at=UTC_TIMESTAMP() WHERE id=?')
            ->execute([$client['id']]);
        $windowsPingerEnabled = windows_pinger_enabled($pdo);
        $requestedHubId = array_key_exists('hub_id', $request)
            ? pinger_api_integer($request, 'hub_id', 1, PHP_INT_MAX, false)
            : null;
        $hub = null;
        if ($windowsPingerEnabled) {
            for ($attempt = 0; ; $attempt++) {
                try {
                    $hub = pinger_api_claim($pdo, $client['id'], $requestedHubId);
                    break;
                } catch (PDOException $exception) {
                    $mysqlError = isset($exception->errorInfo[1]) ? (int) $exception->errorInfo[1] : 0;
                    if ($attempt >= 2 || ($mysqlError !== 1205 && $mysqlError !== 1213)) {
                        throw $exception;
                    }
                    usleep(50000 * ($attempt + 1));
                }
            }
        }
        if ($requestedHubId !== null && $hub === null) {
            pinger_api_reply(409, [
                'error' => 'hub_not_available',
                'message' => 'Hub nie jest dostępny do pomiaru. Sprawdź, czy pomiary Windows są włączone oraz czy hub lub ten sam endpoint nie jest już mierzony.',
            ]);
        }
        if ($hub !== null) {
            pinger_api_log_activity($pdo, 'pinger_api:claim',
                'Pinger client ' . (int) $client['id'] . ' claimed hub ' . (int) $hub['id']
                . ' (' . (string) $hub['host'] . ':' . (int) $hub['port'] . ').');
        }
        pinger_api_reply(200, [
            'hub' => $hub,
            'profile' => $hub === null
                ? pinger_api_profile($pdo)
                : pinger_api_profile($pdo, $client['id'], (int) $hub['id']),
            'windows_pinger_enabled' => $windowsPingerEnabled,
            'wait_seconds' => $hub === null ? ($windowsPingerEnabled ? 20 : 60) : 0,
        ]);
    }
    if ($action === 'ping_diagnostics') {
        $hubId = pinger_api_integer($request, 'hub_id', 1, PHP_INT_MAX, false);
        $diagnostics = pinger_api_diagnostic_events($request);
        $message = pinger_api_string($request, 'message', 4000, true);
        if (utf8_length($message) === null) {
            pinger_api_reply(400, ['error' => 'invalid_message']);
        }
        $message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $message);
        if (!is_string($message)) {
            pinger_api_reply(400, ['error' => 'invalid_message']);
        }
        $message = trim(utf8_truncate($message, 1000));
        if ($message === '') {
            pinger_api_reply(400, ['error' => 'invalid_message']);
        }
        $lease = $pdo->prepare('SELECT 1 FROM remote_pinger_leases
            WHERE hub_id=? AND client_id=? AND lease_until>=UTC_TIMESTAMP()');
        $lease->execute([$hubId, $client['id']]);
        if (!$lease->fetchColumn()) {
            pinger_api_reply(409, ['error' => 'lease_expired']);
        }
        pinger_api_save_diagnostic_events($pdo, $hubId, $diagnostics, [
            'event_type' => 'interrupted',
            'message' => utf8_truncate(
                'Pomiar przerwany przed zapisaniem wyniku. Powód: ' . $message,
                1000
            ),
        ]);
        pinger_api_reply(200, ['saved' => true]);
    }
    if ($action === 'release_claim') {
        $hubId = pinger_api_integer($request, 'hub_id', 1, PHP_INT_MAX);
        $delete = $pdo->prepare('DELETE FROM remote_pinger_leases WHERE hub_id=? AND client_id=?');
        $delete->execute([$hubId, $client['id']]);
        pinger_api_reply(200, ['released' => $delete->rowCount() > 0]);
    }
    if ($action === 'overview') {
        pinger_api_reply(200, pinger_api_overview($pdo, $client['id']));
    }
    if ($action === 'global_sources') {
        $sources = $pdo->query('SELECT source_key,source_name,feed_url,feed_format FROM global_hub_feed_sources
            WHERE is_active=1 ORDER BY is_builtin DESC,source_name')->fetchAll();
        pinger_api_reply(200, ['sources' => array_map(static fn(array $source): array => [
            'id' => (string) $source['source_key'],
            'name' => (string) $source['source_name'],
            'url' => (string) $source['feed_url'],
            'format' => (string) $source['feed_format'],
        ], $sources)]);
    }
    if ($action === 'sync_global_feed') {
        $sourceKey = pinger_api_string($request, 'source_key', 40, true);
        $body = pinger_api_string($request, 'feed_body', 4194304, true);
        $query = $pdo->prepare('SELECT source_key,source_name,feed_url,feed_format FROM global_hub_feed_sources
            WHERE source_key=? AND is_active=1');
        $query->execute([$sourceKey]);
        $sourceRow = $query->fetch();
        if (!$sourceRow) {
            pinger_api_reply(404, ['error' => 'global_feed_source_not_found']);
        }
        try {
            $source = [
                'id' => (string) $sourceRow['source_key'],
                'name' => (string) $sourceRow['source_name'],
                'url' => (string) $sourceRow['feed_url'],
                'format' => (string) $sourceRow['feed_format'],
            ];
            $parseSource = $source;
            if ($parseSource['format'] === 'bz2') {
                $parseSource['format'] = 'xml';
            }
            $hubs = parse_public_hub_feed($body, $parseSource);
            if ($hubs === []) {
                throw new RuntimeException('Feed nie zawiera poprawnych hubów; zachowano poprzednią listę.');
            }
            $result = sync_global_hublist($pdo, [
                $sourceKey => ['source' => $source, 'hubs' => $hubs],
            ]);
        } catch (Throwable $exception) {
            error_log('Hublist remote global feed sync failed (' . $sourceKey . '): ' . $exception->getMessage());
            pinger_api_reply(400, ['error' => 'global_feed_sync_failed', 'message' => $exception->getMessage()]);
        }
        pinger_api_reply(200, [
            'source' => $source['name'],
            'hubs_seen' => $result['hubs_seen'],
            'source_links' => $result['source_links'],
        ]);
    }
    if ($action === 'global_hubs') {
        $page = pinger_api_integer($request, 'page', 0, 100000) ?? 0;
        $polishOnly = pinger_api_integer($request, 'polish_only', 0, 1) === 1;
        $globalMeasurementsEnabled = pinger_api_measurement_enabled($pdo, 'global_hub_measurements_enabled');
        $polishMeasurementsEnabled = pinger_api_measurement_enabled($pdo, 'polish_hub_measurements_enabled');
        $offset = $page * 500;
        $sql = "SELECT h.id,h.protocol,h.host,h.port,h.name,h.country,h.description,h.software,
                h.online_users,h.shared_bytes,h.last_seen_at,h.pinger_status,h.pinger_error,h.ping_ms,h.last_ping_at,
            h.measured_online_users,h.measured_shared_bytes,h.measured_country,
                EXISTS (SELECT 1 FROM hubs catalog WHERE catalog.host=h.host AND catalog.port=h.port
                    AND catalog.status IN ('approved','pending')) AS in_catalog,
                EXISTS (SELECT 1 FROM global_hubs duplicate WHERE duplicate.id<h.id
                    AND duplicate.host=h.host AND duplicate.port=h.port) AS is_duplicate,
                GROUP_CONCAT(DISTINCT s.source_name ORDER BY s.source_name SEPARATOR ', ') AS sources
            FROM global_hubs h JOIN global_hub_sources s ON s.global_hub_id=h.id
            " . ($polishOnly ? 'WHERE ' . polish_global_hub_condition('h') : '') . "
            GROUP BY h.id ORDER BY h.online_users DESC,h.name ASC LIMIT 500 OFFSET " . $offset;
        $hubs = $pdo->query($sql)->fetchAll();
        pinger_api_reply(200, [
            'page' => $page,
            'global_ping_enabled' => $globalMeasurementsEnabled,
            'polish_ping_enabled' => $polishMeasurementsEnabled,
            'hubs' => array_map(static fn(array $hub): array => [
            'id' => (int) $hub['id'],
            'protocol' => (string) $hub['protocol'],
            'host' => (string) $hub['host'],
            'port' => (int) $hub['port'],
            'name' => (string) $hub['name'],
            'country' => $hub['country'],
            'polish_reason' => polish_global_hub_reason($hub),
            'description' => $hub['description'],
            'software' => $hub['software'],
            'online_users' => $hub['online_users'] !== null ? (int) $hub['online_users'] : null,
            'shared_bytes' => $hub['shared_bytes'] !== null ? (int) $hub['shared_bytes'] : null,
            'last_seen_at' => $hub['last_seen_at'],
            'status' => $hub['pinger_status'],
            'error' => $hub['pinger_error'],
            'ping_ms' => $hub['ping_ms'] !== null ? (int) $hub['ping_ms'] : null,
            'last_ping_at' => $hub['last_ping_at'],
            'in_catalog' => (bool) $hub['in_catalog'],
            'is_duplicate' => (bool) $hub['is_duplicate'],
            'measured_online_users' => $hub['measured_online_users'] !== null ? (int) $hub['measured_online_users'] : null,
            'measured_shared_bytes' => $hub['measured_shared_bytes'] !== null ? (int) $hub['measured_shared_bytes'] : null,
            'sources' => $hub['sources'],
            ], $hubs),
        ]);
    }
    if ($action === 'global_import_candidates') {
        if (!pinger_api_measurement_enabled($pdo, 'polish_hub_measurements_enabled')) {
            pinger_api_reply(200, ['enabled' => false, 'hubs' => []]);
        }
        $afterId = pinger_api_integer($request, 'after_id', 0, PHP_INT_MAX) ?? 0;
        $globalInterval = (int) ($pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='pinger_global_interval'")->fetchColumn() ?: 180);
        if ($globalInterval < 5 || $globalInterval > 10080) {
            $globalInterval = 180;
        }
        $candidates = $pdo->prepare("SELECT g.id,g.protocol,g.host,g.port,g.name
            FROM global_hubs g WHERE g.id>? AND (UPPER(TRIM(g.country)) IN ('PL','POLAND','POLSKA')
                OR " . polish_global_hub_condition('g') . ")
            AND (g.last_ping_at IS NULL OR g.last_ping_at < UTC_TIMESTAMP() - INTERVAL $globalInterval MINUTE)
            AND NOT EXISTS (SELECT 1 FROM hubs h WHERE h.host=g.host AND h.port=g.port AND h.status IN ('approved','pending'))
            AND NOT EXISTS (SELECT 1 FROM global_hubs duplicate WHERE duplicate.id<g.id AND duplicate.host=g.host AND duplicate.port=g.port)
            ORDER BY g.id LIMIT 50");
        $candidates->execute([$afterId]);
        pinger_api_reply(200, ['enabled' => true, 'hubs' => array_map(static fn(array $hub): array => [
            'id' => (int) $hub['id'],
            'protocol' => (string) $hub['protocol'],
            'host' => (string) $hub['host'],
            'port' => (int) $hub['port'],
            'name' => (string) $hub['name'],
        ], $candidates->fetchAll())]);
    }
    if ($action === 'global_ping_result') {
        $scope = pinger_api_string($request, 'pinger_scope', 16) ?? 'global';
        if (!in_array($scope, ['global', 'polish'], true)) {
            pinger_api_reply(400, ['error' => 'invalid_pinger_scope']);
        }
        $measurementSetting = $scope === 'polish'
            ? 'polish_hub_measurements_enabled' : 'global_hub_measurements_enabled';
        if (!pinger_api_measurement_enabled($pdo, $measurementSetting)) {
            pinger_api_reply(403, ['error' => 'measurements_disabled']);
        }
        $globalHubId = pinger_api_integer($request, 'global_hub_id', 1, PHP_INT_MAX, false);
        $status = pinger_api_string($request, 'status', 24, true);
        $error = pinger_api_string($request, 'error', 1024);
        $pingMs = pinger_api_integer($request, 'ping_ms', 0, 3600000);
        $users = pinger_api_integer($request, 'online_users', 0, PHP_INT_MAX);
        $sharedBytes = pinger_api_integer($request, 'shared_bytes', 0, PHP_INT_MAX);
        $observed = pinger_api_observed_users($request);
        $observedUserIps = pinger_api_observed_user_ips($request);
        $observedClients = pinger_api_observed_clients($request);
        $measuredCountry = strtoupper((string) (pinger_api_string($request, 'measured_country', 2) ?? ''));
        if ($measuredCountry !== '' && !preg_match('/^[A-Z]{2}$/', $measuredCountry)) {
            pinger_api_reply(400, ['error' => 'invalid_measured_country']);
        }
        if (!in_array($status, ['online', 'offline', 'tls_error', 'auth_required', 'rejected',
            'redirected', 'dns_error', 'invalid_address', 'protocol_error'], true)) {
            pinger_api_reply(400, ['error' => 'invalid_status']);
        }
        $measurementValues = pinger_measurement_values($status, $users, $sharedBytes, null);
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare('SELECT id,name,protocol,host,port,country,description,software,website
                FROM global_hubs WHERE id=? FOR UPDATE');
            $find->execute([$globalHubId]);
            $globalHub = $find->fetch();
            if (!$globalHub) {
                $pdo->rollBack();
                pinger_api_reply(404, ['error' => 'global_hub_not_found']);
            }
            $isPolishHub = polish_global_hub_matches($globalHub);
            if ($scope === 'polish' && !$isPolishHub) {
                $pdo->rollBack();
                pinger_api_reply(400, ['error' => 'invalid_pinger_scope']);
            }
            $save = $pdo->prepare('UPDATE global_hubs SET pinger_status=?,pinger_error=?,ping_ms=?,last_ping_at=UTC_TIMESTAMP(),
                measured_online_users=IF(?="online",COALESCE(?,measured_online_users),NULL),
                measured_shared_bytes=IF(?="online",COALESCE(?,measured_shared_bytes),NULL),
                measured_country=? WHERE id=?');
            $save->execute([$status, $status === 'online' ? null : $error,
                $pingMs, $status, $measurementValues['online_users'], $status, $measurementValues['shared_bytes'],
                $measuredCountry ?: null, $globalHubId]);
            pinger_api_save_observed_users($pdo, $globalHub, $status, $observed, $measurementValues['online_users']);
            pinger_api_save_observed_user_ips($pdo, $globalHub, $status, $observedUserIps);
            pinger_api_save_observed_clients($pdo, $globalHub, $status, $observedClients);
            $imported = false;
            $globalHub['measured_country'] = $measuredCountry;
            if ($status === 'online' && polish_global_hub_matches($globalHub)) {
                $duplicate = $pdo->prepare('SELECT id FROM hubs WHERE host=? AND port=? LIMIT 1 FOR UPDATE');
                $duplicate->execute([$globalHub['host'], $globalHub['port']]);
                if (!$duplicate->fetchColumn()) {
                    $insert = $pdo->prepare("INSERT INTO hubs
                        (name,protocol,host,port,country,country_source,description,software,website,submission_source,status,
                        pinger_status,ping_ms,last_ping_at,last_ping_source,online_users,shared_bytes)
                        VALUES (?,?,?,?,?,?,?,?,?,'global_feed','pending','online',?,UTC_TIMESTAMP(),'global_pinger',?,?)");
                    $insert->execute([$globalHub['name'], $globalHub['protocol'], $globalHub['host'],
                        $globalHub['port'], $measuredCountry === 'PL' ? 'PL' : null,
                        $measuredCountry === 'PL' ? 'ip' : null,
                        $globalHub['description'], $globalHub['software'], $globalHub['website'],
                        $pingMs, $users, $sharedBytes]);
                    $hubId = (int) $pdo->lastInsertId();
                    $history = $pdo->prepare(
                        'INSERT INTO ping_history (hub_id,source,is_online,ping_ms,online_users,shared_bytes)
                         VALUES (?,"global_pinger",1,?,?,?)'
                    );
                    $history->execute([$hubId, $pingMs, $users, $sharedBytes]);
                    $sources = $pdo->prepare('INSERT IGNORE INTO hub_sources (hub_id,source_id,source_name,feed_url)
                        SELECT ?,source_id,source_name,feed_url FROM global_hub_sources WHERE global_hub_id=?');
                    $sources->execute([$hubId, $globalHubId]);
                    $imported = true;
                }
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
        pinger_api_reply(200, ['saved' => true, 'imported' => $imported]);
    }
    if (in_array($action, ['queue_ping', 'dequeue', 'clear_queue'], true)) {
        pinger_api_reply(410, ['error' => 'queue_disabled']);
    }
    if ($action === 'create_hub') {
        $hubId = pinger_api_create_hub($pdo, $client['id'], $request);
        pinger_api_reply(201, [
            'created' => true,
            'hub_id' => $hubId,
            'status' => 'pending',
            'message' => 'Hub dodany jako zgłoszenie oczekujące na moderację.',
        ]);
    }
    if ($action === 'update_hub') {
        pinger_api_update_hub($pdo, $client['id'], $request);
        pinger_api_reply(200, ['updated' => true]);
    }
    if ($action === 'delete_hub') {
        pinger_api_delete_hub($pdo, $client['id'], $request);
        pinger_api_reply(200, ['deleted' => true]);
    }
    if ($action === 'result') {
        pinger_api_save_result($pdo, $client['id'], $request);
        pinger_api_reply(200, ['accepted' => true]);
    }
    if ($action === 'logs') {
        $measurements = $pdo->query("SELECT
                DATE_FORMAT(ph.checked_at,'%Y-%m-%dT%H:%i:%sZ') AS created_at,
                CASE ph.source
                    WHEN 'desktop' THEN 'Aplikacja Windows'
                    WHEN 'website' THEN 'Pinger strony / cron'
                    ELSE 'Źródło nieoznaczone (starszy pomiar)'
                END AS source,
                IF(ph.is_online=1,'info','warning') AS severity,
                h.name AS hub,CONCAT(h.protocol,'://',h.host,':',h.port) AS endpoint,
                IF(ph.is_online=1,'Pomiar zakończony: hub online','Pomiar zakończony: hub offline') AS message,
                ph.ping_ms,ph.online_users,ph.shared_bytes
            FROM ping_history ph
            JOIN hubs h ON h.id=ph.hub_id
            WHERE ph.checked_at>=UTC_TIMESTAMP()-INTERVAL 30 DAY
            ORDER BY ph.checked_at DESC,ph.id DESC LIMIT 200")->fetchAll();
        $errors = $pdo->query("SELECT
                DATE_FORMAT(created_at,'%Y-%m-%dT%H:%i:%sZ') AS created_at,
                'Błąd serwera pingera' AS source,severity,component AS hub,
                NULL AS endpoint,message,NULL AS ping_ms,NULL AS online_users,NULL AS shared_bytes,
                file_name,line_number
            FROM application_error_logs
            WHERE component LIKE 'pinger_api:%' OR component='pinger_cron'
            ORDER BY created_at DESC,id DESC LIMIT 100")->fetchAll();
        $events = array_merge($measurements, $errors);
        usort($events, static function (array $left, array $right): int {
            return strcmp((string) $right['created_at'], (string) $left['created_at']);
        });
        pinger_api_reply(200, ['events' => array_slice($events, 0, 250)]);
    }
    pinger_api_reply(400, ['error' => 'unknown_action']);
} catch (Throwable $exception) {
    $component = 'pinger_api:' . (isset($action) && is_string($action) && $action !== ''
        ? $action : 'request');
    if (isset($pdo) && $pdo instanceof PDO) {
        try {
            log_application_event($pdo, 'error', $component, $exception->getMessage(), $exception);
        } catch (Throwable $loggingError) {
            error_log('Hublist could not save a remote pinger API error: ' . $loggingError->getMessage());
        }
    }
    error_log('Hublist remote pinger API error: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'internal_error'], JSON_UNESCAPED_SLASHES);
}
