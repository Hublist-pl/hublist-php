<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
require_once __DIR__ . '/pinger.php';
start_app_session();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Metoda niedozwolona.');
}
require_csrf();

$id = filter_var(post_string($_POST, 'hub_id'), FILTER_VALIDATE_INT);
$returnTo = post_string($_POST, 'return_to');
if (!$id || $id < 1 || !in_array($returnTo, ['hub', 'owner', 'admin', 'pending'], true)) {
    http_response_code(400);
    exit('Nieprawidłowe żądanie pomiaru.');
}

$pdo = db();
$isAdmin = admin_logged_in();
$member = current_member();
$hubQuery = $pdo->prepare('SELECT * FROM hubs WHERE id=? LIMIT 1');
$hubQuery->execute([$id]);
$hub = $hubQuery->fetch();
if (!is_array($hub)) {
    http_response_code(404);
    exit('Nie znaleziono huba.');
}

$ownerCode = is_string($_SESSION['owner_hub_tokens'][$id] ?? null)
    ? strtolower($_SESSION['owner_hub_tokens'][$id])
    : '';
$tokenAuthorized = $ownerCode !== ''
    && is_string($hub['owner_token_hash'] ?? null)
    && hash_equals($hub['owner_token_hash'], hash('sha256', $ownerCode));
$accountAuthorized = $member !== null && $member['status'] === 'approved'
    && (int) ($hub['owner_user_id'] ?? 0) === (int) $member['id'];
$ownerAuthorized = $hub['status'] !== 'rejected' && ($tokenAuthorized || $accountAuthorized);
if (!$isAdmin && !$ownerAuthorized) {
    http_response_code(403);
    exit('Brak uprawnień do pomiaru tego huba.');
}

$lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
    . 'hublist-pinger-' . hash('sha256', __DIR__) . '.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false) {
    error_log('Hublist quick ping could not open the website pinger lock.');
    http_response_code(500);
    exit('Nie udało się uruchomić pomiaru. Spróbuj ponownie później.');
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fclose($lock);
    redirect_quick_ping($returnTo, (int) $id, 'busy');
}

try {
    $pdo->beginTransaction();
    $lockHub = $pdo->prepare('SELECT * FROM hubs WHERE id=? FOR UPDATE');
    $lockHub->execute([$id]);
    $lockedHub = $lockHub->fetch();
    if (!is_array($lockedHub)) {
        $pdo->rollBack();
        http_response_code(404);
        exit('Nie znaleziono huba.');
    }
    $tokenAuthorized = $ownerCode !== ''
        && is_string($lockedHub['owner_token_hash'] ?? null)
        && hash_equals($lockedHub['owner_token_hash'], hash('sha256', $ownerCode));
    $accountAuthorized = $member !== null && $member['status'] === 'approved'
        && (int) ($lockedHub['owner_user_id'] ?? 0) === (int) $member['id'];
    $ownerAuthorized = $lockedHub['status'] !== 'rejected' && ($tokenAuthorized || $accountAuthorized);
    if (!$isAdmin && !$ownerAuthorized) {
        $pdo->rollBack();
        http_response_code(403);
        exit('Brak uprawnień do pomiaru tego huba.');
    }
    $hub = $lockedHub;
    $claim = $pdo->prepare(
        'UPDATE hubs SET owner_ping_at=UTC_TIMESTAMP()
         WHERE id=? AND (owner_ping_at IS NULL OR owner_ping_at <= UTC_TIMESTAMP() - INTERVAL 5 MINUTE)'
    );
    $claim->execute([$id]);
    if ($claim->rowCount() !== 1) {
        $pdo->rollBack();
        flock($lock, LOCK_UN);
        fclose($lock);
        redirect_quick_ping($returnTo, (int) $id, 'rate_limited');
    }
    $pdo->commit();

    $storedSettings = $pdo->query("SELECT setting_key,setting_value FROM app_settings WHERE setting_key IN
        ('pinger_nick','pinger_description','pinger_password','pinger_version','pinger_email','pinger_connection',
         'pinger_presence_seconds','pinger_tag_client','pinger_tag_version','pinger_tag_mode','pinger_tag_hubs','pinger_tag_slots')")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $nick = sanitize_nmdc_nick((string) ($hub['pinger_nick'] ?: ($storedSettings['pinger_nick'] ?? 'Hublist-Pinger')));
    if (strlen($nick) < 3) {
        $nick = 'Hublist-Pinger';
    }
    $presenceSeconds = filter_var($storedSettings['pinger_presence_seconds'] ?? '10', FILTER_VALIDATE_INT);
    if ($presenceSeconds === false || $presenceSeconds < 1 || $presenceSeconds > 60) {
        throw new RuntimeException('Nieprawidłowy czas obecności pingera w ustawieniach.');
    }
    $profile = [
        'description' => sanitize_nmdc_profile_field((string) ($storedSettings['pinger_description'] ?? 'Hublist pinger')),
        'password' => decrypt_secret_value((string) ($storedSettings['pinger_password'] ?? '')),
        'version' => sanitize_nmdc_profile_field((string) ($storedSettings['pinger_version'] ?? '1,0091')),
        'email' => sanitize_nmdc_profile_field((string) ($storedSettings['pinger_email'] ?? '')),
        'connection' => sanitize_nmdc_profile_field((string) ($storedSettings['pinger_connection'] ?? 'DSL')),
        'nmdc_tag' => nmdc_client_tag($storedSettings),
        'metadata_version' => (string) ($storedSettings['pinger_tag_version'] ?? '1.0'),
        'presence_seconds' => min($presenceSeconds, 5),
        'reported_share_bytes' => random_pinger_share_bytes(),
        'stats_url' => site_base_url() . '/hub.php?id=' . (int) $hub['id'],
        'hub_encoding' => $hub['hub_encoding'] ?? null,
    ];
    if ($profile['version'] === '') {
        $profile['version'] = '1,0091';
    }

    $hubProfileStmt = $pdo->prepare('SELECT pinger_nick,pinger_description,pinger_password,pinger_version,pinger_email,
        pinger_connection,pinger_tag_client,pinger_tag_version,pinger_tag_mode,pinger_tag_hubs,pinger_tag_slots
        FROM remote_pinger_hubs WHERE hub_id=? AND is_owned=1 LIMIT 1');
    $hubProfileStmt->execute([$id]);
    $hubProfile = $hubProfileStmt->fetch();
    if (is_array($hubProfile)) {
        foreach ([
            'pinger_description' => 'description',
            'pinger_password' => 'password',
            'pinger_version' => 'version',
            'pinger_email' => 'email',
            'pinger_connection' => 'connection',
        ] as $storedKey => $profileKey) {
            if ($hubProfile[$storedKey] !== null && $hubProfile[$storedKey] !== '') {
                $profile[$profileKey] = $storedKey === 'pinger_password'
                    ? decrypt_secret_value((string) $hubProfile[$storedKey])
                    : sanitize_nmdc_profile_field((string) $hubProfile[$storedKey]);
            }
        }
        if ($hubProfile['pinger_nick'] !== null && $hubProfile['pinger_nick'] !== '') {
            $nick = sanitize_nmdc_nick((string) $hubProfile['pinger_nick']);
            if (strlen($nick) < 3) {
                $nick = 'Hublist-Pinger';
            }
        }
        foreach (['pinger_tag_client', 'pinger_tag_version', 'pinger_tag_mode', 'pinger_tag_hubs', 'pinger_tag_slots'] as $settingKey) {
            if ($hubProfile[$settingKey] !== null && $hubProfile[$settingKey] !== '') {
                $storedSettings[$settingKey] = (string) $hubProfile[$settingKey];
            }
        }
        $profile['nmdc_tag'] = nmdc_client_tag($storedSettings);
        $profile['metadata_version'] = (string) ($storedSettings['pinger_tag_version'] ?? '1.0');
    }

    ignore_user_abort(true);
    set_time_limit(75);
    $quickPingHub = $hub;
    $quickPingHub['connect_ms'] = null;
    $result = ping_one_hub_with_protocol($quickPingHub, $nick, $profile);
    $measurementValues = pinger_measurement_values(
        (string) $result['status'],
        $result['online_users'] ?? null,
        $result['shared_bytes'] ?? null,
        $result['operators_online'] ?? null
    );
    $update = $pdo->prepare(
        'UPDATE hubs SET pinger_status=?,pinger_error=?,ping_ms=?,connect_ms=COALESCE(?,connect_ms),
            last_ping_at=UTC_TIMESTAMP(),last_ping_source="website_quick",website_quick_ping_at=UTC_TIMESTAMP(),
            tls_cert_valid=?,tls_cert_expires=?,tls_cert_issuer=?,tls_fingerprint=?,
            name=COALESCE(NULLIF(TRIM(?),""),name),hub_name=COALESCE(?,hub_name),hub_topic=COALESCE(?,hub_topic),
            online_users=IF(?="online",?,online_users),shared_bytes=IF(?="online",?,shared_bytes),
            operators_online=IF(?="online",?,operators_online),
            hub_server_description=IF(hub_info_manual=1,hub_server_description,COALESCE(?,hub_server_description)),
            hub_max_users=IF(hub_info_manual=1,hub_max_users,COALESCE(?,hub_max_users)),
            hub_min_share=IF(hub_info_manual=1,hub_min_share,COALESCE(?,hub_min_share)),
            hub_min_slots=IF(hub_info_manual=1,hub_min_slots,COALESCE(?,hub_min_slots)),
            hub_max_hubs=IF(hub_info_manual=1,hub_max_hubs,COALESCE(?,hub_max_hubs)),
            hub_server_version=IF(hub_info_manual=1,hub_server_version,COALESCE(?,hub_server_version)),
            hub_owner=IF(hub_info_manual=1,hub_owner,COALESCE(?,hub_owner)),
            hub_category=IF(hub_info_manual=1,hub_category,COALESCE(?,hub_category)),
            hub_encoding=IF(hub_info_manual=1,hub_encoding,COALESCE(?,hub_encoding)),
            hub_advertised_host=IF(hub_info_manual=1,hub_advertised_host,COALESCE(?,hub_advertised_host))
         WHERE id=?'
    );
    $update->execute([
        $result['status'], $result['error'] ?? null, $result['ping_ms'] ?? null, $result['connect_ms'] ?? null,
        $result['tls_cert_valid'] ?? null, $result['tls_cert_expires'] ?? null, $result['tls_cert_issuer'] ?? null,
        $result['tls_fingerprint'] ?? null, $result['hub_name'] ?? null, $result['hub_name'] ?? null,
        $result['hub_topic'] ?? null, $result['status'], $measurementValues['online_users'],
        $result['status'], $measurementValues['shared_bytes'], $result['status'],
        $measurementValues['operators_online'], $result['hub_server_description'] ?? null,
        $result['hub_max_users'] ?? null, $result['hub_min_share'] ?? null, $result['hub_min_slots'] ?? null,
        $result['hub_max_hubs'] ?? null, $result['hub_server_version'] ?? null, $result['hub_owner'] ?? null,
        $result['hub_category'] ?? null, $result['hub_encoding'] ?? null, $result['hub_advertised_host'] ?? null,
        $id,
    ]);
    $history = $pdo->prepare(
        'INSERT INTO ping_history (hub_id,source,is_online,ping_ms,connect_ms,tls_cert_valid,tls_cert_expires,
            online_users,shared_bytes,operators_online) VALUES (?,"website_quick",?,?,?,?,?,?,?,?)'
    );
    $history->execute([
        $id, $result['status'] === 'online' ? 1 : 0, $result['ping_ms'] ?? null, $result['connect_ms'] ?? null,
        $result['tls_cert_valid'] ?? null, $result['tls_cert_expires'] ?? null, $measurementValues['online_users'],
        $measurementValues['shared_bytes'], $measurementValues['operators_online'],
    ]);
    $pdo->exec('DELETE FROM website_quick_ping_events
        WHERE checked_at < UTC_TIMESTAMP() - INTERVAL 24 HOUR');
    $reviewEvent = $pdo->prepare(
        'INSERT INTO website_quick_ping_events
            (hub_id,protocol,host,port,hub_name,ping_status,ping_error,ping_ms,connect_ms,
             online_users,shared_bytes,operators_online,checked_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())'
    );
    $reviewEvent->execute([
        $id, $hub['protocol'], $hub['host'], $hub['port'],
        is_string($result['hub_name'] ?? null) && $result['hub_name'] !== '' ? $result['hub_name'] : $hub['name'],
        $result['status'], $result['error'] ?? null, $result['ping_ms'] ?? null, $result['connect_ms'] ?? null,
        $measurementValues['online_users'], $measurementValues['shared_bytes'], $measurementValues['operators_online'],
    ]);
    save_observed_hub_users(
        $pdo, $hub, (string) $result['status'],
        is_array($result['observed_users'] ?? null) ? $result['observed_users'] : null,
        $measurementValues['online_users']
    );
    save_observed_hub_ip_stats(
        $pdo, $hub, (string) $result['status'],
        is_array($result['observed_user_ips'] ?? null) ? $result['observed_user_ips'] : null
    );
    save_observed_hub_client_stats(
        $pdo, $hub, (string) $result['status'],
        is_array($result['observed_clients'] ?? null) ? $result['observed_clients'] : null
    );
    if ($result['status'] === 'online' && is_array($result['custom_source_data'] ?? null)) {
        save_hub_info_sources($pdo, (int) $id, (string) $hub['protocol'], $result['custom_source_data']);
    }
    $status = (string) $result['status'];
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Hublist website quick ping failed for hub ' . (int) $id . ': ' . $exception->getMessage());
    flock($lock, LOCK_UN);
    fclose($lock);
    http_response_code(500);
    exit('Nie udało się zapisać wyniku pomiaru. Spróbuj ponownie później.');
}

flock($lock, LOCK_UN);
fclose($lock);
redirect_quick_ping($returnTo, (int) $id, $status);

function redirect_quick_ping(string $returnTo, int $hubId, string $status): never
{
    $query = http_build_query(['id' => $hubId]);
    if ($returnTo === 'owner') {
        redirect('hub_owner.php?' . $query . '&result=' . rawurlencode($status));
    }
    if ($returnTo === 'admin') {
        redirect('admin.php?tab=hubs&admin_view=list&quick_ping=' . rawurlencode($status) . '&quick_hub=' . $hubId);
    }
    if ($returnTo === 'pending') {
        redirect('admin.php?tab=pending&admin_view=submissions&quick_ping=' . rawurlencode($status) . '&quick_hub=' . $hubId);
    }
    redirect('hub.php?' . $query . '&quick_ping=' . rawurlencode($status));
}
