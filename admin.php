<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
require_once __DIR__ . '/cpanel_cron.php';
require_once __DIR__ . '/winverli_hosting_lib.php';
require_once __DIR__ . '/admin_navigation.php';
start_app_session();
$pdo = db();
function admin_profile_owner_id(PDO $pdo): int
{
    $adminId = filter_var($_SESSION['admin_id'] ?? null, FILTER_VALIDATE_INT);
    if ($adminId !== false && $adminId !== null && $adminId > 0) {
        return $adminId;
    }
    $primaryAdminId = $pdo->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetchColumn();
    if ($primaryAdminId === false) {
        throw new RuntimeException('Nie znaleziono głównego konta administratora dla profilu kontaktowego.');
    }
    return (int) $primaryAdminId;
}

function normalize_admin_demo_license_expiry(string $value): ?string
{
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        throw new InvalidArgumentException('Podaj poprawną datę ważności licencji (RRRR-MM-DD) lub zostaw puste pole bez limitu.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
    if ($date === false || $date->format('Y-m-d') !== $value) {
        throw new InvalidArgumentException('Podaj poprawną datę ważności licencji (RRRR-MM-DD).');
    }
    return $value . ' 23:59:59';
}
$notice = '';
$error = '';
$remotePingerPairingCode = '';
$demoManagementKey = '';
$manualPingResult = null;
$uploadedHubSoftwareIconPath = null;
$adminTabNames = [
    'dashboard' => 'Pulpit',
    'pending' => 'Oczekujące',
    'hubs' => 'Huby',
    'polish_hubs' => 'Polskie huby',
    'downloads' => 'Pobieralnia',
    'articles' => 'Treści',
    'members' => 'Użytkownicy',
    'hosting' => 'Hosting',
    'visitors' => 'Odwiedzający',
    'menu' => 'Menu',
    'profile' => 'Profil i kontakt',
    'settings' => 'Ustawienia',
    'logs' => 'Logi błędów',
];
$adminSettingsSections = [
    'website' => 'Ustawienia witryny',
    'cookies' => 'Ciasteczka i zgody',
    'password' => 'Hasło administratora',
    'database' => 'Ustawienia bazy MySQL',
    'pinger' => 'Ustawienia pingera',
    'licenses' => 'Licencje',
    'sources' => 'Źródła HubListGlobal',
];
$adminNavigationViews = admin_navigation_views();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && admin_logged_in()
    && is_array($_SESSION['hub_account_pairing_return'] ?? null)) {
    $pairingReturn = $_SESSION['hub_account_pairing_return'];
    $requestId = is_string($pairingReturn['request_id'] ?? null)
        ? $pairingReturn['request_id'] : '';
    if (preg_match('/^[a-f0-9]{32}$/', $requestId)) {
        redirect('hub_account_pairing.php?' . http_build_query([
            'request_id' => $requestId,
        ], '', '&', PHP_QUERY_RFC3986));
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (in_array($_POST['action'] ?? null, ['create_winverli_hub', 'save_winverli_hosting', 'save_winverli_port', 'close_winverli_recovery'], true)) {
        csrf_token();
    }
    require_csrf();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'login' && !admin_logged_in()) {
        $remoteIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $ipHash = hash_hmac('sha256', $remoteIp, app_secret());
        $attempts = $pdo->prepare('SELECT COUNT(*) FROM admin_login_attempts WHERE ip_hash = ? AND attempted_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE');
        $attempts->execute([$ipHash]);
        if ((int) $attempts->fetchColumn() >= 8) {
            $error = 'Za dużo prób logowania. Odczekaj 15 minut.';
        } else {
            $login = trim(post_string($_POST, 'username'));
            $password = post_string($_POST, 'password');
            $stmt = $pdo->prepare('SELECT id, username, password_hash FROM admins WHERE username = ? LIMIT 1');
            $stmt->execute([$login]);
            $admin = $stmt->fetch();
            $valid = $admin && password_verify($password, $admin['password_hash']);
            $pdo->prepare('INSERT INTO admin_login_attempts (ip_hash) VALUES (?)')->execute([$ipHash]);
            if ($valid) {
                session_regenerate_id(true);
                unset($_SESSION['member_id'], $_SESSION['member_last_activity'], $_SESSION['admin_impersonation']);
                $_SESSION['admin_id'] = (int) $admin['id'];
                $_SESSION['admin_name'] = $admin['username'];
                $_SESSION['admin_last_activity'] = time();
                $loginIp = normalize_ip_address($remoteIp);
                $loginUpdate = $pdo->prepare('UPDATE admins SET last_login_ip=?,last_login_at=UTC_TIMESTAMP() WHERE id=?');
                $loginUpdate->execute([$loginIp, (int) $admin['id']]);
                try {
                    record_admin_audit($pdo, 'login', 'admin', (int) $admin['id']);
                } catch (PDOException $exception) {
                    error_log('Hublist could not record admin login audit: ' . $exception->getMessage());
                }
                $pdo->prepare('DELETE FROM admin_login_attempts WHERE ip_hash = ?')->execute([$ipHash]);
                redirect('admin.php');
            }
            $memberStmt = $pdo->prepare("SELECT id,username,password_hash FROM users
                WHERE (username=? OR email=?) AND role='admin' AND status='approved' LIMIT 1");
            $memberStmt->execute([strtolower($login), strtolower($login)]);
            $memberAdmin = $memberStmt->fetch();
            if (is_array($memberAdmin) && password_verify($password, $memberAdmin['password_hash'])) {
                session_regenerate_id(true);
                unset($_SESSION['admin_id'], $_SESSION['admin_impersonation']);
                $_SESSION['member_id'] = (int) $memberAdmin['id'];
                $_SESSION['member_last_activity'] = time();
                $_SESSION['admin_name'] = $memberAdmin['username'];
                $_SESSION['admin_last_activity'] = time();
                $pdo->prepare('DELETE FROM admin_login_attempts WHERE ip_hash = ?')->execute([$ipHash]);
                try {
                    record_admin_audit($pdo, 'login', 'user', (int) $memberAdmin['id']);
                } catch (PDOException $exception) {
                    error_log('Hublist could not record member-admin login audit: ' . $exception->getMessage());
                }
                redirect('admin.php');
            }
            $error = 'Nieprawidłowy login lub hasło.';
        }
    } elseif ($action === 'stop_user_impersonation') {
        if (stop_admin_impersonation($pdo)) {
            $_SESSION['admin_flash'] = [
                'kind' => 'success',
                'message' => 'Zakończono impersonację i przywrócono konto administratora.',
            ];
            redirect('admin.php?tab=members');
        }
        $_SESSION['admin_flash'] = [
            'kind' => 'error',
            'message' => 'Nie można przywrócić administratora. Zaloguj się ponownie.',
        ];
        redirect('admin.php');
    } elseif ($action === 'logout') {
        require_admin();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'],
            ]);
        }
        session_destroy();
        redirect('admin.php');
    } else {
        require_admin();
        try {
            if ($action === 'create_winverli_hub') {
                require_once __DIR__ . '/winverli_orders_secure_lib.php';
                $password = post_string($_POST, 'master_password');
                $confirmation = post_string($_POST, 'master_password_confirm');
                unset($_POST['master_password'], $_POST['master_password_confirm']);
                try {
                    $userId = filter_var(post_string($_POST, 'user_id'), FILTER_VALIDATE_INT);
                    $name = trim(post_string($_POST, 'name'));
                    $requestId = post_string($_POST, 'order_request_id');
                    if ($userId === false || $userId < 1 || !hash_equals($password, $confirmation)) {
                        throw new InvalidArgumentException('Sprawdź użytkownika i powtórzenie hasła master.');
                    }
                    $config = wvo_config(wvh_config($pdo, app_config()));
                    if (!is_array($config) || !is_string($config['worker_id'] ?? null)
                        || !is_string($config['hub_server_host'] ?? null)) {
                        throw new DomainException('worker_unavailable');
                    }
                    $created = wvo_create_protected_order($pdo, $userId, $name, $requestId, $config['worker_id'], $password);
                    $notice = 'Zamówienie #' . (int) $created['id'] . ' dodano do kolejki workera. Instalacja nie jest jeszcze potwierdzona.';
                } catch (DomainException $exception) {
                    throw new InvalidArgumentException(match ($exception->getMessage()) {
                        'https_post_required' => 'Dodawanie huba wymaga HTTPS.',
                        'not_approved' => 'Wybierz zatwierdzone konto użytkownika.',
                        'limit_reached' => 'Użytkownik osiągnął limit zamówień. Zmień limit w ustawieniach WinVerliHub.',
                        'request_conflict' => 'To żądanie zostało już wykorzystane. Odśwież formularz.',
                        'worker_unavailable', 'encryption_unavailable' => 'Worker lub szyfrowanie zamówień są niedostępne.',
                        default => 'Nie można dodać huba. Sprawdź ustawienia i spróbuj ponownie.',
                    });
                } catch (InvalidArgumentException $exception) {
                    throw new InvalidArgumentException('Sprawdź użytkownika, nazwę huba i hasło master (6–256 znaków ASCII, bez | i $).');
                } catch (Throwable $exception) {
                    error_log('WinVerliHub administrator order creation failed');
                    throw new InvalidArgumentException('Nie można dodać huba: usługa lub baza jest niedostępna.');
                } finally {
                    unset($password, $confirmation, $config);
                }
            } elseif ($action === 'save_winverli_hosting') {
                if (!wvo_https($_SERVER)) {
                    throw new InvalidArgumentException('Zmiana hostingu wymaga HTTPS.');
                }
                $input = [
                    'orders_enabled' => post_string($_POST, 'orders_enabled') === '1',
                    'pairing_enabled' => post_string($_POST, 'pairing_enabled') === '1',
                    'worker_id' => trim(post_string($_POST, 'worker_id')),
                    'hub_server_host' => trim(post_string($_POST, 'hub_server_host')),
                    'orders_bearer' => trim(post_string($_POST, 'orders_bearer')),
                    'pairing_bearer' => trim(post_string($_POST, 'pairing_bearer')),
                ];
                unset($_POST['orders_bearer'], $_POST['pairing_bearer']);
                try {
                    wvh_save_config($pdo, app_config(), $input);
                } catch (DomainException $exception) {
                    throw new InvalidArgumentException($exception->getMessage());
                } finally {
                    unset($input);
                }
                $notice = 'Ustawienia hostingu zapisano.';
            } elseif ($action === 'save_winverli_port') {
                if (!wvo_https($_SERVER)) {
                    throw new InvalidArgumentException('Potwierdzenie portu wymaga HTTPS.');
                }
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                $port = filter_var(post_string($_POST, 'port'), FILTER_VALIDATE_INT);
                $confirmation = post_string($_POST, 'confirmation');
                if ($id === false || $port === false || !in_array($confirmation, ['confirmed', 'pending'], true)) {
                    throw new InvalidArgumentException('Nieprawidłowe zamówienie lub port.');
                }
                try {
                    wvh_set_port_confirmation($pdo, $id, $port, $confirmation === 'confirmed');
                } catch (DomainException $exception) {
                    throw new InvalidArgumentException($exception->getMessage());
                }
                $notice = 'Zapisano ręczne potwierdzenie portu. Nie jest ono testem dostępności.';
            } elseif ($action === 'close_winverli_recovery') {
                if (!wvo_https($_SERVER)) {
                    throw new InvalidArgumentException('Zamknięcie zgłoszenia wymaga HTTPS.');
                }
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if ($id === false) {
                    throw new InvalidArgumentException('Nieprawidłowe zgłoszenie.');
                }
                try {
                    wvh_close_recovery_request($pdo, $id);
                } catch (DomainException $exception) {
                    throw new InvalidArgumentException($exception->getMessage());
                }
                $notice = 'Zgłoszenie odzyskania zamknięto.';
            } elseif ($action === 'impersonate_member') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if ($id === false || $id === null || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator użytkownika.');
                }
                start_admin_impersonation($pdo, $id);
                redirect('account.php');
            } elseif ($action === 'manual_ping_address') {
                require_once __DIR__ . '/pinger.php';
                $address = trim(post_string($_POST, 'ping_address'));
                if ($address === '' || strlen($address) > 512) {
                    throw new InvalidArgumentException('Wpisz adres huba o długości do 512 znaków.');
                }
                $parts = parse_url($address);
                $protocols = [
                    'nmdc' => 'NMDC',
                    'nmdcs' => 'NMDCS',
                    'adc' => 'ADC',
                    'adcs' => 'ADCS',
                    'dchub' => 'DCHUB',
                ];
                $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
                $host = is_array($parts) ? trim((string) ($parts['host'] ?? ''), '[]') : '';
                $port = is_array($parts) ? filter_var($parts['port'] ?? null, FILTER_VALIDATE_INT) : false;
                if (!isset($protocols[$scheme]) || $host === '' || $port === false || $port < 1 || $port > 65535
                    || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
                    || isset($parts['path']) && $parts['path'] !== '') {
                    throw new InvalidArgumentException('Podaj pełny adres z protokołem i portem, np. nmdcs://hub.example:411.');
                }
                if (filter_var($host, FILTER_VALIDATE_IP) === false
                    && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                    throw new InvalidArgumentException('Adres musi zawierać poprawną nazwę hosta lub publiczny adres IP.');
                }

                set_time_limit(75);
                $pingerSettings = $pdo->query("SELECT setting_key,setting_value FROM app_settings WHERE setting_key IN
                    ('pinger_nick','pinger_description','pinger_version','pinger_email',
                     'pinger_connection','pinger_presence_seconds','pinger_tag_client','pinger_tag_version',
                     'pinger_tag_mode','pinger_tag_hubs','pinger_tag_slots')")->fetchAll(PDO::FETCH_KEY_PAIR);
                $nick = sanitize_nmdc_nick((string) ($pingerSettings['pinger_nick'] ?? 'Hublist-Pinger'));
                if (!valid_nmdc_nick($nick, 3)) {
                    $nick = 'Hublist-Pinger';
                }
                $presenceSeconds = filter_var(
                    $pingerSettings['pinger_presence_seconds'] ?? '10',
                    FILTER_VALIDATE_INT
                );
                if ($presenceSeconds === false || $presenceSeconds < 1 || $presenceSeconds > 60) {
                    $presenceSeconds = 10;
                }
                $profile = [
                    'description' => sanitize_nmdc_profile_field((string) ($pingerSettings['pinger_description'] ?? 'Hublist pinger')),
                    'password' => '',
                    'version' => sanitize_nmdc_profile_field((string) ($pingerSettings['pinger_version'] ?? '1,0091')),
                    'email' => sanitize_nmdc_profile_field((string) ($pingerSettings['pinger_email'] ?? '')),
                    'connection' => sanitize_nmdc_profile_field((string) ($pingerSettings['pinger_connection'] ?? 'DSL')),
                    'nmdc_tag' => nmdc_client_tag($pingerSettings),
                    'presence_seconds' => $presenceSeconds,
                    'reported_share_bytes' => random_pinger_share_bytes(),
                ];
                $pingHub = [
                    'protocol' => $protocols[$scheme],
                    'host' => $host,
                    'port' => $port,
                    'connect_ms' => null,
                    'tls_trusted_fingerprint' => null,
                ];
                $pingResult = ping_one_hub_with_protocol($pingHub, $nick, $profile);
                $manualPingResult = [
                    'address' => $address,
                    'protocol' => $protocols[$scheme],
                    'status' => (string) ($pingResult['status'] ?? ''),
                    'error' => is_string($pingResult['error'] ?? null) ? $pingResult['error'] : '',
                    'hub_name' => is_string($pingResult['hub_name'] ?? null) ? $pingResult['hub_name'] : '',
                    'online_users' => $pingResult['online_users'] ?? null,
                    'shared_bytes' => $pingResult['shared_bytes'] ?? null,
                    'operators_online' => $pingResult['operators_online'] ?? null,
                    'ping_ms' => $pingResult['ping_ms'] ?? null,
                    'connect_ms' => $pingResult['connect_ms'] ?? null,
                    'tls_cert_valid' => $pingResult['tls_cert_valid'] ?? null,
                    'tls_cert_expires' => $pingResult['tls_cert_expires'] ?? null,
                ];
                $measuredUsers = isset($pingResult['online_users']) && is_numeric($pingResult['online_users'])
                    ? max(0, (int) $pingResult['online_users']) : null;
                $measuredShare = isset($pingResult['shared_bytes']) && is_numeric($pingResult['shared_bytes'])
                    ? max(0, (int) $pingResult['shared_bytes']) : null;
                $measuredOperators = isset($pingResult['operators_online']) && is_numeric($pingResult['operators_online'])
                    ? max(0, (int) $pingResult['operators_online']) : null;
                $pdo->exec('DELETE FROM admin_quick_ping_events
                    WHERE checked_at < UTC_TIMESTAMP() - INTERVAL 24 HOUR');
                $saveQuickPing = $pdo->prepare(
                    'INSERT INTO admin_quick_ping_events
                        (protocol,host,port,hub_name,ping_status,ping_error,ping_ms,connect_ms,
                         online_users,shared_bytes,operators_online,checked_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())'
                );
                $saveQuickPing->execute([
                    $protocols[$scheme], $host, $port,
                    $manualPingResult['hub_name'] !== '' ? $manualPingResult['hub_name'] : null,
                    $manualPingResult['status'], $manualPingResult['error'] ?: null,
                    $manualPingResult['ping_ms'], $manualPingResult['connect_ms'],
                    $manualPingResult['status'] === 'online' ? $measuredUsers : null,
                    $manualPingResult['status'] === 'online' ? $measuredShare : null,
                    $manualPingResult['status'] === 'online' ? $measuredOperators : null,
                ]);
                $quickPingEventId = (int) $pdo->lastInsertId();
                $matchedHubStmt = $pdo->prepare(
                    "SELECT h.id FROM hubs h
                     LEFT JOIN hub_endpoints endpoint ON endpoint.hub_id=h.id
                     WHERE h.status IN ('pending','approved')
                       AND (
                           (h.protocol=? AND LOWER(TRIM(TRAILING '.' FROM TRIM(h.host)))
                               =LOWER(TRIM(TRAILING '.' FROM TRIM(?))) AND h.port=?)
                           OR (endpoint.protocol=? AND LOWER(TRIM(TRAILING '.' FROM TRIM(endpoint.host)))
                               =LOWER(TRIM(TRAILING '.' FROM TRIM(?))) AND endpoint.port=?)
                       )
                     ORDER BY h.id DESC LIMIT 1"
                );
                $matchedHubStmt->execute([
                    $protocols[$scheme], $host, $port,
                    $protocols[$scheme], $host, $port,
                ]);
                $matchedHubId = $matchedHubStmt->fetchColumn();
                if ($matchedHubId !== false) {
                    $pdo->prepare('UPDATE admin_quick_ping_events SET hub_id=? WHERE id=?')
                        ->execute([(int) $matchedHubId, $quickPingEventId]);
                    $pdo->beginTransaction();
                    try {
                        $updateHub = $pdo->prepare(
                            'UPDATE hubs SET pinger_status=?,pinger_error=?,ping_ms=?,connect_ms=?,
                                last_ping_at=UTC_TIMESTAMP(),last_ping_source="admin_quick",
                                tls_cert_valid=?,tls_cert_expires=?,
                                hub_name=COALESCE(?,hub_name),hub_topic=COALESCE(?,hub_topic),
                                online_users=IF(?="online",?,online_users),
                                shared_bytes=IF(?="online",?,shared_bytes),
                                operators_online=IF(?="online",?,operators_online)
                             WHERE id=?'
                        );
                        $updateHub->execute([
                            $manualPingResult['status'], $manualPingResult['error'] ?: null,
                            $manualPingResult['ping_ms'], $manualPingResult['connect_ms'],
                            $manualPingResult['tls_cert_valid'], $manualPingResult['tls_cert_expires'],
                            $pingResult['hub_name'] ?? null, $pingResult['hub_topic'] ?? null,
                            $manualPingResult['status'], $measuredUsers,
                            $manualPingResult['status'], $measuredShare,
                            $manualPingResult['status'], $measuredOperators, (int) $matchedHubId,
                        ]);
                        $history = $pdo->prepare(
                            'INSERT INTO ping_history (hub_id,source,is_online,ping_ms,connect_ms,
                                tls_cert_valid,tls_cert_expires,online_users,shared_bytes,operators_online)
                             VALUES (?,"admin_quick",?,?,?,?,?,?,?,?)'
                        );
                        $history->execute([
                            (int) $matchedHubId, $manualPingResult['status'] === 'online' ? 1 : 0,
                            $manualPingResult['ping_ms'], $manualPingResult['connect_ms'],
                            $manualPingResult['tls_cert_valid'], $manualPingResult['tls_cert_expires'],
                            $manualPingResult['status'] === 'online' ? $measuredUsers : null,
                            $manualPingResult['status'] === 'online' ? $measuredShare : null,
                            $manualPingResult['status'] === 'online' ? $measuredOperators : null,
                        ]);
                        $pdo->commit();
                    } catch (Throwable $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $exception;
                    }
                    $notice = 'Jednorazowy ping zakończony: ' . ping_status_text($manualPingResult['status'])
                        . '. Zaktualizowano też statystyki huba w katalogu.';
                } else {
                    $notice = 'Jednorazowy ping zakończony: ' . ping_status_text($manualPingResult['status'])
                        . '. Wynik będzie widoczny na liście najnowszych zgłoszeń przez 24 godziny.';
                }
            } elseif ($action === 'delete_ping_review_event') {
                $eventId = filter_var(post_string($_POST, 'event_id'), FILTER_VALIDATE_INT);
                $eventSource = post_string($_POST, 'event_source');
                $eventTables = [
                    'admin_quick' => 'admin_quick_ping_events',
                    'website_quick' => 'website_quick_ping_events',
                ];
                if ($eventId === false || $eventId < 1 || !isset($eventTables[$eventSource])) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator pomiaru do usunięcia.');
                }
                $deleteEvent = $pdo->prepare(
                    'DELETE FROM ' . $eventTables[$eventSource] . ' WHERE id=? AND checked_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR'
                );
                $deleteEvent->execute([$eventId]);
                if ($deleteEvent->rowCount() !== 1) {
                    throw new InvalidArgumentException('Nie znaleziono aktywnego pomiaru do usunięcia.');
                }
                $notice = 'Tymczasowy wpis pomiaru usunięto z listy do weryfikacji. Rekord huba w katalogu nie został zmieniony.';
            } elseif ($action === 'exclude_global_hub') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if ($id === false || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator huba globalnego.');
                }
                $hubStmt = $pdo->prepare('SELECT protocol,host,port FROM global_hubs WHERE id=?');
                $hubStmt->execute([$id]);
                $globalHub = $hubStmt->fetch();
                if (!is_array($globalHub)) {
                    throw new InvalidArgumentException('Nie znaleziono huba na liście globalnej.');
                }
                $exclude = $pdo->prepare(
                    'INSERT IGNORE INTO global_hub_admin_exclusions (protocol,host,port) VALUES (?,?,?)'
                );
                $exclude->execute([$globalHub['protocol'], $globalHub['host'], (int) $globalHub['port']]);
                $notice = 'Hub ukryto na liście globalnej i polskich hubów. Dane synchronizacji pozostają zachowane.';
                $returnPage = filter_var(post_string($_POST, 'page') ?: '1', FILTER_VALIDATE_INT);
                $returnPage = $returnPage === false ? 1 : max(1, min(100000, $returnPage));
                $returnUrl = 'global_hublist.php' . (post_string($_POST, 'polish') === '1' ? '?polish=1' : '');
                if ($returnPage > 1) {
                    $returnUrl .= (str_contains($returnUrl, '?') ? '&' : '?') . 'page=' . $returnPage;
                }
                $returnUrl .= (str_contains($returnUrl, '?') ? '&' : '?') . 'removed=1';
                redirect($returnUrl);
            } elseif ($action === 'approve_hub') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator huba.');
                }
                $stmt = $pdo->prepare("UPDATE hubs SET status='approved', verified_at=UTC_TIMESTAMP() WHERE id=? AND status='pending'");
                $stmt->execute([$id]);
                $notice = $stmt->rowCount() ? 'Hub zatwierdzony.' : 'Nie znaleziono zgłoszenia oczekującego.';
            } elseif ($action === 'reject_hub') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator zgłoszenia.');
                }
                $stmt = $pdo->prepare("UPDATE hubs SET status='rejected' WHERE id=? AND status='pending'");
                $stmt->execute([$id]);
                $notice = 'Zgłoszenie odrzucone.';
            } elseif ($action === 'bulk_approve_hubs' || $action === 'bulk_reject_hubs') {
                $selectedIds = $_POST['selected_ids'] ?? [];
                if (!is_array($selectedIds)) {
                    throw new InvalidArgumentException('Zaznacz przynajmniej jedno zgłoszenie.');
                }
                $ids = [];
                foreach ($selectedIds as $selectedId) {
                    if (!is_string($selectedId) || filter_var($selectedId, FILTER_VALIDATE_INT) === false
                        || (int) $selectedId < 1) {
                        throw new InvalidArgumentException('Lista zaznaczonych zgłoszeń jest nieprawidłowa.');
                    }
                    $ids[] = (int) $selectedId;
                }
                $ids = array_values(array_unique($ids));
                if ($ids === [] || count($ids) > 100) {
                    throw new InvalidArgumentException('Zaznacz od 1 do 100 zgłoszeń.');
                }
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                if ($action === 'bulk_approve_hubs') {
                    $stmt = $pdo->prepare("UPDATE hubs SET status='approved',verified_at=UTC_TIMESTAMP()
                        WHERE status='pending' AND id IN ($placeholders)");
                    $stmt->execute($ids);
                    $notice = 'Zatwierdzono zgłoszeń: ' . $stmt->rowCount() . '.';
                } else {
                    $stmt = $pdo->prepare("UPDATE hubs SET status='rejected'
                        WHERE status='pending' AND id IN ($placeholders)");
                    $stmt->execute($ids);
                    $notice = 'Odrzucono zgłoszeń: ' . $stmt->rowCount() . '.';
                }
            } elseif ($action === 'delete_hub' || $action === 'delete_pending_hub') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator huba.');
                }
                $endpointRows = $pdo->prepare(
                    'SELECT protocol,host,port FROM hubs WHERE id=?
                     UNION SELECT e.protocol,e.host,e.port FROM hub_endpoints e WHERE e.hub_id=?'
                );
                $endpointRows->execute([$id, $id]);
                $endpointKeys = array_map('observed_hub_endpoint_key', $endpointRows->fetchAll());
                $pdo->beginTransaction();
                try {
                    delete_hub_ping_review_events($pdo, $id);
                    $stmt = $pdo->prepare("DELETE FROM hubs WHERE id=?");
                    $stmt->execute([$id]);
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
                delete_orphaned_observed_hub_ip_history($pdo, $endpointKeys);
                $notice = 'Hub usunięty.';
            } elseif (in_array($action, ['clear_local_hubs', 'clear_global_hubs', 'clear_all_hub_lists'], true)) {
                $confirmationText = match ($action) {
                    'clear_local_hubs' => 'USUN LOKALNE HUBY',
                    'clear_global_hubs' => 'USUN HUBLISTGLOBAL',
                    default => 'USUN WSZYSTKIE LISTY',
                };
                if (post_string($_POST, 'confirmation') !== $confirmationText) {
                    throw new InvalidArgumentException('Wpisz dokładnie ' . $confirmationText . ', aby potwierdzić czyszczenie.');
                }
                $pdo->beginTransaction();
                try {
                    $localCount = 0;
                    $globalCount = 0;
                    if (in_array($action, ['clear_local_hubs', 'clear_all_hub_lists'], true)) {
                        $localCount = (int) $pdo->query('SELECT COUNT(*) FROM hubs')->fetchColumn();
                        $endpointRows = $pdo->query(
                            'SELECT id,protocol,host,port FROM hubs
                             UNION
                             SELECT h.id,e.protocol,e.host,e.port FROM hub_endpoints e
                             JOIN hubs h ON h.id=e.hub_id'
                        )->fetchAll();
                        $endpointKeys = [];
                        $hubIds = [];
                        foreach ($endpointRows as $endpointRow) {
                            $hubIds[] = (int) $endpointRow['id'];
                            $endpointKeys[] = hash('sha256', strtoupper(trim((string) $endpointRow['protocol'])) . "\0"
                                . strtolower(rtrim(trim((string) $endpointRow['host']), '.')) . "\0"
                                . (int) $endpointRow['port']);
                        }
                        foreach (array_unique($hubIds) as $hubId) {
                            delete_hub_ping_review_events($pdo, $hubId);
                        }
                        $pdo->exec('DELETE FROM admin_quick_ping_events WHERE hub_id IS NOT NULL');
                        $pdo->exec('DELETE FROM website_quick_ping_events');
                        $pdo->exec('DELETE FROM hubs');
                        $deleteSnapshot = $pdo->prepare('DELETE FROM observed_hub_snapshots WHERE endpoint_key=?');
                        foreach (array_unique($endpointKeys) as $endpointKey) {
                            $deleteSnapshot->execute([$endpointKey]);
                        }
                        delete_orphaned_observed_hub_ip_history($pdo, $endpointKeys);
                    }
                    if (in_array($action, ['clear_global_hubs', 'clear_all_hub_lists'], true)) {
                        $globalCount = (int) $pdo->query('SELECT COUNT(*) FROM global_hubs')->fetchColumn();
                        $globalEndpoints = $pdo->query('SELECT protocol,host,port FROM global_hubs')->fetchAll();
                        $deleteSnapshot = $pdo->prepare('DELETE FROM observed_hub_snapshots WHERE endpoint_key=?');
                        $globalEndpointKeys = [];
                        foreach ($globalEndpoints as $endpointRow) {
                            $endpointKey = observed_hub_endpoint_key($endpointRow);
                            $globalEndpointKeys[] = $endpointKey;
                            $deleteSnapshot->execute([$endpointKey]);
                        }
                        $pdo->exec('DELETE FROM global_hubs');
                        delete_orphaned_observed_hub_ip_history($pdo, $globalEndpointKeys);
                    }
                    if ($action === 'clear_all_hub_lists') {
                        $pdo->exec('DELETE FROM observed_hub_snapshots');
                        $pdo->exec('DELETE FROM observed_hub_ip_history');
                    }
                    $pdo->commit();
                    $notice = match ($action) {
                        'clear_local_hubs' => 'Wyczyszczono lokalną listę (' . $localCount . ' hubów); usunięto też powiązane dane i bieżące migawki użytkowników.',
                        'clear_global_hubs' => 'Wyczyszczono HubListGlobal i polską listę (' . $globalCount . ' hubów); konfiguracje źródeł pozostały.',
                        default => 'Wyczyszczono wszystkie listy: lokalne (' . $localCount . ') oraz HubListGlobal i polską (' . $globalCount . '). Konfiguracje źródeł, konta i ustawienia pozostały.',
                    };
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
            } elseif (in_array($action, ['queue_hub_ping', 'queue_all_hub_pings'], true)) {
                throw new InvalidArgumentException('Kolejkowanie pomiarów zostało wyłączone. Pinger mierzy huby zgodnie z interwałem.');
            } elseif ($action === 'issue_owner_code') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator huba.');
                }
                $ownerToken = bin2hex(random_bytes(32));
                $stmt = $pdo->prepare("UPDATE hubs SET owner_token_hash=?,owner_ping_at=NULL WHERE id=? AND status<>'rejected'");
                $stmt->execute([hash('sha256', $ownerToken), $id]);
                if ($stmt->rowCount() !== 1) {
                    throw new InvalidArgumentException('Nie znaleziono aktywnego huba do wygenerowania kodu.');
                }
                $notice = 'Nowy prywatny kod właściciela dla huba #' . $id . ': ' . $ownerToken . ' — skopiuj go i przekaż właścicielowi bezpiecznym kanałem. Kod nie będzie ponownie wyświetlony.';
            } elseif ($action === 'trust_hub_certificate') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator huba.');
                }
                $certificateStmt = $pdo->prepare(
                    "SELECT protocol,tls_fingerprint,pinger_status,pinger_error,last_ping_at FROM hubs
                     WHERE id=? AND protocol IN ('ADCS','NMDCS')"
                );
                $certificateStmt->execute([$id]);
                $certificate = $certificateStmt->fetch();
                $fingerprint = is_array($certificate) ? strtolower((string) ($certificate['tls_fingerprint'] ?? '')) : '';
                if (!is_array($certificate) || !preg_match('/^[a-f0-9]{64}$/', $fingerprint)) {
                    throw new InvalidArgumentException('Brak odczytanego certyfikatu TLS dla tego huba. Najpierw uruchom jego pingowanie.');
                }
                $lastPingAt = (string) ($certificate['last_ping_at'] ?? '');
                $lastPingTimestamp = $lastPingAt !== '' ? strtotime($lastPingAt . ' UTC') : false;
                $trustableMeasurement = $lastPingTimestamp !== false
                    && $lastPingTimestamp >= time() - 86400;
                if (!$trustableMeasurement) {
                    throw new InvalidArgumentException('Certyfikat można zatwierdzić tylko wtedy, gdy jego odcisk został odczytany w pomiarze z ostatnich 24 godzin. Ponownie uruchom pomiar TLS tego huba i spróbuj jeszcze raz.');
                }
                $trustStmt = $pdo->prepare(
                    'UPDATE hubs SET tls_trusted_fingerprint=?,tls_cert_valid=NULL WHERE id=? AND tls_fingerprint=?'
                );
                $trustStmt->execute([$fingerprint, $id, $fingerprint]);
                if ($trustStmt->rowCount() === 0) {
                    $currentStmt = $pdo->prepare('SELECT tls_fingerprint,tls_trusted_fingerprint FROM hubs WHERE id=?');
                    $currentStmt->execute([$id]);
                    $current = $currentStmt->fetch();
                    if (!is_array($current)
                        || !hash_equals($fingerprint, strtolower((string) $current['tls_fingerprint']))
                        || !hash_equals($fingerprint, strtolower((string) $current['tls_trusted_fingerprint']))) {
                        throw new RuntimeException('Certyfikat huba zmienił się w czasie zatwierdzania. Odśwież pomiar i spróbuj ponownie.');
                    }
                }
                $notice = 'Zaufano odciskowi bieżącego certyfikatu tego huba. Pinger uwzględni zmianę przy następnym pomiarze.';
            } elseif ($action === 'untrust_hub_certificate') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator huba.');
                }
                $trustStmt = $pdo->prepare(
                    "UPDATE hubs SET tls_trusted_fingerprint=NULL,tls_cert_valid=0
                     WHERE id=? AND protocol IN ('ADCS','NMDCS')"
                );
                $trustStmt->execute([$id]);
                if ($trustStmt->rowCount() === 0) {
                    throw new InvalidArgumentException('Nie znaleziono huba TLS do cofnięcia zaufania.');
                }
                $notice = 'Cofnięto ręczne zaufanie do certyfikatu huba. Zmiana zostanie uwzględniona przy następnym pomiarze.';
            } elseif ($action === 'save_hub') {
                $hub = normalize_hub_input($_POST);
                $pingerNick = normalize_admin_hub_pinger_nick(post_string($_POST, 'pinger_nick'));
                $endpoints = normalize_hub_endpoints($_POST, $hub);
                $hubInfo = normalize_admin_hub_info($_POST);
                $id = filter_var(post_string($_POST, 'id') ?: '0', FILTER_VALIDATE_INT);
                if ($id === false) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator huba.');
                }
                $uploadedHubSoftwareIconPath = save_hub_software_icon_upload('software_icon');
                $removeSoftwareIcon = post_string($_POST, 'remove_software_icon') === '1';
                $protocolProbeEnabled = post_string($_POST, 'protocol_probe_enabled') === '1' ? 1 : 0;
                $status = post_string($_POST, 'status') === 'approved' ? 'approved' : 'pending';
                if ($id) {
                    $existingStmt = $pdo->prepare('SELECT protocol,host,port,software_icon_path,protocol_probe_enabled FROM hubs WHERE id=?');
                    $existingStmt->execute([$id]);
                    $existing = $existingStmt->fetch();
                    if (!$existing) {
                        throw new InvalidArgumentException('Nie znaleziono huba do edycji.');
                    }
                    $softwareIconPath = $uploadedHubSoftwareIconPath
                        ?? ($removeSoftwareIcon ? null : hub_software_image_path($existing['software_icon_path']));
                    $endpointChanged = $existing['protocol'] !== $hub['protocol']
                        || $existing['host'] !== $hub['host']
                        || (int) $existing['port'] !== $hub['port'];
                    $currentEndpointsQuery = $pdo->prepare('SELECT protocol,host,port FROM hub_endpoints WHERE hub_id=? ORDER BY sort_order,id');
                    $currentEndpointsQuery->execute([$id]);
                    $endpointKey = static function (array $endpoint): string {
                        return strtoupper((string) $endpoint['protocol']) . '|'
                            . strtolower((string) $endpoint['host']) . '|' . (int) $endpoint['port'];
                    };
                    $probeEndpointsChanged = array_map($endpointKey, $currentEndpointsQuery->fetchAll())
                        !== array_map($endpointKey, $endpoints);
                    $probeSettingChanged = (int) $existing['protocol_probe_enabled'] !== $protocolProbeEnabled;
                    $resetPing = $endpointChanged
                        ? ',pinger_status=NULL,pinger_error=NULL,ping_ms=NULL,last_ping_at=NULL,tls_cert_valid=NULL,tls_cert_expires=NULL,tls_cert_issuer=NULL,tls_fingerprint=NULL,tls_trusted_fingerprint=NULL,hub_name=NULL,hub_topic=NULL,online_users=NULL,shared_bytes=NULL,operators_online=NULL,hub_extra_port=NULL'
                        : '';
                    $pdo->beginTransaction();
                    try {
                        $stmt = $pdo->prepare('UPDATE hubs SET name=?,protocol=?,host=?,port=?,country=?,country_source=IF(? IS NULL,NULL,"manual"),country_ip=NULL,description=?,software=?,software_icon_path=?,website=?,icon_url=?,protocol_probe_enabled=?,pinger_nick=?,status=?,verified_at=IF(?="approved",COALESCE(verified_at,UTC_TIMESTAMP()),NULL),hub_info_manual=?,hub_server_description=?,hub_max_users=?,hub_min_share=?,hub_min_slots=?,hub_max_hubs=?,hub_server_version=?,hub_owner=?,hub_category=?,hub_encoding=?,hub_advertised_host=?' . $resetPing . ' WHERE id=?');
                        $stmt->execute([
                            $hub['name'], $hub['protocol'], $hub['host'], $hub['port'], $hub['country'], $hub['country'],
                            $hub['description'], $hub['software'], $softwareIconPath, $hub['website'], $hub['icon_url'],
                            $protocolProbeEnabled, $pingerNick, $status, $status,
                            $hubInfo['manual'], $hubInfo['server_description'], $hubInfo['max_users'], $hubInfo['min_share'],
                            $hubInfo['min_slots'], $hubInfo['max_hubs'], $hubInfo['server_version'], $hubInfo['owner'],
                            $hubInfo['category'], $hubInfo['encoding'], $hubInfo['advertised_host'], $id,
                        ]);
                        save_hub_endpoints($pdo, $id, $endpoints);
                        if ($probeEndpointsChanged || $probeSettingChanged) {
                            $pdo->prepare('DELETE FROM hub_endpoint_checks WHERE hub_id=?')->execute([$id]);
                        }
                        $pdo->commit();
                    } catch (Throwable $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $exception;
                    }
                    if ($existing['software_icon_path'] !== $softwareIconPath) {
                        delete_hub_software_icon($existing['software_icon_path']);
                    }
                    $uploadedHubSoftwareIconPath = null;
                    $notice = 'Dane huba zaktualizowane.';
                } else {
                    $softwareIconPath = $uploadedHubSoftwareIconPath;
                    $countrySource = 'manual';
                    $countryIp = null;
                    if ($hub['country'] === null) {
                        try {
                            $location = hub_country_from_host($hub['host']);
                            $hub['country'] = $location['country'];
                            $countryIp = $location['ip'];
                            $countrySource = 'ip';
                        } catch (Throwable $exception) {
                            error_log('Hublist country lookup failed: ' . $exception->getMessage());
                            throw new InvalidArgumentException('Nie udało się ustalić kraju po IP huba. Spróbuj ponownie lub podaj kod kraju ręcznie.');
                        }
                    }
                    $pdo->beginTransaction();
                    try {
                        $stmt = $pdo->prepare('INSERT INTO hubs (name,protocol,host,port,country,country_source,country_ip,description,software,software_icon_path,website,icon_url,protocol_probe_enabled,pinger_nick,submission_source,status,verified_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?, "admin", ?,IF(?="approved",UTC_TIMESTAMP(),NULL))');
                        $stmt->execute([
                            $hub['name'], $hub['protocol'], $hub['host'], $hub['port'], $hub['country'], $countrySource, $countryIp,
                            $hub['description'], $hub['software'], $softwareIconPath, $hub['website'], $hub['icon_url'],
                            $protocolProbeEnabled, $pingerNick, $status, $status,
                        ]);
                        $id = (int) $pdo->lastInsertId();
                        $infoUpdate = $pdo->prepare('UPDATE hubs SET hub_info_manual=?,hub_server_description=?,hub_max_users=?,
                            hub_min_share=?,hub_min_slots=?,hub_max_hubs=?,hub_server_version=?,hub_owner=?,hub_category=?,
                            hub_encoding=?,hub_advertised_host=? WHERE id=?');
                        $infoUpdate->execute([
                            $hubInfo['manual'], $hubInfo['server_description'], $hubInfo['max_users'], $hubInfo['min_share'],
                            $hubInfo['min_slots'], $hubInfo['max_hubs'], $hubInfo['server_version'], $hubInfo['owner'],
                            $hubInfo['category'], $hubInfo['encoding'], $hubInfo['advertised_host'], $id,
                        ]);
                        save_hub_endpoints($pdo, $id, $endpoints);
                        $pdo->commit();
                    } catch (Throwable $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $exception;
                    }
                    $uploadedHubSoftwareIconPath = null;
                    $notice = 'Hub dodany.';
                }
            } elseif ($action === 'approve_download_submission' || $action === 'reject_download_submission') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator zgłoszenia programu.');
                }
                $submissionStmt = $pdo->prepare("SELECT file_key,icon_path,screenshot_path FROM downloads
                    WHERE id=? AND moderation_status='pending'");
                $submissionStmt->execute([$id]);
                $submission = $submissionStmt->fetch();
                if (!$submission) {
                    throw new InvalidArgumentException('Nie znaleziono oczekującego zgłoszenia programu.');
                }
                if ($action === 'approve_download_submission') {
                    if (is_string($submission['file_key'])) {
                        if (!preg_match('/^[a-f0-9]{32}$/', $submission['file_key'])) {
                            throw new InvalidArgumentException('Nie można zatwierdzić wpisu: nieprawidłowy klucz pliku.');
                        }
                        $filePath = download_storage_directory() . DIRECTORY_SEPARATOR . $submission['file_key'] . '.blob';
                        if (!is_file($filePath) || is_link($filePath) || !is_readable($filePath)) {
                            throw new InvalidArgumentException('Nie można zatwierdzić wpisu: przesłany plik jest niedostępny.');
                        }
                    }
                    $stmt = $pdo->prepare("UPDATE downloads SET moderation_status='approved',submitter_ip_hash=NULL WHERE id=? AND moderation_status='pending'");
                    $stmt->execute([$id]);
                    $notice = 'Zgłoszenie programu zatwierdzone i opublikowane.';
                } else {
                    $stmt = $pdo->prepare("UPDATE downloads SET moderation_status='rejected',file_key=NULL,original_filename=NULL,file_size=NULL,file_sha256=NULL,icon_path=NULL,screenshot_path=NULL WHERE id=? AND moderation_status='pending'");
                    $stmt->execute([$id]);
                    delete_catalog_file($submission['file_key']);
                    delete_catalog_image($submission['icon_path']);
                    delete_catalog_image($submission['screenshot_path']);
                    $notice = 'Zgłoszenie odrzucone, przesłany plik i grafiki usunięto.';
                }
            } elseif ($action === 'approve_member' || $action === 'suspend_member' || $action === 'restore_member') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator użytkownika.');
                }
                if ($action === 'suspend_member' && !isset($_SESSION['admin_id'])
                    && (int) ($_SESSION['member_id'] ?? 0) === $id) {
                    throw new InvalidArgumentException('Nie możesz zawiesić własnego konta administratora.');
                }
                $status = match ($action) {
                    'approve_member' => 'approved',
                    'suspend_member' => 'suspended',
                    default => 'approved',
                };
                $stmt = $pdo->prepare('UPDATE users SET status=?,approved_at=IF(?=\'approved\',COALESCE(approved_at,UTC_TIMESTAMP()),approved_at) WHERE id=?');
                $stmt->execute([$status, $status, $id]);
                $notice = $stmt->rowCount() ? 'Status konta użytkownika został zmieniony.' : 'Konto już ma wybrany status albo nie istnieje.';
            } elseif ($action === 'save_member') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                $username = strtolower(trim(post_string($_POST, 'username')));
                $email = strtolower(trim(post_string($_POST, 'email')));
                $displayName = trim(post_string($_POST, 'display_name'));
                $role = post_string($_POST, 'role');
                $status = post_string($_POST, 'status');
                $newPassword = post_string($_POST, 'new_password');
                $nameLength = utf8_length($displayName);
                if (!$id || $id < 1 || !valid_member_username($username)
                    || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254
                    || $nameLength === null || $nameLength < 2 || $nameLength > 60
                    || !in_array($role, ['user', 'admin'], true)
                    || !in_array($status, ['pending', 'approved', 'suspended'], true)
                    || ($newPassword !== '' && (strlen($newPassword) < 12 || strlen($newPassword) > 4096))) {
                    throw new InvalidArgumentException('Sprawdź login, e-mail, nazwę, rolę, status i długość nowego hasła (minimum 12 znaków).');
                }
                $memberStmt = $pdo->prepare('SELECT id,role,status FROM users WHERE id=?');
                $memberStmt->execute([$id]);
                $existingMember = $memberStmt->fetch();
                if (!is_array($existingMember)) {
                    throw new InvalidArgumentException('Nie znaleziono użytkownika.');
                }
                $isSelf = !isset($_SESSION['admin_id']) && (int) ($_SESSION['member_id'] ?? 0) === $id;
                if ($isSelf && ($role !== 'admin' || $status !== 'approved')) {
                    throw new InvalidArgumentException('Nie możesz odebrać sobie roli administratora ani zawiesić własnego konta.');
                }
                if ($role === 'admin' && $status !== 'approved') {
                    throw new InvalidArgumentException('Rola administratora wymaga zatwierdzonego konta.');
                }
                $otherAdmins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND status='approved' AND id<>{$id}")->fetchColumn();
                if ($existingMember['role'] === 'admin' && $existingMember['status'] === 'approved'
                    && ($role !== 'admin' || $status !== 'approved') && $otherAdmins === 0) {
                    throw new InvalidArgumentException('Nie można odebrać roli ostatniemu administratorowi kont użytkowników.');
                }
                $params = [$username, $email, $displayName, $role, $status, $status === 'approved' ? 1 : 0];
                $sql = "UPDATE users SET username=?,email=?,display_name=?,role=?,status=?,
                    approved_at=IF(?=1,COALESCE(approved_at,UTC_TIMESTAMP()),approved_at)";
                if ($newPassword !== '') {
                    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
                    if (!is_string($passwordHash)) {
                        throw new RuntimeException('Nie udało się zabezpieczyć nowego hasła użytkownika.');
                    }
                    $sql .= ',password_hash=?';
                    $params[] = $passwordHash;
                }
                $sql .= ' WHERE id=?';
                $params[] = $id;
                try {
                    $pdo->prepare($sql)->execute($params);
                } catch (PDOException $exception) {
                    if ((string) $exception->getCode() === '23000') {
                        throw new InvalidArgumentException('Podany login lub adres e-mail jest już przypisany do innego konta.');
                    }
                    throw $exception;
                }
                $notice = 'Dane konta użytkownika zostały zapisane.';
            } elseif ($action === 'delete_member_review') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator opinii.');
                }
                $stmt = $pdo->prepare('DELETE FROM hub_reviews WHERE id=?');
                $stmt->execute([$id]);
                $notice = $stmt->rowCount() ? 'Opinia została usunięta.' : 'Nie znaleziono opinii.';
            } elseif ($action === 'save_download') {
                $id = filter_var(post_string($_POST, 'id') ?: '0', FILTER_VALIDATE_INT);
                $category = post_string($_POST, 'category');
                $name = trim(post_string($_POST, 'name'));
                $version = trim(post_string($_POST, 'version'));
                $description = trim(post_string($_POST, 'description'));
                $website = trim(post_string($_POST, 'website'));
                $platform = trim(post_string($_POST, 'platform'));
                $order = filter_var(post_string($_POST, 'sort_order') ?: '0', FILTER_VALIDATE_INT);
                $nameLength = utf8_length($name);
                $versionLength = utf8_length($version);
                $descriptionLength = utf8_length($description);
                $websiteLength = utf8_length($website);
                $platformLength = utf8_length($platform);
                $safeWebsite = $website === '' || safe_download_url($website);
                if ($id === false) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator katalogu.');
                }
                if (!array_key_exists($category, download_categories()) || $name === '' || $nameLength === null || $nameLength > 150
                    || $versionLength === null || $versionLength > 80
                    || $descriptionLength === null || $descriptionLength > 5000
                    || $websiteLength === null || $websiteLength > 500
                    || $platformLength === null || $platformLength > 150
                    || !$safeWebsite
                    || $order === false) {
                    throw new InvalidArgumentException('Sprawdź nazwę, kategorię, kolejność i adres HTTPS (wyjątek: oficjalna strona PtokaX).');
                }
                if ($id) {
                    $existingStmt = $pdo->prepare('SELECT icon_path,screenshot_path,file_key FROM downloads WHERE id=?');
                    $existingStmt->execute([$id]);
                    $existingAssets = $existingStmt->fetch();
                    if (!$existingAssets) {
                        throw new InvalidArgumentException('Nie znaleziono wpisu do edycji.');
                    }
                    if ($website === '' && empty($existingAssets['file_key'])) {
                        throw new InvalidArgumentException('Dodaj bezpieczny adres HTTPS do strony projektu.');
                    }
                    $newIcon = null;
                    $newScreenshot = null;
                    try {
                        $newIcon = save_catalog_image_upload('catalog_icon');
                        $newScreenshot = save_catalog_image_upload('catalog_screenshot');
                        $iconPath = $newIcon ?? catalog_image_path($existingAssets['icon_path']);
                        $screenshotPath = $newScreenshot ?? catalog_image_path($existingAssets['screenshot_path']);
                        $removeIcon = post_string($_POST, 'remove_icon') === '1';
                        $removeScreenshot = post_string($_POST, 'remove_screenshot') === '1';
                        if (($removeIcon && $newIcon !== null) || ($removeScreenshot && $newScreenshot !== null)) {
                            throw new InvalidArgumentException('Wybierz nową grafikę albo zaznacz usunięcie obecnej.');
                        }
                        if ($removeIcon) {
                            $iconPath = null;
                        }
                        if ($removeScreenshot) {
                            $screenshotPath = null;
                        }
                        $stmt = $pdo->prepare('UPDATE downloads SET category=?,name=?,version=?,description=?,website=?,platform=?,sort_order=?,icon_path=?,screenshot_path=? WHERE id=?');
                        $stmt->execute([$category, $name, $version ?: null, $description ?: null, $website, $platform ?: null, $order, $iconPath, $screenshotPath, $id]);
                    } catch (Throwable $exception) {
                        delete_catalog_image($newIcon);
                        delete_catalog_image($newScreenshot);
                        throw $exception;
                    }
                    if ($existingAssets['icon_path'] !== $iconPath) {
                        delete_catalog_image($existingAssets['icon_path']);
                    }
                    if ($existingAssets['screenshot_path'] !== $screenshotPath) {
                        delete_catalog_image($existingAssets['screenshot_path']);
                    }
                    $notice = 'Wpis katalogu został zaktualizowany.';
                } else {
                    if ($website === '') {
                        throw new InvalidArgumentException('Dodaj bezpieczny adres HTTPS do strony projektu.');
                    }
                    $iconPath = null;
                    $screenshotPath = null;
                    try {
                        $iconPath = save_catalog_image_upload('catalog_icon');
                        $screenshotPath = save_catalog_image_upload('catalog_screenshot');
                        $stmt = $pdo->prepare("INSERT INTO downloads (category,name,version,description,website,platform,sort_order,icon_path,screenshot_path,moderation_status) VALUES (?,?,?,?,?,?,?,?,?,'approved')");
                        $stmt->execute([$category, $name, $version ?: null, $description ?: null, $website, $platform ?: null, $order, $iconPath, $screenshotPath]);
                    } catch (Throwable $exception) {
                        delete_catalog_image($iconPath);
                        delete_catalog_image($screenshotPath);
                        throw $exception;
                    }
                    $notice = 'Wpis katalogu został dodany.';
                }
            } elseif ($action === 'save_download_category') {
                $key = trim(post_string($_POST, 'category_key'));
                $name = trim(post_string($_POST, 'category_name'));
                $description = trim(post_string($_POST, 'category_description'));
                $order = filter_var(post_string($_POST, 'category_order') ?: '0', FILTER_VALIDATE_INT);
                $nameLength = utf8_length($name);
                $descriptionLength = utf8_length($description);
                if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,23}$/', $key)
                    || $name === '' || $nameLength === null || $nameLength > 100
                    || $descriptionLength === null || $descriptionLength > 2000
                    || $order === false) {
                    throw new InvalidArgumentException('Sprawdź identyfikator, nazwę, opis i kolejność kategorii.');
                }
                $stmt = $pdo->prepare('INSERT INTO download_categories (category_key,name,description,sort_order) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name),description=VALUES(description),sort_order=VALUES(sort_order)');
                $stmt->execute([$key, $name, $description ?: null, $order]);
                $notice = 'Kategoria została zapisana.';
            } elseif ($action === 'delete_download_category') {
                $key = trim(post_string($_POST, 'category_key'));
                if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,23}$/', $key)) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator kategorii.');
                }
                $count = $pdo->prepare('SELECT COUNT(*) FROM downloads WHERE category=?');
                $count->execute([$key]);
                if ((int) $count->fetchColumn() !== 0) {
                    throw new InvalidArgumentException('Nie można usunąć kategorii, która zawiera wpisy. Najpierw przenieś lub usuń jej wpisy.');
                }
                $stmt = $pdo->prepare('DELETE FROM download_categories WHERE category_key=?');
                $stmt->execute([$key]);
                $notice = $stmt->rowCount() ? 'Kategoria została usunięta.' : 'Nie znaleziono kategorii.';
            } elseif ($action === 'delete_download') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator wpisu.');
                }
                $assetStmt = $pdo->prepare('SELECT file_key,icon_path,screenshot_path FROM downloads WHERE id=?');
                $assetStmt->execute([$id]);
                $assets = $assetStmt->fetch();
                $pdo->prepare('DELETE FROM downloads WHERE id=?')->execute([$id]);
                if ($assets) {
                    delete_catalog_file($assets['file_key']);
                    delete_catalog_image($assets['icon_path']);
                    delete_catalog_image($assets['screenshot_path']);
                }
                $notice = 'Wpis katalogu został usunięty.';
            } elseif ($action === 'ban_ip') {
                $ip = normalize_ip_address(trim(post_string($_POST, 'ip_address')));
                if ($ip === null) {
                    throw new InvalidArgumentException('Podaj prawidłowy adres IPv4 lub IPv6.');
                }
                $reason = trim(post_string($_POST, 'reason'));
                if (utf8_length($reason) === null || utf8_length($reason) > 255) {
                    throw new InvalidArgumentException('Powód blokady może mieć maksymalnie 255 znaków.');
                }
                $stmt = $pdo->prepare('INSERT INTO ip_bans (ip_address,reason,created_at) VALUES (?,?,UTC_TIMESTAMP())
                    ON DUPLICATE KEY UPDATE reason=VALUES(reason),created_at=VALUES(created_at)');
                $stmt->execute([$ip, $reason]);
                $pdo->prepare('DELETE FROM visitor_sessions WHERE ip_address=?')->execute([$ip]);
                $notice = 'Adres IP został zablokowany.';
            } elseif ($action === 'unban_ip') {
                $ip = normalize_ip_address(trim(post_string($_POST, 'ip_address')));
                if ($ip === null) {
                    throw new InvalidArgumentException('Nieprawidłowy adres IP.');
                }
                $stmt = $pdo->prepare('DELETE FROM ip_bans WHERE ip_address=?');
                $stmt->execute([$ip]);
                $notice = $stmt->rowCount() ? 'Blokada adresu IP została zdjęta.' : 'Nie znaleziono takiej blokady.';
            } elseif ($action === 'save_menu_item') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                $label = trim(post_string($_POST, 'label'));
                $url = trim(post_string($_POST, 'url'));
                $order = filter_var(post_string($_POST, 'sort_order'), FILTER_VALIDATE_INT);
                $active = post_string($_POST, 'is_active') === '1' ? 1 : 0;
                $menuGroup = post_string($_POST, 'menu_group');
                $itemType = post_string($_POST, 'item_type');
                $removeIcon = post_string($_POST, 'remove_icon') === '1';
                $labelLength = utf8_length($label);
                $validMenuTarget = $itemType === 'copy'
                    ? $url !== '' && strlen($url) <= 500 && preg_match('/[\x00-\x1F\x7F]/', $url) !== 1
                    : valid_navigation_url($url);
                if (!$id || $labelLength === null || $labelLength < 1 || $labelLength > 60
                    || !in_array($menuGroup, ['main', 'secondary', 'connect'], true)
                    || !in_array($itemType, ['link', 'copy'], true)
                    || ($itemType === 'copy' && $menuGroup !== 'connect')
                    || !$validMenuTarget || $order === false || $order < 0 || $order > 10000) {
                    throw new InvalidArgumentException('Sprawdź nazwę, adres i kolejność pozycji menu.');
                }
                $existingStmt = $pdo->prepare('SELECT icon_path FROM navigation_items WHERE id=?');
                $existingStmt->execute([$id]);
                $existing = $existingStmt->fetch();
                if (!$existing) {
                    throw new InvalidArgumentException('Nie znaleziono tej pozycji menu.');
                }
                $oldIcon = menu_image_path($existing['icon_path']);
                $newIcon = save_menu_image_upload('icon_image');
                if ($removeIcon && $newIcon !== null) {
                    delete_menu_image($newIcon);
                    throw new InvalidArgumentException('Wybierz obrazek albo zaznacz usunięcie obecnego obrazka.');
                }
                $iconPath = $removeIcon ? null : ($newIcon ?? $oldIcon);
                try {
                    $stmt = $pdo->prepare('UPDATE navigation_items
                        SET label=?,url=?,icon_path=?,menu_group=?,item_type=?,sort_order=?,is_active=? WHERE id=?');
                    $stmt->execute([$label, $url, $iconPath, $menuGroup, $itemType, $order, $active, $id]);
                } catch (Throwable $exception) {
                    delete_menu_image($newIcon);
                    throw $exception;
                }
                if ($oldIcon !== null && $oldIcon !== $iconPath) {
                    delete_menu_image($oldIcon);
                }
                $notice = 'Pozycja menu została zapisana.';
            } elseif ($action === 'add_menu_item') {
                $label = trim(post_string($_POST, 'label'));
                $url = trim(post_string($_POST, 'url'));
                $order = filter_var(post_string($_POST, 'sort_order'), FILTER_VALIDATE_INT);
                $menuGroup = post_string($_POST, 'menu_group');
                $itemType = post_string($_POST, 'item_type');
                $labelLength = utf8_length($label);
                $validMenuTarget = $itemType === 'copy'
                    ? $url !== '' && strlen($url) <= 500 && preg_match('/[\x00-\x1F\x7F]/', $url) !== 1
                    : valid_navigation_url($url);
                if ($labelLength === null || $labelLength < 1 || $labelLength > 60
                    || !in_array($menuGroup, ['main', 'secondary', 'connect'], true)
                    || !in_array($itemType, ['link', 'copy'], true)
                    || ($itemType === 'copy' && $menuGroup !== 'connect')
                    || !$validMenuTarget || $order === false || $order < 0 || $order > 10000) {
                    throw new InvalidArgumentException('Sprawdź nazwę, adres i kolejność nowej pozycji menu.');
                }
                $iconPath = save_menu_image_upload('icon_image');
                try {
                    $stmt = $pdo->prepare('INSERT INTO navigation_items
                        (label,url,icon_path,menu_group,item_type,sort_order,is_active,is_builtin) VALUES (?,?,?,?,?,?,1,0)');
                    $stmt->execute([$label, $url, $iconPath, $menuGroup, $itemType, $order]);
                } catch (Throwable $exception) {
                    delete_menu_image($iconPath);
                    throw $exception;
                }
                $notice = 'Nowa pozycja menu została dodana.';
            } elseif ($action === 'delete_menu_item') {
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator pozycji menu.');
                }
                $existingStmt = $pdo->prepare('SELECT icon_path,is_builtin FROM navigation_items WHERE id=?');
                $existingStmt->execute([$id]);
                $existing = $existingStmt->fetch();
                if (!$existing) {
                    $notice = 'Nie znaleziono tej pozycji menu.';
                } elseif ((int) $existing['is_builtin'] === 1) {
                    $pdo->prepare('UPDATE navigation_items SET is_active=0 WHERE id=?')->execute([$id]);
                    $notice = 'Wbudowana pozycja została usunięta z witryny. Możesz ją ponownie włączyć w jej ustawieniach.';
                } else {
                    $oldIcon = menu_image_path($existing['icon_path']);
                    $stmt = $pdo->prepare('DELETE FROM navigation_items WHERE id=? AND is_builtin=0');
                    $stmt->execute([$id]);
                    delete_menu_image($oldIcon);
                    $notice = 'Własna pozycja menu została usunięta.';
                }
            } elseif ($action === 'save_admin_tab_icon') {
                $tabKey = post_string($_POST, 'tab_key');
                if (!array_key_exists($tabKey, $adminTabNames)) {
                    throw new InvalidArgumentException('Nieprawidłowa zakładka panelu.');
                }
                $removeIcon = post_string($_POST, 'remove_icon') === '1';
                $newIcon = save_menu_image_upload('admin_icon_image');
                if ($removeIcon && $newIcon !== null) {
                    delete_menu_image($newIcon);
                    throw new InvalidArgumentException('Wybierz obrazek albo zaznacz usunięcie obecnego obrazka.');
                }
                $settingKey = 'admin_tab_icon_' . $tabKey;
                $oldStmt = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');
                $oldStmt->execute([$settingKey]);
                $oldIcon = menu_image_path($oldStmt->fetchColumn() ?: null);
                if ($removeIcon) {
                    $save = $pdo->prepare('DELETE FROM app_settings WHERE setting_key=?');
                    $save->execute([$settingKey]);
                    delete_menu_image($oldIcon);
                } elseif ($newIcon !== null) {
                    try {
                        $save = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value) VALUES (?,?)
                            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
                        $save->execute([$settingKey, $newIcon]);
                    } catch (Throwable $exception) {
                        delete_menu_image($newIcon);
                        throw $exception;
                    }
                    if ($oldIcon !== null) {
                        delete_menu_image($oldIcon);
                    }
                } else {
                    throw new InvalidArgumentException('Wybierz obrazek lub zaznacz usunięcie obecnego obrazka.');
                }
                $notice = 'Obrazek zakładki panelu został zapisany.';
            } elseif ($action === 'save_settings') {
                $nick = trim(post_string($_POST, 'pinger_nick'));
                if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $nick)) {
                    throw new InvalidArgumentException('Nick pingera może zawierać 3–32 litery, cyfry, kropki, myślniki i podkreślenia.');
                }
                $description = trim(post_string($_POST, 'pinger_description'));
                $version = trim(post_string($_POST, 'pinger_version'));
                $email = trim(post_string($_POST, 'pinger_email'));
                $connection = trim(post_string($_POST, 'pinger_connection'));
                $password = post_string($_POST, 'pinger_password');
                $clearPassword = post_string($_POST, 'pinger_password_clear') === '1';
                $tagClient = trim(post_string($_POST, 'pinger_tag_client'));
                $tagVersion = trim(post_string($_POST, 'pinger_tag_version'));
                $tagMode = post_string($_POST, 'pinger_tag_mode');
                $tagHubs = trim(post_string($_POST, 'pinger_tag_hubs'));
                $tagSlots = trim(post_string($_POST, 'pinger_tag_slots'));
                $presenceSeconds = filter_var(post_string($_POST, 'pinger_presence_seconds'), FILTER_VALIDATE_INT);
                $interval = filter_var(post_string($_POST, 'pinger_interval'), FILTER_VALIDATE_INT);
                $pendingInterval = filter_var(post_string($_POST, 'pinger_pending_interval'), FILTER_VALIDATE_INT);
                $globalInterval = filter_var(post_string($_POST, 'pinger_global_interval'), FILTER_VALIDATE_INT);
                $reconnectDelay = filter_var(post_string($_POST, 'pinger_reconnect_seconds'), FILTER_VALIDATE_INT);
                $localMeasurementsEnabled = post_string($_POST, 'local_hub_measurements_enabled') === '1';
                $globalMeasurementsEnabled = post_string($_POST, 'global_hub_measurements_enabled') === '1';
                $polishMeasurementsEnabled = post_string($_POST, 'polish_hub_measurements_enabled') === '1';
                $safeProfileField = static fn(string $value): bool =>
                    !preg_match('/[\x00-\x1F\x7F|$]/', $value);
                if (utf8_length($description) === null || utf8_length($description) > 80 || !$safeProfileField($description)) {
                    throw new InvalidArgumentException('Opis pingera może mieć maksymalnie 80 znaków i nie może zawierać znaków sterujących ani separatorów protokołu.');
                }
                if (!preg_match('/^[A-Za-z0-9 ,._+()\-]{1,40}$/', $version)) {
                    throw new InvalidArgumentException('Wersja klienta może mieć 1–40 znaków: litery, cyfry, spacje oraz , . _ + ( ) -.');
                }
                if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254 || !$safeProfileField($email))) {
                    throw new InvalidArgumentException('Podaj prawidłowy adres e-mail albo pozostaw pole puste.');
                }
                if (strlen($password) > 128 || preg_match('/[\x00-\x1F\x7F|]/', $password)) {
                    throw new InvalidArgumentException('Hasło pingera może mieć maksymalnie 128 znaków i nie może zawierać znaków sterujących ani separatora protokołu.');
                }
                if ($clearPassword && $password !== '') {
                    throw new InvalidArgumentException('Wpisz nowe hasło albo zaznacz usunięcie zapisanego hasła, nie oba naraz.');
                }
                if (utf8_length($connection) === null || utf8_length($connection) > 32
                    || !$safeProfileField($connection) || !preg_match('/^[A-Za-z0-9 ._+\/()-]*$/', $connection)) {
                    throw new InvalidArgumentException('Typ łącza może mieć maksymalnie 32 znaki i zawierać litery, cyfry, spacje oraz . _ + / ( ) -.');
                }
                if (!preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $tagClient)) {
                    throw new InvalidArgumentException('Nazwa w tagu NMDC może mieć 1–32 znaki: litery, cyfry, kropki, myślniki i podkreślenia.');
                }
                if (!preg_match('/^[A-Za-z0-9._+-]{1,24}$/', $tagVersion)) {
                    throw new InvalidArgumentException('Wersja w tagu NMDC może mieć 1–24 znaki: litery, cyfry, kropki, podkreślenia, plusy i myślniki.');
                }
                if (!in_array($tagMode, ['A', 'P', '5'], true)) {
                    throw new InvalidArgumentException('Wybierz prawidłowy tryb NMDC: aktywny, pasywny lub SOCKS5.');
                }
                if (!preg_match('/^\d{1,3}\/\d{1,3}\/\d{1,3}$/', $tagHubs)) {
                    throw new InvalidArgumentException('Liczbę hubów wpisz w formacie trzy/liczby, np. 1/0/0.');
                }
                if (!preg_match('/^\d{1,2}$/', $tagSlots)) {
                    throw new InvalidArgumentException('Liczba slotów w tagu NMDC musi zawierać od 1 do 2 cyfr.');
                }
                if ($interval === false || $interval < 5 || $interval > 10080) {
                    throw new InvalidArgumentException('Częstotliwość pingowania musi wynosić od 5 do 10080 minut.');
                }
                $websitePingerActive = $pdo->query(
                    "SELECT setting_value FROM app_settings WHERE setting_key='website_pinger_enabled'"
                )->fetchColumn();
                if ($websitePingerActive !== false && (string) $websitePingerActive === '1' && $interval !== 60) {
                    throw new InvalidArgumentException('Przy aktywnym cronowym pingerze cPanel interwał musi wynosić 60 minut.');
                }
                if ($pendingInterval === false || $pendingInterval < 60 || $pendingInterval > 10080) {
                    throw new InvalidArgumentException('Odstęp pomiarów oczekujących hubów musi wynosić od 60 do 10080 minut.');
                }
                if ($presenceSeconds === false || $presenceSeconds < 1 || $presenceSeconds > 60) {
                    throw new InvalidArgumentException('Czas obecności pingera musi wynosić od 1 do 60 sekund.');
                }
                if ($globalInterval === false || $globalInterval < 5 || $globalInterval > 10080
                    || $reconnectDelay === false || $reconnectDelay < 10 || $reconnectDelay > 600) {
                    throw new InvalidArgumentException('Odstęp globalny musi wynosić 5–10080 minut, a ponowne połączenie 10–600 sekund.');
                }
                $settings = [
                    'pinger_nick' => $nick,
                    'pinger_description' => $description,
                    'pinger_version' => $version,
                    'pinger_email' => $email,
                    'pinger_connection' => $connection,
                    'pinger_interval' => (string) $interval,
                    'pinger_pending_interval' => (string) $pendingInterval,
                    'pinger_global_interval' => (string) $globalInterval,
                    'pinger_reconnect_seconds' => (string) $reconnectDelay,
                    'local_hub_measurements_enabled' => $localMeasurementsEnabled ? '1' : '0',
                    'global_hub_measurements_enabled' => $globalMeasurementsEnabled ? '1' : '0',
                    'polish_hub_measurements_enabled' => $polishMeasurementsEnabled ? '1' : '0',
                    'pinger_tag_client' => $tagClient,
                    'pinger_tag_version' => $tagVersion,
                    'pinger_tag_mode' => $tagMode,
                    'pinger_tag_hubs' => $tagHubs,
                    'pinger_tag_slots' => $tagSlots,
                    'pinger_presence_seconds' => (string) $presenceSeconds,
                ];
                if ($clearPassword) {
                    $settings['pinger_password'] = '';
                } elseif ($password !== '') {
                    $settings['pinger_password'] = encrypt_secret_value($password);
                }
                $stmt = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
                foreach ($settings as $key => $value) {
                    $stmt->execute([$key, $value]);
                }
                $notice = 'Ustawienia pingera zapisane.';
            } elseif ($action === 'save_cookie_settings') {
                $bannerInput = post_string($_POST, 'cookie_banner_enabled');
                $analyticsInput = post_string($_POST, 'cookie_analytics_enabled');
                $consentDays = filter_var(post_string($_POST, 'cookie_consent_days'), FILTER_VALIDATE_INT);
                if (!in_array($bannerInput, ['0', '1'], true)
                    || !in_array($analyticsInput, ['0', '1'], true)
                    || $consentDays === false || $consentDays < 30 || $consentDays > 365) {
                    throw new InvalidArgumentException('Wybierz prawidłowy stan banera i statystyk oraz czas zapamiętywania zgody od 30 do 365 dni.');
                }
                try {
                    $pdo->beginTransaction();
                    $saveSetting = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value) VALUES (?,?)
                        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
                    $saveSetting->execute(['cookie_banner_enabled', $bannerInput]);
                    $saveSetting->execute(['cookie_analytics_enabled', $analyticsInput]);
                    $saveSetting->execute(['cookie_consent_days', (string) $consentDays]);
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
                $notice = 'Ustawienia ciasteczek zapisane. Niezbędne ciasteczko sesyjne pozostaje aktywne.';
            } elseif ($action === 'save_site_settings') {
                $siteName = trim(post_string($_POST, 'site_name'));
                $siteBaseUrl = rtrim(trim(post_string($_POST, 'site_base_url')), '/');
                $siteBaseUri = filter_var($siteBaseUrl, FILTER_VALIDATE_URL) !== false
                    ? parse_url($siteBaseUrl) : false;
                $homeNoticeTitle = trim(post_string($_POST, 'home_notice_title'));
                $homeNoticeMessage = trim(post_string($_POST, 'home_notice_message'));
                $siteDescription = trim(post_string($_POST, 'site_description'));
                $siteKeywords = trim(post_string($_POST, 'site_keywords'));
                $robots = post_string($_POST, 'site_meta_robots');
                $siteLogoEnabled = post_string($_POST, 'site_logo_enabled');
                $maintenanceInput = post_string($_POST, 'site_maintenance');
                $maintenance = $maintenanceInput === '1' ? '1' : '0';
                $globalHublistEnabled = post_string($_POST, 'global_hublist_enabled');
                $polishHubsEnabled = post_string($_POST, 'polish_hubs_enabled');
                $christmasModeInput = post_string($_POST, 'christmas_mode_enabled');
                $christmasModeEnabled = $christmasModeInput === '1' ? '1' : '0';
                $nameLength = utf8_length($siteName);
                $descriptionLength = utf8_length($siteDescription);
                $keywordsLength = utf8_length($siteKeywords);
                if (!is_array($siteBaseUri) || strtolower((string) ($siteBaseUri['scheme'] ?? '')) !== 'https'
                    || empty($siteBaseUri['host']) || isset($siteBaseUri['user']) || isset($siteBaseUri['pass'])
                    || isset($siteBaseUri['query']) || isset($siteBaseUri['fragment'])
                    || !in_array((string) ($siteBaseUri['path'] ?? ''), ['', '/'], true)
                    || utf8_length($homeNoticeTitle) === null || utf8_length($homeNoticeTitle) > 100
                    || utf8_length($homeNoticeMessage) === null || utf8_length($homeNoticeMessage) > 3000
                    || $nameLength === null || $nameLength < 2 || $nameLength > 80
                    || $descriptionLength === null || $descriptionLength < 10 || $descriptionLength > 240
                    || $keywordsLength === null || $keywordsLength > 240
                    || !in_array($siteLogoEnabled, ['0', '1'], true)
                    || !in_array($maintenanceInput, ['', '1'], true)
                    || !in_array($globalHublistEnabled, ['0', '1'], true)
                    || !in_array($polishHubsEnabled, ['0', '1'], true)
                    || !in_array($christmasModeInput, ['', '1'], true)
                    || !in_array($robots, ['index,follow', 'noindex,nofollow'], true)) {
                    throw new InvalidArgumentException('Podaj bazowy adres HTTPS bez ścieżki i parametrów oraz sprawdź nazwę, opis, słowa kluczowe, ważną informację (tytuł maks. 100 i treść maks. 3000 znaków) i ustawienie indeksowania.');
                }
                $oldFaviconStmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key='site_favicon'");
                $oldFaviconStmt->execute();
                $oldFavicon = menu_image_path($oldFaviconStmt->fetchColumn() ?: null);
                $faviconUpload = save_menu_image_upload('site_favicon');
                $removeFavicon = post_string($_POST, 'remove_favicon') === '1';
                if ($removeFavicon && $faviconUpload !== null) {
                    delete_menu_image($faviconUpload);
                    throw new InvalidArgumentException('Wybierz nową faviconę albo zaznacz usunięcie obecnej.');
                }
                $favicon = $removeFavicon ? null : ($faviconUpload ?? $oldFavicon);
                $siteValues = [
                    'site_name' => $siteName,
                    'site_base_url' => $siteBaseUrl,
                    'home_notice_title' => $homeNoticeTitle,
                    'home_notice_message' => $homeNoticeMessage,
                    'site_description' => $siteDescription,
                    'site_keywords' => $siteKeywords,
                    'site_meta_robots' => $robots,
                    'site_logo_enabled' => $siteLogoEnabled,
                    'site_maintenance' => $maintenance,
                    'global_hublist_enabled' => $globalHublistEnabled,
                    'polish_hubs_enabled' => $polishHubsEnabled,
                    'christmas_mode_enabled' => $christmasModeEnabled,
                ];
                foreach (social_platforms() as $platform => [$label, $icon, $domain]) {
                    $url = trim(post_string($_POST, 'social_' . $platform));
                    if ($url !== '' && !valid_social_profile_url($url, $domain)) {
                        throw new InvalidArgumentException('Podaj poprawny adres HTTPS profilu ' . $label . '.');
                    }
                    $siteValues['social_' . $platform] = $url;
                }
                if ($favicon !== null) {
                    $siteValues['site_favicon'] = $favicon;
                }
                try {
                    $pdo->beginTransaction();
                    $saveSetting = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value) VALUES (?,?)
                        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
                    foreach ($siteValues as $key => $value) {
                        $saveSetting->execute([$key, $value]);
                    }
                    if ($removeFavicon) {
                        $pdo->prepare("DELETE FROM app_settings WHERE setting_key='site_favicon'")->execute();
                    }
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    delete_menu_image($faviconUpload);
                    throw $exception;
                }
                if ($oldFavicon !== null && $oldFavicon !== $favicon) {
                    delete_menu_image($oldFavicon);
                }
                $notice = 'Ustawienia witryny, domeny i widoczności list zapisane.';
            } elseif ($action === 'test_database_connection') {
                if ((int) $pdo->query('SELECT 1')->fetchColumn() !== 1) {
                    throw new RuntimeException('Test połączenia z bazą MySQL zwrócił nieprawidłowy wynik.');
                }
                $notice = 'Połączenie z bazą MySQL działa poprawnie (test SELECT 1).';
            } elseif ($action === 'save_article_category') {
                $id = filter_var(post_string($_POST, 'category_id') ?: '0', FILTER_VALIDATE_INT);
                $name = trim(post_string($_POST, 'category_name'));
                $slug = strtolower(trim(post_string($_POST, 'category_slug')));
                $order = filter_var(post_string($_POST, 'category_order') ?: '0', FILTER_VALIDATE_INT);
                $nameLength = utf8_length($name);
                if ($id === false || $nameLength === null || $nameLength < 1 || $nameLength > 80
                    || !valid_article_slug($slug) || strlen($slug) > 90 || $order === false) {
                    throw new InvalidArgumentException('Sprawdź nazwę kategorii, jej adresowy identyfikator i kolejność.');
                }
                $reservedCategoryNames = [
                    'faq' => 'FAQ',
                    'pierwsze-kroki' => 'Pierwsze kroki',
                    'demo-i-licencje' => 'Demo i licencje',
                    'moduly-programu' => 'Moduły programu',
                ];
                if ($id > 0) {
                    $existingCategory = $pdo->prepare('SELECT slug FROM article_categories WHERE id=?');
                    $existingCategory->execute([$id]);
                    $existingSlug = $existingCategory->fetchColumn();
                    if (is_string($existingSlug) && isset($reservedCategoryNames[$existingSlug])
                        && ($slug !== $existingSlug || $name !== $reservedCategoryNames[$existingSlug])) {
                        throw new InvalidArgumentException('Nie można zmienić nazwy ani adresu systemowej kategorii ' . $reservedCategoryNames[$existingSlug] . '.');
                    }
                }
                try {
                    if ($id > 0) {
                        $stmt = $pdo->prepare('UPDATE article_categories SET name=?,slug=?,sort_order=? WHERE id=?');
                        $stmt->execute([$name, $slug, $order, $id]);
                        $notice = $stmt->rowCount() ? 'Kategoria została zaktualizowana.' : 'Kategoria nie zmieniła się albo nie istnieje.';
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO article_categories (name,slug,sort_order) VALUES (?,?,?)');
                        $stmt->execute([$name, $slug, $order]);
                        $notice = 'Kategoria została dodana.';
                    }
                } catch (PDOException $exception) {
                    if ((string) $exception->getCode() === '23000') {
                        throw new InvalidArgumentException('Taki adres kategorii jest już zajęty.');
                    }
                    throw $exception;
                }
            } elseif ($action === 'delete_article_category') {
                $id = filter_var(post_string($_POST, 'category_id'), FILTER_VALIDATE_INT);
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator kategorii.');
                }
                $categorySlugStmt = $pdo->prepare('SELECT slug FROM article_categories WHERE id=?');
                $categorySlugStmt->execute([$id]);
                $categorySlug = $categorySlugStmt->fetchColumn();
                if (in_array($categorySlug, ['faq', 'pierwsze-kroki', 'demo-i-licencje', 'moduly-programu'], true)) {
                    throw new InvalidArgumentException('Nie można usunąć systemowej kategorii z artykułami treści.');
                }
                $stmt = $pdo->prepare('DELETE FROM article_categories WHERE id=?');
                $stmt->execute([$id]);
                $notice = $stmt->rowCount()
                    ? 'Kategoria została usunięta. Artykuły pozostawiono bez kategorii.'
                    : 'Nie znaleziono kategorii.';
            } elseif ($action === 'save_article') {
                $id = filter_var(post_string($_POST, 'article_id') ?: '0', FILTER_VALIDATE_INT);
                $categoryId = filter_var(post_string($_POST, 'category_id') ?: '0', FILTER_VALIDATE_INT);
                $title = trim(post_string($_POST, 'title'));
                $slug = strtolower(trim(post_string($_POST, 'slug')));
                $summary = trim(post_string($_POST, 'summary'));
                $body = trim(post_string($_POST, 'body'));
                $status = post_string($_POST, 'status');
                $order = filter_var(post_string($_POST, 'sort_order') ?: '0', FILTER_VALIDATE_INT);
                $titleLength = utf8_length($title);
                $summaryLength = utf8_length($summary);
                $bodyLength = utf8_length($body);
                if ($id === false || $categoryId === false || $titleLength === null || $titleLength < 1 || $titleLength > 180
                    || !valid_article_slug($slug) || strlen($slug) > 190
                    || $summaryLength === null || $summaryLength < 1 || $summaryLength > 500
                    || $bodyLength === null || $bodyLength < 1 || $bodyLength > 100000
                    || !in_array($status, ['draft', 'published'], true) || $order === false) {
                    throw new InvalidArgumentException('Sprawdź tytuł, adres, kategorię, status i treść artykułu (maks. 100 000 znaków).');
                }
                if ($categoryId > 0) {
                    $categoryExists = $pdo->prepare('SELECT id FROM article_categories WHERE id=?');
                    $categoryExists->execute([$categoryId]);
                    if (!$categoryExists->fetchColumn()) {
                        throw new InvalidArgumentException('Wybrana kategoria nie istnieje.');
                    }
                }
                try {
                    if ($id > 0) {
                        $stmt = $pdo->prepare('UPDATE site_articles SET category_id=?,title=?,slug=?,summary=?,body=?,status=?,sort_order=? WHERE id=?');
                        $stmt->execute([$categoryId > 0 ? $categoryId : null, $title, $slug, $summary ?: null, $body, $status, $order, $id]);
                        $notice = $stmt->rowCount() ? 'Artykuł został zaktualizowany.' : 'Artykuł nie zmienił się albo nie istnieje.';
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO site_articles (category_id,title,slug,summary,body,status,sort_order) VALUES (?,?,?,?,?,?,?)');
                        $stmt->execute([$categoryId > 0 ? $categoryId : null, $title, $slug, $summary ?: null, $body, $status, $order]);
                        $notice = 'Artykuł został dodany.';
                    }
                } catch (PDOException $exception) {
                    if ((string) $exception->getCode() === '23000') {
                        throw new InvalidArgumentException('Adres artykułu jest już zajęty albo kategoria jest nieprawidłowa.');
                    }
                    throw $exception;
                }
            } elseif ($action === 'delete_article') {
                $id = filter_var(post_string($_POST, 'article_id'), FILTER_VALIDATE_INT);
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator artykułu.');
                }
                $stmt = $pdo->prepare('DELETE FROM site_articles WHERE id=?');
                $stmt->execute([$id]);
                $notice = $stmt->rowCount() ? 'Artykuł został usunięty.' : 'Nie znaleziono artykułu.';
            } elseif ($action === 'save_site_page') {
                $pageKey = post_string($_POST, 'page_key');
                $title = trim(post_string($_POST, 'page_title'));
                $summary = trim(post_string($_POST, 'page_summary'));
                $bodyHtml = trim(post_string($_POST, 'page_body_html'));
                $titleLength = utf8_length($title);
                $summaryLength = utf8_length($summary);
                $bodyLength = utf8_length($bodyHtml);
                if (!in_array($pageKey, ['about', 'privacy', 'rules', 'cookies', 'faq'], true)
                    || $titleLength === null || $titleLength < 1 || $titleLength > 180
                    || $summaryLength === null || $summaryLength > 500
                    || $bodyLength === null || $bodyLength < 1 || $bodyLength > 120000) {
                    throw new InvalidArgumentException('Sprawdź tytuł, opis i treść strony (maks. 120 000 znaków).');
                }
                $bodyHtml = sanitize_site_html($bodyHtml);
                $stmt = $pdo->prepare('UPDATE site_pages SET title=?,summary=?,body_html=? WHERE page_key=?');
                $stmt->execute([$title, $summary, $bodyHtml, $pageKey]);
                if ($stmt->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT page_key FROM site_pages WHERE page_key=?');
                    $exists->execute([$pageKey]);
                    if (!$exists->fetchColumn()) {
                        throw new RuntimeException('Nie znaleziono strony do edycji.');
                    }
                }
                $notice = 'Treść strony została zapisana.';
            } elseif ($action === 'save_admin_profile') {
                $adminId = admin_profile_owner_id($pdo);
                $privateName = trim(post_string($_POST, 'private_name'));
                $privateEmail = trim(post_string($_POST, 'private_email'));
                $privatePhone = trim(post_string($_POST, 'private_phone'));
                $publicName = trim(post_string($_POST, 'public_name'));
                $publicBio = trim(post_string($_POST, 'public_bio'));
                $publicEmail = trim(post_string($_POST, 'public_email'));
                $publicGaduGadu = trim(post_string($_POST, 'public_gadu_gadu'));
                $privateNameLength = utf8_length($privateName);
                $privatePhoneLength = utf8_length($privatePhone);
                $publicNameLength = utf8_length($publicName);
                $publicBioLength = utf8_length($publicBio);
                if ($privateNameLength === null || $privateNameLength > 150
                    || ($privateEmail !== '' && (filter_var($privateEmail, FILTER_VALIDATE_EMAIL) === false || strlen($privateEmail) > 254))
                    || $privatePhoneLength === null || $privatePhoneLength > 40
                    || $publicNameLength === null || $publicNameLength < 1 || $publicNameLength > 100
                    || $publicBioLength === null || $publicBioLength > 3000
                    || ($publicEmail !== '' && (filter_var($publicEmail, FILTER_VALIDATE_EMAIL) === false || strlen($publicEmail) > 254))
                    || ($publicGaduGadu !== '' && !preg_match('/^\d{1,20}$/', $publicGaduGadu))) {
                    throw new InvalidArgumentException('Sprawdź dane profilu, adresy e-mail, numer Gadu-Gadu i limity długości pól.');
                }
                $stmt = $pdo->prepare('INSERT INTO admin_profiles
                    (admin_id,private_name,private_email,private_phone,public_name,public_bio,public_email,public_gadu_gadu,show_email,show_gadu_gadu)
                    VALUES (?,?,?,?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE private_name=VALUES(private_name),private_email=VALUES(private_email),
                    private_phone=VALUES(private_phone),public_name=VALUES(public_name),public_bio=VALUES(public_bio),
                    public_email=VALUES(public_email),public_gadu_gadu=VALUES(public_gadu_gadu),
                    show_email=VALUES(show_email),show_gadu_gadu=VALUES(show_gadu_gadu)');
                $stmt->execute([
                    $adminId, $privateName ?: null, $privateEmail ?: null, $privatePhone ?: null,
                    $publicName, $publicBio ?: null, $publicEmail ?: null, $publicGaduGadu ?: null,
                    post_string($_POST, 'show_email') === '1' && $publicEmail !== '' ? 1 : 0,
                    post_string($_POST, 'show_gadu_gadu') === '1' && $publicGaduGadu !== '' ? 1 : 0,
                ]);
                $notice = 'Profil administratora i ustawienia publicznego kontaktu zapisane.';
            } elseif ($action === 'save_admin_contact_link' || $action === 'add_admin_contact_link') {
                $adminId = admin_profile_owner_id($pdo);
                $label = trim(post_string($_POST, 'label'));
                $url = trim(post_string($_POST, 'url'));
                $sortOrder = filter_var(post_string($_POST, 'sort_order') ?: '0', FILTER_VALIDATE_INT);
                $labelLength = utf8_length($label);
                $parsedUrl = parse_url($url);
                $id = filter_var(post_string($_POST, 'id') ?: '0', FILTER_VALIDATE_INT);
                if ($labelLength === null || $labelLength < 1 || $labelLength > 60
                    || !valid_public_contact_url($url)
                    || !is_array($parsedUrl) || strtolower((string) ($parsedUrl['scheme'] ?? '')) !== 'https'
                    || isset($parsedUrl['user']) || isset($parsedUrl['pass'])
                    || $sortOrder === false || $id === false) {
                    throw new InvalidArgumentException('Podaj nazwę i bezpieczny adres HTTPS do strony lub profilu społecznościowego.');
                }
                if ($action === 'save_admin_contact_link' && $id > 0) {
                    $stmt = $pdo->prepare('UPDATE admin_contact_links SET label=?,url=?,sort_order=?,is_public=? WHERE id=? AND admin_id=?');
                    $stmt->execute([$label, $url, $sortOrder, post_string($_POST, 'is_public') === '1' ? 1 : 0, $id, $adminId]);
                    $notice = $stmt->rowCount() ? 'Kontakt został zaktualizowany.' : 'Dane kontaktu nie zmieniły się albo wpis nie istnieje.';
                } else {
                    $stmt = $pdo->prepare('INSERT INTO admin_contact_links (admin_id,label,url,sort_order,is_public) VALUES (?,?,?,?,?)');
                    $stmt->execute([$adminId, $label, $url, $sortOrder, post_string($_POST, 'is_public') === '1' ? 1 : 0]);
                    $notice = 'Dodano kontakt.';
                }
            } elseif ($action === 'delete_admin_contact_link') {
                $adminId = admin_profile_owner_id($pdo);
                $id = filter_var(post_string($_POST, 'id'), FILTER_VALIDATE_INT);
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator kontaktu.');
                }
                $stmt = $pdo->prepare('DELETE FROM admin_contact_links WHERE id=? AND admin_id=?');
                $stmt->execute([$id, $adminId]);
                $notice = $stmt->rowCount() ? 'Kontakt został usunięty.' : 'Nie znaleziono kontaktu.';
            } elseif ($action === 'change_password') {
                $currentPassword = post_string($_POST, 'current_password');
                $newPassword = post_string($_POST, 'new_password');
                $confirmPassword = post_string($_POST, 'confirm_password');
                $minimumPasswordLength = isset($_SESSION['admin_id']) ? 14 : 12;
                if (strlen($newPassword) < $minimumPasswordLength || strlen($newPassword) > 4096) {
                    throw new InvalidArgumentException('Nowe hasło musi mieć co najmniej ' . $minimumPasswordLength . ' znaków.');
                }
                if (!hash_equals($newPassword, $confirmPassword)) {
                    throw new InvalidArgumentException('Powtórzone hasło jest inne.');
                }
                if (isset($_SESSION['admin_id'])) {
                    $stmt = $pdo->prepare('SELECT password_hash FROM admins WHERE id=?');
                    $stmt->execute([$_SESSION['admin_id']]);
                } else {
                    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id=? AND role=\'admin\' AND status=\'approved\'');
                    $stmt->execute([(int) ($_SESSION['member_id'] ?? 0)]);
                }
                $currentHash = $stmt->fetchColumn();
                if (!is_string($currentHash) || !password_verify($currentPassword, $currentHash)) {
                    throw new InvalidArgumentException('Bieżące hasło jest nieprawidłowe.');
                }
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                if (!is_string($newHash)) {
                    throw new RuntimeException('Nie udało się zabezpieczyć nowego hasła.');
                }
                if (isset($_SESSION['admin_id'])) {
                    $stmt = $pdo->prepare('UPDATE admins SET password_hash=? WHERE id=?');
                    $stmt->execute([$newHash, $_SESSION['admin_id']]);
                } else {
                    $stmt = $pdo->prepare('UPDATE users SET password_hash=? WHERE id=? AND role=\'admin\' AND status=\'approved\'');
                    $stmt->execute([$newHash, (int) ($_SESSION['member_id'] ?? 0)]);
                }
                session_regenerate_id(true);
                $notice = 'Hasło administratora zostało zmienione.';
            } elseif ($action === 'import_public_hubs') {
                require_once __DIR__ . '/imports.php';
                $result = import_public_hubs($pdo);
                $notice = 'Import zakończony: ' . $result['new_hubs'] . ' nowych zgłoszeń oczekuje na weryfikację; źródeł: ' . $result['feeds'] . '.';
                if ($result['errors'] !== []) {
                    $notice .= ' Niedostępne źródła: ' . implode('; ', $result['errors']);
                }
            } elseif ($action === 'add_global_hub_feed_source') {
                require_once __DIR__ . '/imports.php';
                add_global_hub_feed_source(
                    $pdo,
                    post_string($_POST, 'source_name'),
                    post_string($_POST, 'feed_url'),
                    post_string($_POST, 'feed_format')
                );
                $notice = 'Dodano źródło do synchronizacji HubListGlobal.';
            } elseif ($action === 'delete_global_hub_feed_source') {
                require_once __DIR__ . '/imports.php';
                $sourceId = filter_var(post_string($_POST, 'source_id'), FILTER_VALIDATE_INT);
                if ($sourceId === false || $sourceId < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator źródła.');
                }
                delete_global_hub_feed_source($pdo, $sourceId);
                $notice = 'Usunięto źródło i jego wpisy, które nie występują w innych źródłach.';
            } elseif ($action === 'sync_global_hublist') {
                require_once __DIR__ . '/imports.php';
                $result = sync_global_hublist($pdo);
                $notice = 'HubListGlobal zaktualizowano: źródła=' . $result['feeds']
                    . ', wpisy źródłowe=' . $result['hubs_seen'] . '.';
                if ($result['errors'] !== []) {
                    $notice .= ' Błędy źródeł: ' . implode('; ', $result['errors']);
                }
            } elseif ($action === 'toggle_windows_pinger') {
                $enabled = post_string($_POST, 'enabled');
                if (!in_array($enabled, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Nieprawidłowy status pingera Windows.');
                }
                $statement = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value)
                    VALUES (\'windows_pinger_enabled\',?)
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
                $statement->execute([$enabled]);
                $notice = $enabled === '1'
                    ? 'Pinger aplikacji Windows został włączony. Jego działanie jest niezależne od przełącznika pingera WWW.'
                    : 'Pinger aplikacji Windows został wyłączony. Pinger WWW działa zgodnie z własnym przełącznikiem.';
            } elseif ($action === 'save_cpanel_cron_settings') {
                $host = strtolower(trim(post_string($_POST, 'cpanel_cron_host')));
                $username = trim(post_string($_POST, 'cpanel_cron_username'));
                $phpPath = trim(post_string($_POST, 'cpanel_cron_php'));
                $tokenInput = trim(post_string($_POST, 'cpanel_cron_token'));
                $existingCpanelSettings = cpanel_cron_settings($pdo);
                $token = $tokenInput !== '' ? $tokenInput : $existingCpanelSettings['token'];
                $validHost = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                    || (strlen($host) <= 253 && preg_match(
                        '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+$/',
                        $host
                    ));
                if (!$validHost || !preg_match('/^[A-Za-z0-9_]{1,32}$/', $username)
                    || strlen($token) < 20 || strlen($token) > 150
                    || preg_match('/[\x00-\x20\x7F]/', $token)
                    || !preg_match('~^/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+$~', $phpPath)
                    || preg_match('~(?:^|/)\.\.(?:/|$)~', $phpPath)
                    || !preg_match('~/(?:php|ea-php)[0-9.]*$~', $phpPath)) {
                    throw new InvalidArgumentException('Podaj prawidłowy host cPanel, użytkownika, token API i bezwzględną ścieżkę do PHP CLI.');
                }
                $candidate = [
                    'host' => $host,
                    'username' => $username,
                    'token' => $token,
                    'php' => $phpPath,
                ];
                cpanel_cron_api_call($candidate, 'listcron');
                $saveCpanelSetting = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value) VALUES (?,?)
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
                foreach ([
                    'cpanel_cron_host' => $host,
                    'cpanel_cron_username' => $username,
                    'cpanel_cron_token' => encrypt_secret_value($token),
                    'cpanel_cron_php' => $phpPath,
                ] as $key => $value) {
                    $saveCpanelSetting->execute([$key, $value]);
                }
                $notice = 'Dane Cron API cPanel zapisano i połączenie z API zostało sprawdzone.';
            } elseif ($action === 'toggle_website_pinger') {
                $enabled = post_string($_POST, 'enabled');
                if (!in_array($enabled, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Nieprawidłowy status pingera WWW.');
                }
                $statement = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value)
                    VALUES (\'website_pinger_enabled\',?)
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
                $statement->execute([$enabled]);
                $notice = $enabled === '1'
                    ? 'Pinger WWW został włączony. Jego harmonogram cPanel ma osobny przełącznik.'
                    : 'Pinger WWW został wyłączony. Harmonogram cPanel ma osobny przełącznik.';
            } elseif ($action === 'toggle_website_pinger_cron') {
                $enabled = post_string($_POST, 'enabled');
                if (!in_array($enabled, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Nieprawidłowy status crona pingera WWW.');
                }
                set_website_pinger_cpanel_cron($pdo, $enabled === '1');
                $statement = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value)
                    VALUES (\'website_pinger_cron_enabled\',?)
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
                $statement->execute([$enabled]);
                $notice = $enabled === '1'
                    ? 'Godzinny cron pingera został włączony w cPanelu. Pomiary wymagają również włączonego Pingera WWW.'
                    : 'Godzinny cron pingera został wyłączony w cPanelu. Połączenie API pozostaje zapisane.';
            } elseif ($action === 'clear_application_error_logs') {
                $pdo->exec('DELETE FROM application_error_logs');
                $notice = 'Dziennik błędów został wyczyszczony.';
            } elseif ($action === 'create_remote_pinger_pairing') {
                $pairCode = bin2hex(random_bytes(32));
                $pairing = $pdo->prepare(
                    'INSERT INTO remote_pinger_pairing (id,token_hash,expires_at)
                     VALUES (1,?,UTC_TIMESTAMP()+INTERVAL 15 MINUTE)
                     ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at)'
                );
                $pairing->execute([hash('sha256', $pairCode)]);
                $notice = 'Kod parowania aplikacji Windows został wygenerowany. Jest widoczny w sekcji Pinger przez 15 minut.';
            } elseif ($action === 'rotate_demo_management') {
                upgrade_demo($pdo);
                $demoKey = bin2hex(random_bytes(32));
                $pdo->prepare('INSERT INTO demo_management (id,token_hash) VALUES (1,?)
                    ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash)')
                    ->execute([hash('sha256', $demoKey)]);
                $notice = 'Nowy klucz zarządzania demo jest widoczny poniżej tylko raz. Poprzedni klucz przestał działać.';
            } elseif (in_array($action, ['set_demo_invite_expiry', 'delete_demo_invite'], true)) {
                upgrade_demo($pdo);
                $inviteId = filter_var(post_string($_POST, 'invite_id'), FILTER_VALIDATE_INT);
                if ($inviteId === false || $inviteId < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator kodu aktywacyjnego.');
                }
                if ($action === 'set_demo_invite_expiry') {
                    $expiry = normalize_admin_demo_license_expiry(post_string($_POST, 'license_expires_on'));
                    $inviteExists = $pdo->prepare('SELECT id FROM demo_invites WHERE id=?');
                    $inviteExists->execute([$inviteId]);
                    if ($inviteExists->fetchColumn() === false) {
                        throw new InvalidArgumentException('Nie znaleziono kodu aktywacyjnego.');
                    }
                    $pdo->prepare('UPDATE demo_invites SET license_expires_at=? WHERE id=?')
                        ->execute([$expiry, $inviteId]);
                    $notice = 'Termin ważności licencji kodu aktywacyjnego został zaktualizowany.';
                } else {
                    $deleteInvite = $pdo->prepare('DELETE FROM demo_invites WHERE id=?');
                    $deleteInvite->execute([$inviteId]);
                    if ($deleteInvite->rowCount() !== 1) {
                        throw new InvalidArgumentException('Nie znaleziono kodu aktywacyjnego.');
                    }
                    $notice = 'Kod aktywacyjny został usunięty i nie można go już wykorzystać.';
                }
            } elseif (in_array($action, ['set_demo_installation_expiry', 'revoke_demo_installation', 'restore_demo_installation', 'delete_demo_installation'], true)) {
                upgrade_demo($pdo);
                $installationId = filter_var(post_string($_POST, 'installation_id'), FILTER_VALIDATE_INT);
                if ($installationId === false || $installationId < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator instalacji demo.');
                }
                if ($action === 'set_demo_installation_expiry') {
                    $expiry = normalize_admin_demo_license_expiry(post_string($_POST, 'license_expires_on'));
                    $installationExists = $pdo->prepare('SELECT id FROM demo_installations WHERE id=?');
                    $installationExists->execute([$installationId]);
                    if ($installationExists->fetchColumn() === false) {
                        throw new InvalidArgumentException('Nie znaleziono instalacji demo.');
                    }
                    $pdo->prepare('UPDATE demo_installations SET license_expires_at=? WHERE id=?')
                        ->execute([$expiry, $installationId]);
                    $notice = 'Termin ważności licencji instalacji demo został zaktualizowany.';
                } elseif ($action === 'delete_demo_installation') {
                    $deleteInstallation = $pdo->prepare('DELETE FROM demo_installations WHERE id=?');
                    $deleteInstallation->execute([$installationId]);
                    if ($deleteInstallation->rowCount() !== 1) {
                        throw new InvalidArgumentException('Nie znaleziono instalacji demo.');
                    }
                    $notice = 'Instalacja demo i przypisany do niej klucz zostały usunięte; jej token przestał działać.';
                } else {
                    $installationExists = $pdo->prepare('SELECT id FROM demo_installations WHERE id=?');
                    $installationExists->execute([$installationId]);
                    if ($installationExists->fetchColumn() === false) {
                        throw new InvalidArgumentException('Nie znaleziono instalacji demo.');
                    }
                    $revokeInstallation = $action === 'revoke_demo_installation'
                        ? $pdo->prepare('UPDATE demo_installations SET revoked_at=UTC_TIMESTAMP() WHERE id=?')
                        : $pdo->prepare('UPDATE demo_installations SET revoked_at=NULL WHERE id=?');
                    $revokeInstallation->execute([$installationId]);
                    $notice = $action === 'revoke_demo_installation'
                        ? 'Dostęp instalacji demo został cofnięty.'
                        : 'Dostęp instalacji demo został przywrócony.';
                }
            } elseif ($action === 'revoke_remote_pinger_client') {
                $clientId = filter_var(post_string($_POST, 'client_id'), FILTER_VALIDATE_INT);
                if ($clientId === false || $clientId < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator aplikacji pinger.');
                }
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('UPDATE remote_pinger_clients SET revoked_at=UTC_TIMESTAMP()
                        WHERE id=? AND revoked_at IS NULL')->execute([$clientId]);
                    $pdo->prepare('DELETE FROM remote_pinger_leases WHERE client_id=?')->execute([$clientId]);
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
                $notice = 'Dostęp wybranej aplikacji pinger został cofnięty.';
            } elseif ($action === 'rename_remote_pinger_client') {
                $clientId = filter_var(post_string($_POST, 'client_id'), FILTER_VALIDATE_INT);
                $clientName = trim(post_string($_POST, 'client_name'));
                $nameLength = utf8_length($clientName);
                if ($clientId === false || $clientId < 1 || $nameLength === null || $nameLength < 1 || $nameLength > 100) {
                    throw new InvalidArgumentException('Podaj prawidłowy identyfikator i nazwę komputera (1–100 znaków).');
                }
                $client = $pdo->prepare('SELECT id FROM remote_pinger_clients WHERE id=? AND revoked_at IS NULL');
                $client->execute([$clientId]);
                if (!$client->fetchColumn()) {
                    throw new InvalidArgumentException('Aplikacja nie ma już aktywnego dostępu.');
                }
                $pdo->prepare('UPDATE remote_pinger_clients SET client_name=? WHERE id=? AND revoked_at IS NULL')
                    ->execute([$clientName, $clientId]);
                $notice = 'Zmieniono nazwę sparowanej aplikacji.';
            } elseif ($action === 'toggle_remote_pinger_client') {
                $clientId = filter_var(post_string($_POST, 'client_id'), FILTER_VALIDATE_INT);
                $enabled = post_string($_POST, 'enabled');
                if ($clientId === false || $clientId < 1 || !in_array($enabled, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator lub status aplikacji pinger.');
                }
                $pdo->beginTransaction();
                try {
                    $update = $pdo->prepare('UPDATE remote_pinger_clients SET is_enabled=? WHERE id=? AND revoked_at IS NULL');
                    $update->execute([(int) $enabled, $clientId]);
                    if ($update->rowCount() !== 1) {
                        throw new InvalidArgumentException('Aplikacja nie ma już aktywnego dostępu.');
                    }
                    if ($enabled === '0') {
                        $pdo->prepare('DELETE FROM remote_pinger_leases WHERE client_id=?')->execute([$clientId]);
                    }
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
                if ($enabled === '0') {
                    $notice = 'Aplikacja pinger została tymczasowo wyłączona. Możesz ją ponownie włączyć bez parowania.';
                } else {
                    $notice = 'Aplikacja pinger została ponownie włączona.';
                }
            } elseif ($action === 'replace_remote_pinger_client') {
                $clientId = filter_var(post_string($_POST, 'client_id'), FILTER_VALIDATE_INT);
                if ($clientId === false || $clientId < 1) {
                    throw new InvalidArgumentException('Nieprawidłowy identyfikator aplikacji pinger.');
                }
                $pdo->beginTransaction();
                try {
                    $revoke = $pdo->prepare('UPDATE remote_pinger_clients SET revoked_at=UTC_TIMESTAMP()
                        WHERE id=? AND revoked_at IS NULL');
                    $revoke->execute([$clientId]);
                    if ($revoke->rowCount() !== 1) {
                        throw new InvalidArgumentException('Aplikacja nie ma już aktywnego dostępu.');
                    }
                    $pdo->prepare('DELETE FROM remote_pinger_leases WHERE client_id=?')->execute([$clientId]);
                    $pairCode = bin2hex(random_bytes(32));
                    $pdo->prepare('INSERT INTO remote_pinger_pairing (id,token_hash,expires_at)
                        VALUES (1,?,UTC_TIMESTAMP()+INTERVAL 15 MINUTE)
                        ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at)')
                        ->execute([hash('sha256', $pairCode)]);
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $exception;
                }
                $notice = 'Poprzedni token wyłączono. Wpisz nowy kod parowania w aplikacji Windows w ciągu 15 minut.';
            } else {
                throw new InvalidArgumentException('Nieznana operacja.');
            }
        } catch (InvalidArgumentException $exception) {
            delete_hub_software_icon($uploadedHubSoftwareIconPath);
            $uploadedHubSoftwareIconPath = null;
            $error = $exception->getMessage();
            try {
                log_application_event($pdo, 'warning', 'admin:' . $action, $exception->getMessage(), $exception);
            } catch (Throwable $loggingException) {
                error_log('Hublist could not save an admin validation event: ' . $loggingException->getMessage());
            }
        } catch (Throwable $exception) {
            delete_hub_software_icon($uploadedHubSoftwareIconPath);
            $uploadedHubSoftwareIconPath = null;
            error_log('Hublist admin operation failed: ' . $exception->getMessage());
            try {
                log_application_event($pdo, 'error', 'admin:' . $action, $exception->getMessage(), $exception);
            } catch (Throwable $loggingException) {
                error_log('Hublist could not save an admin operation error: ' . $loggingException->getMessage());
            }
            $error = in_array($action, ['save_cpanel_cron_settings', 'toggle_website_pinger_cron'], true)
                ? 'Integracja cPanel: ' . $exception->getMessage()
                : 'Nie udało się wykonać operacji. Sprawdź dane i spróbuj ponownie.';
        }
        if ($error === '' && $notice !== '') {
            $pingerClientAction = in_array($action, ['rename_remote_pinger_client', 'replace_remote_pinger_client', 'revoke_remote_pinger_client'], true);
            $demoLicenseAction = str_starts_with($action, 'set_demo_') || str_starts_with($action, 'delete_demo_')
                || in_array($action, ['revoke_demo_installation', 'restore_demo_installation'], true);
            $objectIdField = $pingerClientAction ? 'client_id'
                : ($action === 'delete_ping_review_event' ? 'event_id'
                : (str_contains($action, 'demo_invite') ? 'invite_id'
                    : (str_contains($action, 'demo_installation') ? 'installation_id' : 'id')));
            $objectId = filter_var(post_string($_POST, $objectIdField), FILTER_VALIDATE_INT);
            $objectType = $pingerClientAction ? 'pinger_client'
                : ($action === 'delete_ping_review_event' ? 'ping_review'
                : ($demoLicenseAction ? 'demo_license'
                : (str_contains($action, 'hub') || in_array($action, ['approve_hub', 'reject_hub', 'bulk_approve_hubs', 'bulk_reject_hubs'], true)
                ? 'hub'
                : (str_contains($action, 'member_review') ? 'review'
                    : (str_contains($action, 'member') ? 'user'
                        : (str_contains($action, 'download') ? 'download'
                            : (str_contains($action, 'admin_profile') || str_contains($action, 'contact_link') ? 'contact' : null)))))));
            try {
                record_admin_audit($pdo, $action, $objectType, $objectId === false || $objectId < 1 ? null : $objectId);
            } catch (PDOException $exception) {
                error_log('Hublist could not record admin action audit: ' . $exception->getMessage());
                $notice .= ' Uwaga: akcja się powiodła, ale nie udało się zapisać jej w dzienniku audytowym.';
            }
        }
    }
}

$tab = is_string($_GET['tab'] ?? null) ? $_GET['tab'] : 'dashboard';
if (!array_key_exists($tab, $adminTabNames)) {
    $tab = 'dashboard';
}
$adminView = admin_navigation_view($adminNavigationViews, $tab, $_GET['admin_view'] ?? null);
$settingsSection = is_string($_GET['section'] ?? null) ? $_GET['section'] : 'website';
if (!array_key_exists($settingsSection, $adminSettingsSections)) {
    $settingsSection = 'website';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    admin_logged_in();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_string($_POST, 'action') !== 'logout') {
    $action = post_string($_POST, 'action');
    $settingsFlashSection = match ($action) {
        'test_database_connection' => 'database',
        'save_cookie_settings' => 'cookies',
        'change_password' => 'password',
        'import_public_hubs', 'add_global_hub_feed_source', 'delete_global_hub_feed_source', 'sync_global_hublist' => 'sources',
        'create_remote_pinger_pairing', 'toggle_windows_pinger', 'revoke_remote_pinger_client',
        'rename_remote_pinger_client', 'toggle_remote_pinger_client', 'replace_remote_pinger_client',
        'rotate_demo_management', 'set_demo_invite_expiry', 'delete_demo_invite',
        'set_demo_installation_expiry', 'revoke_demo_installation', 'restore_demo_installation',
        'delete_demo_installation' => 'licenses',
        'save_settings', 'save_cpanel_cron_settings', 'toggle_website_pinger', 'toggle_website_pinger_cron',
        'manual_ping_address' => 'pinger',
        default => 'website',
    };
    $flashTab = match ($action) {
        'login' => 'dashboard',
        'delete_pending_hub', 'delete_ping_review_event' => 'pending',
        'approve_hub', 'reject_hub', 'bulk_approve_hubs', 'bulk_reject_hubs' => 'pending',
        'delete_hub', 'clear_local_hubs', 'clear_global_hubs', 'clear_all_hub_lists',
        'queue_hub_ping', 'queue_all_hub_pings',
        'issue_owner_code', 'save_hub', 'trust_hub_certificate', 'untrust_hub_certificate' => 'hubs',
        'save_download', 'delete_download', 'save_download_category', 'delete_download_category',
        'approve_download_submission', 'reject_download_submission' => 'downloads',
        'approve_member', 'suspend_member', 'restore_member', 'save_member', 'delete_member_review' => 'members',
        'create_winverli_hub', 'save_winverli_hosting', 'save_winverli_port', 'close_winverli_recovery' => 'hosting',
        'save_menu_item', 'add_menu_item', 'delete_menu_item', 'save_admin_tab_icon' => 'menu',
        'save_admin_profile', 'save_admin_contact_link', 'add_admin_contact_link', 'delete_admin_contact_link' => 'profile',
        'ban_ip', 'unban_ip' => 'visitors',
        'save_settings', 'save_cpanel_cron_settings', 'save_site_settings', 'save_cookie_settings', 'test_database_connection', 'change_password',
        'import_public_hubs', 'add_global_hub_feed_source', 'delete_global_hub_feed_source', 'sync_global_hublist' => 'settings',
        'clear_application_error_logs' => 'logs',
        'create_remote_pinger_pairing', 'toggle_windows_pinger', 'toggle_website_pinger', 'toggle_website_pinger_cron',
        'manual_ping_address', 'revoke_remote_pinger_client', 'rename_remote_pinger_client',
        'toggle_remote_pinger_client',
        'replace_remote_pinger_client', 'rotate_demo_management',
        'set_demo_invite_expiry', 'delete_demo_invite',
        'set_demo_installation_expiry', 'revoke_demo_installation', 'restore_demo_installation',
        'delete_demo_installation' => 'settings',
        'save_article_category', 'delete_article_category', 'save_article', 'delete_article', 'save_site_page' => 'articles',
        default => 'dashboard',
    };
    if ($flashTab === 'hubs') {
        $hubPage = filter_var(post_string($_POST, 'return_page') ?: '1', FILTER_VALIDATE_INT);
        if ($hubPage !== false && $hubPage > 1) {
            $flashTab .= '&page=' . $hubPage;
        }
        $hubQuery = trim(substr(post_string($_POST, 'return_q'), 0, 100));
        $hubStatus = post_string($_POST, 'return_status');
        if ($hubQuery !== '') {
            $flashTab .= '&hub_q=' . rawurlencode($hubQuery);
        }
        if (in_array($hubStatus, ['pending', 'approved', 'rejected'], true)) {
            $flashTab .= '&hub_status=' . rawurlencode($hubStatus);
        }
        $editHubId = filter_var(post_string($_POST, 'return_edit_hub'), FILTER_VALIDATE_INT);
        if ($editHubId !== false && $editHubId > 0) {
            $flashTab .= '&edit_hub=' . $editHubId;
        }
        $flashTab = 'admin.php?tab=' . $flashTab;
    } elseif ($flashTab === 'pending') {
        $pendingPage = filter_var(post_string($_POST, 'return_page') ?: '1', FILTER_VALIDATE_INT);
        $flashTab = 'admin.php?tab=pending' . ($pendingPage !== false && $pendingPage > 1 ? '&page=' . $pendingPage : '');
    } else {
        $flashTab = 'admin.php?tab=' . $flashTab;
        if ($flashTab === 'admin.php?tab=hosting') {
            $hostingReturn = match ($action) {
                'create_winverli_hub' => 'add',
                'save_winverli_hosting' => 'settings',
                'save_winverli_port' => 'hubs',
                'close_winverli_recovery' => 'requests',
                default => 'hubs',
            };
            $flashTab .= '&section=winverlihub&hosting_view=' . $hostingReturn;
        }
        if ($flashTab === 'admin.php?tab=settings') {
            $flashTab .= '&section=' . rawurlencode($settingsFlashSection);
        }
        if ($flashTab === 'admin.php?tab=downloads') {
            $downloadPageForRedirect = filter_var(post_string($_POST, 'return_page') ?: '1', FILTER_VALIDATE_INT);
            $downloadQueryForRedirect = trim(substr(post_string($_POST, 'return_q'), 0, 100));
            $downloadCategoryForRedirect = post_string($_POST, 'return_category');
            if ($downloadPageForRedirect !== false && $downloadPageForRedirect > 1) {
                $flashTab .= '&page=' . $downloadPageForRedirect;
            }
            if ($downloadQueryForRedirect !== '') {
                $flashTab .= '&download_q=' . rawurlencode($downloadQueryForRedirect);
            }
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,23}$/', $downloadCategoryForRedirect)) {
                $flashTab .= '&download_category=' . rawurlencode($downloadCategoryForRedirect);
            }
        }
        if ($flashTab === 'admin.php?tab=members' && in_array($action, ['approve_member', 'suspend_member', 'restore_member', 'save_member', 'delete_member_review'], true)) {
            $memberPageReturn = filter_var(post_string($_POST, 'return_member_page') ?: '1', FILTER_VALIDATE_INT);
            $memberQueryReturn = trim(substr(post_string($_POST, 'return_member_q'), 0, 100));
            $memberStatusReturn = post_string($_POST, 'return_member_status');
            if ($memberPageReturn !== false && $memberPageReturn > 1) {
                $flashTab .= '&members_page=' . $memberPageReturn;
            }
            if ($memberQueryReturn !== '') {
                $flashTab .= '&members_q=' . rawurlencode($memberQueryReturn);
            }
            if (in_array($memberStatusReturn, ['pending', 'approved', 'suspended'], true)) {
                $flashTab .= '&members_status=' . rawurlencode($memberStatusReturn);
            }
        }
        if ($flashTab === 'admin.php?tab=articles' && in_array($action, ['save_article_category', 'delete_article_category', 'save_article', 'delete_article', 'save_site_page'], true)) {
            $articlePageReturn = filter_var(post_string($_POST, 'return_article_page') ?: '1', FILTER_VALIDATE_INT);
            $articleQueryReturn = trim(substr(post_string($_POST, 'return_article_q'), 0, 100));
            $articleStatusReturn = post_string($_POST, 'return_article_status');
            $articleCategoryReturn = filter_var(post_string($_POST, 'return_article_category') ?: '0', FILTER_VALIDATE_INT);
            if ($articlePageReturn !== false && $articlePageReturn > 1) {
                $flashTab .= '&article_page=' . $articlePageReturn;
            }
            if ($articleQueryReturn !== '') {
                $flashTab .= '&article_q=' . rawurlencode($articleQueryReturn);
            }
            if (in_array($articleStatusReturn, ['draft', 'published'], true)) {
                $flashTab .= '&article_status=' . rawurlencode($articleStatusReturn);
            }
            if ($articleCategoryReturn !== false && $articleCategoryReturn > 0) {
                $flashTab .= '&article_category=' . $articleCategoryReturn;
            }
        }
    }
    $flashTab = admin_navigation_return_url($flashTab, $tab, $adminView);
    $_SESSION['admin_flash'] = [
        'kind' => $error !== '' ? 'error' : 'success',
        'message' => $error !== '' ? $error : $notice,
    ];
    if (in_array($action, ['create_remote_pinger_pairing', 'replace_remote_pinger_client'], true)
        && $error === '' && isset($pairCode)) {
        $_SESSION['admin_flash']['pairing_code'] = $pairCode;
    }
    if ($action === 'rotate_demo_management' && $error === '' && isset($demoKey)) {
        $_SESSION['admin_flash']['demo_key'] = $demoKey;
    }
    if ($action === 'manual_ping_address' && is_array($manualPingResult)) {
        $_SESSION['admin_flash']['manual_ping_result'] = $manualPingResult;
    }
    redirect($flashTab);
}

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);
if (is_array($flash) && is_string($flash['message'] ?? null)) {
    if (($flash['kind'] ?? '') === 'error') {
        $error = $flash['message'];
    } else {
        $notice = $flash['message'];
    }
    if (is_string($flash['pairing_code'] ?? null)
        && preg_match('/^[a-f0-9]{64}$/', $flash['pairing_code'])) {
        $remotePingerPairingCode = $flash['pairing_code'];
    }
    if (is_string($flash['demo_key'] ?? null)
        && preg_match('/^[a-f0-9]{64}$/', $flash['demo_key'])) {
        $demoManagementKey = $flash['demo_key'];
    }
    if (is_array($flash['manual_ping_result'] ?? null)) {
        $manualPingResult = $flash['manual_ping_result'];
    }
}

if (!admin_logged_in()) {
    page_start('Logowanie administratora');
    ?>
    <main><section class="panel" style="max-width:520px;margin:48px auto">
        <h1>Panel administratora</h1>
        <p class="muted">Administrator może zalogować się loginem lub e-mailem zatwierdzonego konta z rolą administratora. Nadal działa też osobne konto głównego administratora.</p>
        <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <form method="post" class="grid">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="login">
            <label class="field full">Login lub e-mail administratora<input name="username" autocomplete="username" required></label>
            <label class="field full">Hasło<input name="password" type="password" autocomplete="current-password" required></label>
            <div class="field full"><button type="submit">Zaloguj</button></div>
        </form>
    </section></main>
    <?php page_end(); exit;
}

$counts = $pdo->query(
    "SELECT
        SUM(status='pending') AS pending,
        SUM(status='approved') AS approved,
        SUM(status='rejected') AS rejected,
        SUM(status='approved' AND pinger_status='online') AS online,
        SUM(status='approved' AND pinger_status IS NOT NULL AND pinger_status<>'online') AS ping_failures,
        SUM(created_at >= UTC_DATE()) AS hubs_added_today,
        (SELECT COUNT(*) FROM downloads WHERE moderation_status='approved') AS downloads,
        (SELECT COUNT(*) FROM downloads WHERE moderation_status='pending') AS pending_downloads,
        (SELECT COUNT(*) FROM users) AS members,
        (SELECT COUNT(*) FROM users WHERE status='pending') AS pending_members,
        (SELECT COUNT(*) FROM hub_reviews) AS hub_reviews,
        (SELECT COUNT(*) FROM visitor_sessions WHERE last_seen >= UTC_TIMESTAMP() - INTERVAL 5 MINUTE) AS visitors,
        (SELECT COUNT(*) FROM site_articles WHERE status='published') AS published_articles,
        (SELECT COUNT(*) FROM navigation_items WHERE is_active=1) AS menu_items,
        (SELECT COUNT(*) FROM admin_contact_links) AS contact_links,
        (SELECT request_count FROM demo_download_stats
            WHERE download_key='panel-direct-connect-demo-windows') AS demo_downloads,
        (SELECT request_count FROM demo_download_stats
            WHERE download_key='panel-direct-connect-client-demo-windows') AS demo_client_downloads
     FROM hubs"
)->fetch();
$pdo->exec('DELETE FROM admin_quick_ping_events
    WHERE checked_at < UTC_TIMESTAMP() - INTERVAL 24 HOUR');
$pdo->exec('DELETE FROM website_quick_ping_events
    WHERE checked_at < UTC_TIMESTAMP() - INTERVAL 24 HOUR');
$pendingQuickPingCount = (int) $pdo->query(
    'SELECT (SELECT COUNT(*) FROM admin_quick_ping_events WHERE checked_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR)
          + (SELECT COUNT(*) FROM website_quick_ping_events WHERE checked_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR)'
)->fetchColumn();
$pendingHubCount = (int) ($counts['pending'] ?? 0);
$pendingCount = $pendingHubCount + $pendingQuickPingCount;
$hubCount = (int) ($counts['approved'] ?? 0) + (int) ($counts['pending'] ?? 0) + (int) ($counts['rejected'] ?? 0);
$globalHubCount = (int) $pdo->query('SELECT COUNT(*) FROM global_hubs')->fetchColumn();
$pageSize = 30;
$pageNumber = filter_var(is_string($_GET['page'] ?? null) ? $_GET['page'] : '1', FILTER_VALIDATE_INT);
$pageNumber = $pageNumber === false ? 1 : max(1, $pageNumber);
$pending = [];
$pendingQuickPingEvents = [];
$pendingPages = max(1, (int) ceil($pendingHubCount / $pageSize));
$pendingPage = min($pageNumber, $pendingPages);
$hubRows = [];
$hubQuery = trim(substr(is_string($_GET['hub_q'] ?? null) ? $_GET['hub_q'] : '', 0, 100));
$hubStatus = is_string($_GET['hub_status'] ?? null) ? $_GET['hub_status'] : '';
if (!in_array($hubStatus, ['pending', 'approved', 'rejected'], true)) {
    $hubStatus = '';
}
$hubCountFiltered = 0;
$hubPages = 1;
$hubPage = $pageNumber;
$dashboardRecentHubs = [];
$dashboardRecentPings = [];
$dashboardAudit = [];
$adminProfile = [
    'private_name' => '',
    'private_email' => '',
    'private_phone' => '',
    'public_name' => '',
    'public_bio' => '',
    'public_email' => '',
    'public_gadu_gadu' => '',
    'show_email' => 0,
    'show_gadu_gadu' => 0,
];
$adminContactLinks = [];
$downloadRows = [];
$pendingDownloadRows = [];
$memberRows = [];
$memberReviewRows = [];
$memberEdit = null;
$memberQuery = trim(substr(is_string($_GET['members_q'] ?? null) ? $_GET['members_q'] : '', 0, 100));
$memberStatusFilter = is_string($_GET['members_status'] ?? null) ? $_GET['members_status'] : '';
if (!in_array($memberStatusFilter, ['pending', 'approved', 'suspended'], true)) {
    $memberStatusFilter = '';
}
$memberPageRaw = filter_var(is_string($_GET['members_page'] ?? null) ? $_GET['members_page'] : '1', FILTER_VALIDATE_INT);
$memberPage = $memberPageRaw === false ? 1 : max(1, $memberPageRaw);
$memberPageSize = 30;
$memberPages = 1;
$memberCount = 0;
$articleRows = [];
$articleCategories = [];
$articleEdit = null;
$articleCategoryEdit = null;
$sitePageRows = [];
$sitePageEdit = null;
$articleQuery = trim(substr(is_string($_GET['article_q'] ?? null) ? $_GET['article_q'] : '', 0, 100));
$articleCategoryFilter = filter_var(is_string($_GET['article_category'] ?? null) ? $_GET['article_category'] : '0', FILTER_VALIDATE_INT);
$articleCategoryFilter = $articleCategoryFilter === false ? 0 : max(0, $articleCategoryFilter);
$articleStatusFilter = is_string($_GET['article_status'] ?? null) ? $_GET['article_status'] : '';
if (!in_array($articleStatusFilter, ['draft', 'published'], true)) {
    $articleStatusFilter = '';
}
$articlePageRaw = filter_var(is_string($_GET['article_page'] ?? null) ? $_GET['article_page'] : '1', FILTER_VALIDATE_INT);
$articlePage = $articlePageRaw === false ? 1 : max(1, $articlePageRaw);
$articlePages = 1;
$articleCount = 0;
$articleEditId = filter_var(is_string($_GET['edit_article'] ?? null) ? $_GET['edit_article'] : null, FILTER_VALIDATE_INT);
$downloadCategories = [];
$downloadCategoryRows = [];
if ($tab === 'dashboard') {
    $dashboardRecentHubs = $pdo->query(
        'SELECT id,name,status,created_at FROM hubs ORDER BY created_at DESC,id DESC LIMIT 5'
    )->fetchAll();
    if ($pdo->query("SHOW TABLES LIKE 'demo_installations'")->fetchColumn()) {
        upgrade_demo($pdo);
        $dashboardDemoInstallations = $pdo->query('SELECT display_name,demo_type,last_ip,last_seen_at,
            revoked_at,license_expires_at,
            (revoked_at IS NULL
                AND (license_expires_at IS NULL OR license_expires_at > UTC_TIMESTAMP())
                AND last_seen_at >= UTC_TIMESTAMP()-INTERVAL 5 MINUTE) AS online
            FROM demo_installations ORDER BY revoked_at IS NULL DESC,last_seen_at DESC,id DESC LIMIT 50')->fetchAll();
    } else {
        $dashboardDemoInstallations = [];
    }
    $dashboardRecentPings = $pdo->query(
        "SELECT h.id,h.name,h.pinger_status,h.last_ping_at,
                p.online_users AS measured_online_users,p.shared_bytes AS measured_shared_bytes
         FROM hubs h
         LEFT JOIN ping_history p ON p.id=(
             SELECT latest.id FROM ping_history latest
             WHERE latest.hub_id=h.id ORDER BY latest.checked_at DESC,latest.id DESC LIMIT 1
         )
         WHERE h.last_ping_at IS NOT NULL ORDER BY h.last_ping_at DESC,h.id DESC LIMIT 5"
    )->fetchAll();
    $dashboardAudit = $pdo->query('SELECT admin_name,action,object_type,object_id,created_at
        FROM admin_audit_log ORDER BY created_at DESC,id DESC LIMIT 10')->fetchAll();
    $adminLoginInfo = ['last_login_ip' => null, 'last_login_at' => null];
    if (isset($_SESSION['admin_id'])) {
        $adminLoginStmt = $pdo->prepare('SELECT last_login_ip,last_login_at FROM admins WHERE id=?');
        $adminLoginStmt->execute([$_SESSION['admin_id']]);
        $adminLoginInfo = $adminLoginStmt->fetch() ?: $adminLoginInfo;
    }
} elseif ($tab === 'logs') {
    $pdo->exec('DELETE FROM application_error_logs
        WHERE created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY');
    $errorLogPageRaw = filter_var(is_string($_GET['log_page'] ?? null) ? $_GET['log_page'] : '1', FILTER_VALIDATE_INT);
    $errorLogPage = $errorLogPageRaw === false ? 1 : max(1, $errorLogPageRaw);
    $errorLogPageSize = 50;
    $errorLogCount = (int) $pdo->query('SELECT COUNT(*) FROM application_error_logs')->fetchColumn();
    $errorLogPages = max(1, (int) ceil($errorLogCount / $errorLogPageSize));
    $errorLogPage = min($errorLogPage, $errorLogPages);
    $errorLogOffset = ($errorLogPage - 1) * $errorLogPageSize;
    $errorLogRows = $pdo->query("SELECT severity,component,message,file_name,line_number,created_at
        FROM application_error_logs ORDER BY id DESC LIMIT $errorLogPageSize OFFSET $errorLogOffset")->fetchAll();
} elseif ($tab === 'pending') {
    $pendingOffset = ($pendingPage - 1) * $pageSize;
    $pendingStmt = $pdo->query("SELECT h.*,
            p.is_online AS latest_is_online,p.online_users AS latest_online_users,
            p.shared_bytes AS latest_shared_bytes,p.operators_online AS latest_operators_online,
            p.checked_at AS latest_checked_at
        FROM hubs h
        LEFT JOIN ping_history p ON p.id=(
            SELECT latest.id FROM ping_history latest
            WHERE latest.hub_id=h.id ORDER BY latest.checked_at DESC,latest.id DESC LIMIT 1
        )
        WHERE h.status='pending'
        ORDER BY h.created_at DESC,h.id DESC LIMIT $pageSize OFFSET $pendingOffset");
    $pending = $pendingStmt->fetchAll();
    $pendingQuickPingEvents = $pdo->query(
        "SELECT event_source,event_id,protocol,host,port,hub_name,ping_status,ping_error,
                ping_ms,connect_ms,online_users,shared_bytes,operators_online,checked_at
         FROM (
             SELECT 'admin_quick' AS event_source,id AS event_id,protocol,host,port,hub_name,
                    ping_status,ping_error,ping_ms,connect_ms,online_users,shared_bytes,
                    operators_online,checked_at
             FROM admin_quick_ping_events
             WHERE checked_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR
             UNION ALL
             SELECT 'website_quick' AS event_source,id AS event_id,protocol,host,port,hub_name,
                    ping_status,ping_error,ping_ms,connect_ms,online_users,shared_bytes,
                    operators_online,checked_at
             FROM website_quick_ping_events
             WHERE checked_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR
         ) quick_events
         ORDER BY checked_at DESC,event_id DESC LIMIT 100"
    )->fetchAll();
} elseif ($tab === 'members') {
    $memberConditions = [];
    $memberParameters = [];
    if ($memberStatusFilter !== '') {
        $memberConditions[] = 'status=?';
        $memberParameters[] = $memberStatusFilter;
    }
    if ($memberQuery !== '') {
        $memberConditions[] = '(username LIKE ? OR email LIKE ? OR display_name LIKE ?)';
        $memberNeedle = '%' . $memberQuery . '%';
        array_push($memberParameters, $memberNeedle, $memberNeedle, $memberNeedle);
    }
    $memberWhere = $memberConditions === [] ? '' : ' WHERE ' . implode(' AND ', $memberConditions);
    $memberCountStmt = $pdo->prepare('SELECT COUNT(*) FROM users' . $memberWhere);
    $memberCountStmt->execute($memberParameters);
    $memberCount = (int) $memberCountStmt->fetchColumn();
    $memberPages = max(1, (int) ceil($memberCount / $memberPageSize));
    $memberPage = min($memberPage, $memberPages);
    $memberOffset = ($memberPage - 1) * $memberPageSize;
    $memberStmt = $pdo->prepare("SELECT id,email,username,display_name,status,role,created_at
        FROM users$memberWhere
        ORDER BY FIELD(status,'pending','approved','suspended'),created_at DESC,id DESC
        LIMIT $memberPageSize OFFSET $memberOffset");
    $memberStmt->execute($memberParameters);
    $memberRows = $memberStmt->fetchAll();
    $editMemberId = filter_var(is_string($_GET['edit_member'] ?? null) ? $_GET['edit_member'] : null, FILTER_VALIDATE_INT);
    if ($editMemberId !== false && $editMemberId !== null && $editMemberId > 0) {
        $editMemberStmt = $pdo->prepare('SELECT id,email,username,display_name,status,role FROM users WHERE id=?');
        $editMemberStmt->execute([$editMemberId]);
        $memberEdit = $editMemberStmt->fetch() ?: null;
    }
    $memberReviewRows = $pdo->query('SELECT r.id,r.hub_id,r.rating,r.comment,r.updated_at,u.display_name,h.name AS hub_name
        FROM hub_reviews r JOIN users u ON u.id=r.user_id JOIN hubs h ON h.id=r.hub_id
        ORDER BY r.updated_at DESC,r.id DESC LIMIT 100')->fetchAll();
} elseif ($tab === 'articles') {
    $articleCategories = $pdo->query('SELECT id,name,slug,sort_order FROM article_categories ORDER BY sort_order,name,id')->fetchAll();
    $articleWhereParts = [];
    $articleParameters = [];
    if ($articleCategoryFilter > 0) {
        $articleWhereParts[] = 'a.category_id=?';
        $articleParameters[] = $articleCategoryFilter;
    }
    if ($articleStatusFilter !== '') {
        $articleWhereParts[] = 'a.status=?';
        $articleParameters[] = $articleStatusFilter;
    }
    if ($articleQuery !== '') {
        $articleWhereParts[] = '(a.title LIKE ? OR a.slug LIKE ? OR a.summary LIKE ?)';
        $articleNeedle = '%' . $articleQuery . '%';
        array_push($articleParameters, $articleNeedle, $articleNeedle, $articleNeedle);
    }
    $articleWhere = $articleWhereParts === [] ? '' : ' WHERE ' . implode(' AND ', $articleWhereParts);
    $articleCountStmt = $pdo->prepare('SELECT COUNT(*) FROM site_articles a' . $articleWhere);
    $articleCountStmt->execute($articleParameters);
    $articleCount = (int) $articleCountStmt->fetchColumn();
    $articlePageSize = 30;
    $articlePages = max(1, (int) ceil($articleCount / $articlePageSize));
    $articlePage = min($articlePage, $articlePages);
    $articleOffset = ($articlePage - 1) * $articlePageSize;
    $articleStmt = $pdo->prepare("SELECT a.id,a.title,a.slug,a.status,a.updated_at,c.name AS category_name
        FROM site_articles a LEFT JOIN article_categories c ON c.id=a.category_id$articleWhere
        ORDER BY FIELD(a.status,'draft','published'),a.sort_order,a.updated_at DESC,a.id DESC
        LIMIT $articlePageSize OFFSET $articleOffset");
    $articleStmt->execute($articleParameters);
    $articleRows = $articleStmt->fetchAll();
    if ($articleEditId !== false && $articleEditId !== null && $articleEditId > 0) {
        $editStmt = $pdo->prepare('SELECT id,category_id,title,slug,summary,body,status,sort_order FROM site_articles WHERE id=?');
        $editStmt->execute([$articleEditId]);
        $articleEdit = $editStmt->fetch() ?: null;
    }
    $sitePageRows = $pdo->query("SELECT page_key,title,summary,updated_at FROM site_pages
        ORDER BY FIELD(page_key,'about','privacy','rules','cookies','faq')")->fetchAll();
    $editPageKey = is_string($_GET['edit_page'] ?? null) ? $_GET['edit_page'] : '';
    if (in_array($editPageKey, ['about', 'privacy', 'rules', 'cookies', 'faq'], true)) {
        $pageEditStmt = $pdo->prepare('SELECT page_key,title,summary,body_html FROM site_pages WHERE page_key=?');
        $pageEditStmt->execute([$editPageKey]);
        $sitePageEdit = $pageEditStmt->fetch() ?: null;
    }
} elseif ($tab === 'hubs') {
    $hubWhere = [];
    $hubParameters = [];
    if ($hubStatus !== '') {
        $hubWhere[] = 'status=?';
        $hubParameters[] = $hubStatus;
    }
    if ($hubQuery !== '') {
        $hubWhere[] = '(name LIKE ? OR host LIKE ? OR CAST(port AS CHAR) LIKE ?)';
        $needle = '%' . $hubQuery . '%';
        array_push($hubParameters, $needle, $needle, $needle);
    }
    $hubWhereSql = $hubWhere !== [] ? ' WHERE ' . implode(' AND ', $hubWhere) : '';
    $hubCountStmt = $pdo->prepare('SELECT COUNT(*) FROM hubs' . $hubWhereSql);
    $hubCountStmt->execute($hubParameters);
    $hubCountFiltered = (int) $hubCountStmt->fetchColumn();
    $hubPages = max(1, (int) ceil($hubCountFiltered / $pageSize));
    $hubPage = min($hubPage, $hubPages);
    $hubOffset = ($hubPage - 1) * $pageSize;
    $hubStmt = $pdo->prepare("SELECT h.*,
            p.online_users AS latest_online_users,p.shared_bytes AS latest_shared_bytes,
            p.operators_online AS latest_operators_online
        FROM hubs h
        LEFT JOIN ping_history p ON p.id=(
            SELECT latest.id FROM ping_history latest
            WHERE latest.hub_id=h.id ORDER BY latest.checked_at DESC,latest.id DESC LIMIT 1
        )" . ($hubWhere !== [] ? ' WHERE ' . implode(' AND ', $hubWhere) : '') . "
        ORDER BY h.status,h.name,h.id LIMIT $pageSize OFFSET $hubOffset");
    $hubStmt->execute($hubParameters);
    $hubRows = $hubStmt->fetchAll();
} elseif ($tab === 'polish_hubs') {
    $polishWhere = polish_global_hub_condition('g');
    $polishCount = (int) $pdo->query('SELECT COUNT(*) FROM global_hubs g WHERE ' . $polishWhere)->fetchColumn();
    $polishPageInput = filter_var(is_scalar($_GET['page'] ?? null) ? (string) $_GET['page'] : '1', FILTER_VALIDATE_INT);
    $polishPage = min(max(1, $polishPageInput === false ? 1 : $polishPageInput), max(1, (int) ceil($polishCount / 50)));
    $polishStmt = $pdo->query('SELECT g.id,g.name,g.host,g.port,g.protocol,g.country,g.measured_country,g.pinger_status,g.last_ping_at
        FROM global_hubs g WHERE ' . $polishWhere . ' ORDER BY g.name,g.id LIMIT 50 OFFSET ' . (($polishPage - 1) * 50));
    $polishRows = $polishStmt->fetchAll();
} elseif ($tab === 'downloads') {
$downloadCategories = download_categories();
$downloadCategoryRows = download_category_details();
$pendingDownloadRows = $pdo->query("SELECT d.id,d.category,d.name,d.version,d.description,d.website,d.platform,d.icon_path,d.screenshot_path,d.file_key,d.original_filename,d.file_size,d.file_sha256,d.submitter_name,d.submitter_email,d.created_at,u.display_name AS account_submitter,u.email AS account_email
    FROM downloads d LEFT JOIN users u ON u.id=d.submitter_user_id
    WHERE d.moderation_status='pending' ORDER BY d.created_at,d.id LIMIT 100")->fetchAll();
$downloadQuery = trim(substr(is_string($_GET['download_q'] ?? null) ? $_GET['download_q'] : '', 0, 100));
$downloadCategory = is_string($_GET['download_category'] ?? null) ? $_GET['download_category'] : '';
if ($downloadCategory !== '' && !array_key_exists($downloadCategory, $downloadCategories)) {
    $downloadCategory = '';
}
$downloadWhere = [];
$downloadParameters = [];
if ($downloadCategory !== '') {
    $downloadWhere[] = 'category=?';
    $downloadParameters[] = $downloadCategory;
}
if ($downloadQuery !== '') {
    $downloadWhere[] = '(name LIKE ? OR version LIKE ? OR platform LIKE ? OR website LIKE ?)';
    $needle = '%' . $downloadQuery . '%';
    array_push($downloadParameters, $needle, $needle, $needle, $needle);
}
$downloadWhereSql = $downloadWhere !== [] ? ' WHERE ' . implode(' AND ', $downloadWhere) : '';
$downloadCountStmt = $pdo->prepare('SELECT COUNT(*) FROM downloads' . $downloadWhereSql);
$downloadCountStmt->execute($downloadParameters);
$downloadCountFiltered = (int) $downloadCountStmt->fetchColumn();
$downloadPages = max(1, (int) ceil($downloadCountFiltered / $pageSize));
$downloadPage = min($pageNumber, $downloadPages);
$downloadOffset = ($downloadPage - 1) * $pageSize;
$downloadStmt = $pdo->prepare("SELECT * FROM downloads$downloadWhereSql ORDER BY category,sort_order,name LIMIT $pageSize OFFSET $downloadOffset");
$downloadStmt->execute($downloadParameters);
$downloadRows = $downloadStmt->fetchAll();
$downloadCategoryCounts = [];
foreach ($pdo->query('SELECT category,COUNT(*) AS item_count FROM downloads GROUP BY category')->fetchAll() as $categoryCount) {
    $downloadCategoryCounts[$categoryCount['category']] = (int) $categoryCount['item_count'];
}
} elseif ($tab === 'profile') {
$profileOwnerId = admin_profile_owner_id($pdo);
$profileStmt = $pdo->prepare('SELECT * FROM admin_profiles WHERE admin_id=?');
$profileStmt->execute([$profileOwnerId]);
$adminProfile = array_merge($adminProfile, $profileStmt->fetch() ?: []);
$linksStmt = $pdo->prepare('SELECT id,label,url,sort_order,is_public FROM admin_contact_links WHERE admin_id=? ORDER BY sort_order,id');
$linksStmt->execute([$profileOwnerId]);
$adminContactLinks = $linksStmt->fetchAll();
}
$menuItems = $tab === 'menu' ? navigation_items(false) : [];
$adminTabIcons = array_fill_keys(array_keys($adminTabNames), null);
$adminTabIconStmt = $pdo->query("SELECT setting_key,setting_value FROM app_settings WHERE setting_key LIKE 'admin_tab_icon_%'");
foreach ($adminTabIconStmt->fetchAll() as $setting) {
    $tabKey = substr((string) $setting['setting_key'], strlen('admin_tab_icon_'));
    if (array_key_exists($tabKey, $adminTabIcons)) {
        $adminTabIcons[$tabKey] = menu_image_path($setting['setting_value']);
    }
}
$activeVisitors = [];
$visitorHistory = [];
$bannedIps = [];
$activeVisitorCount = 0;
$visitorHistoryCount = 0;
$visitorHistoryPages = 1;
$visitorHistoryPage = 1;
$visitorPageViews24h = 0;
$visitorUniqueIps24h = 0;
$visitorTopPages = [];
$visitorHistoryIpRaw = substr(trim(is_string($_GET['history_ip'] ?? null) ? $_GET['history_ip'] : ''), 0, 45);
$visitorHistoryIp = normalize_ip_address($visitorHistoryIpRaw);
$visitorHistoryIpFilter = $visitorHistoryIpRaw !== '';
$visitorHistoryIpQuery = $visitorHistoryIp ?? $visitorHistoryIpRaw;
if ($tab === 'visitors' || $tab === 'dashboard') {
    $activeVisitorCount = (int) $counts['visitors'];
    if ($tab === 'visitors') {
        $visitorPageViews24h = (int) $pdo->query(
            'SELECT COUNT(*) FROM visitor_history WHERE visited_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR'
        )->fetchColumn();
        $visitorUniqueIps24h = (int) $pdo->query(
            'SELECT COUNT(DISTINCT ip_address) FROM visitor_history
             WHERE visited_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR'
        )->fetchColumn();
        $visitorTopPages = $pdo->query(
            'SELECT path,COUNT(*) AS views,COUNT(DISTINCT ip_address) AS unique_ips
             FROM visitor_history WHERE visited_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
             GROUP BY path ORDER BY views DESC,path ASC LIMIT 10'
        )->fetchAll();
        $activeVisitors = $pdo->query(
            "SELECT s.ip_address,s.user_agent,s.member_id,s.member_username,u.role AS member_role,
                    s.current_path,s.first_seen,s.last_seen,
                    (SELECT COUNT(*) FROM visitor_history h WHERE h.session_key=s.session_key) AS session_views
             FROM visitor_sessions s
             LEFT JOIN users u ON u.id=s.member_id
             WHERE s.last_seen >= UTC_TIMESTAMP() - INTERVAL 5 MINUTE ORDER BY s.last_seen DESC LIMIT 100"
        )->fetchAll();
        $rawHistoryPage = filter_var(is_string($_GET['history_page'] ?? null) ? $_GET['history_page'] : '1', FILTER_VALIDATE_INT);
        $visitorHistoryPage = $rawHistoryPage === false ? 1 : max(1, $rawHistoryPage);
        if ($visitorHistoryIpFilter) {
            $historyCount = $pdo->prepare('SELECT COUNT(*) FROM visitor_history WHERE ip_address=?');
            $historyCount->execute([$visitorHistoryIpQuery]);
            $visitorHistoryCount = (int) $historyCount->fetchColumn();
        } else {
            $visitorHistoryCount = (int) $pdo->query('SELECT COUNT(*) FROM visitor_history')->fetchColumn();
        }
        $visitorHistoryPages = max(1, (int) ceil($visitorHistoryCount / 100));
        $visitorHistoryPage = min($visitorHistoryPage, $visitorHistoryPages);
        $historyOffset = ($visitorHistoryPage - 1) * 100;
        if ($visitorHistoryIpFilter) {
            $historyStmt = $pdo->prepare("SELECT ip_address,user_agent,member_username,path,visited_at FROM visitor_history
                WHERE ip_address=? ORDER BY visited_at DESC LIMIT 100 OFFSET $historyOffset");
            $historyStmt->execute([$visitorHistoryIpQuery]);
            $visitorHistory = $historyStmt->fetchAll();
        } else {
            $visitorHistory = $pdo->query("SELECT ip_address,user_agent,member_username,path,visited_at FROM visitor_history
                ORDER BY visited_at DESC LIMIT 100 OFFSET $historyOffset")->fetchAll();
        }
        $bannedIps = $pdo->query('SELECT ip_address,reason,created_at FROM ip_bans ORDER BY created_at DESC LIMIT 200')->fetchAll();
    }
}
$pingerSettings = [
    'pinger_nick' => 'Hublist-Pinger',
    'pinger_description' => 'Hublist pinger',
    'pinger_password' => '',
    'pinger_version' => '1,0091',
    'pinger_email' => '',
    'pinger_connection' => 'DSL',
    'pinger_interval' => '48',
    'pinger_pending_interval' => '1440',
    'pinger_global_interval' => '180',
    'website_pinger_enabled' => '0',
    'local_hub_measurements_enabled' => '1',
    'global_hub_measurements_enabled' => '1',
    'polish_hub_measurements_enabled' => '1',
    'pinger_reconnect_seconds' => '90',
    'pinger_tag_client' => 'HublistPinger',
    'pinger_tag_version' => '1.0',
    'pinger_tag_mode' => 'P',
    'pinger_tag_hubs' => '1/0/0',
    'pinger_tag_slots' => '1',
    'pinger_presence_seconds' => '10',
];
$siteAdminSettings = site_settings($pdo);
$demoInstallations = [];
$demoInstallationGroups = [];
$demoInvites = [];
if ($tab === 'settings' && $settingsSection === 'licenses'
    && $pdo->query("SHOW TABLES LIKE 'demo_installations'")->fetchColumn()) {
    upgrade_demo($pdo);
    $demoInstallations = $pdo->query('SELECT id,display_name,demo_type,license_key,created_at,last_seen_at,last_ip,
        revoked_at,license_expires_at,hub_running,dc_client_running,winverlihub_instances_json,
        (revoked_at IS NULL
            AND (license_expires_at IS NULL OR license_expires_at > UTC_TIMESTAMP())
            AND last_seen_at >= UTC_TIMESTAMP()-INTERVAL 5 MINUTE) AS online
        FROM demo_installations ORDER BY id DESC LIMIT 1000')->fetchAll();
    $demoInstallationGroups = [
        ['title' => 'Demo huba', 'empty' => 'Brak aktywowanych instalacji demo huba.',
            'installations' => array_values(array_filter($demoInstallations,
                static fn (array $installation): bool => ($installation['demo_type'] ?? 'hub') !== 'dc_client'))],
        ['title' => 'Demo klienta DC', 'empty' => 'Brak aktywowanych instalacji demo klienta DC.',
            'installations' => array_values(array_filter($demoInstallations,
                static fn (array $installation): bool => ($installation['demo_type'] ?? 'hub') === 'dc_client'))],
    ];
    $demoInvites = $pdo->query('SELECT id,code_encrypted,created_at,expires_at,used_at,license_expires_at
        FROM demo_invites ORDER BY id DESC LIMIT 1000')->fetchAll();
    foreach ($demoInvites as &$demoInvite) {
        $demoInvite['code'] = $demoInvite['used_at'] === null
            && strtotime((string) $demoInvite['expires_at'] . ' UTC') > time()
            && ($demoInvite['license_expires_at'] === null
                || strtotime((string) $demoInvite['license_expires_at'] . ' UTC') > time())
            && is_string($demoInvite['code_encrypted'])
            ? decrypt_secret_value($demoInvite['code_encrypted'])
            : null;
        unset($demoInvite['code_encrypted']);
    }
    unset($demoInvite);
}
$globalHubFeedSources = $tab === 'settings' && $settingsSection === 'sources'
    ? $pdo->query('SELECT id,source_name,feed_url,feed_format,is_builtin,last_checked_at,last_feed_generated_at,last_error
        FROM global_hub_feed_sources ORDER BY is_builtin DESC,source_name')->fetchAll()
    : [];
$remotePingerClients = ($tab === 'dashboard' || ($tab === 'settings' && in_array($settingsSection, ['licenses', 'pinger'], true)))
    ? $pdo->query('SELECT id,client_name,token_hash,created_at,last_seen_at,last_ip,is_enabled,
        worker_running,worker_seen_at,
        (last_seen_at >= UTC_TIMESTAMP()-INTERVAL 5 MINUTE) AS online,
        (is_enabled=1 AND worker_running=1 AND worker_seen_at >= UTC_TIMESTAMP()-INTERVAL 3 MINUTE) AS pinger_active
        FROM remote_pinger_clients WHERE revoked_at IS NULL ORDER BY last_seen_at DESC,id DESC')->fetchAll()
    : [];
$windowsPingerEnabled = true;
$websitePingerEnabled = true;
$websitePingerCronEnabled = false;
$localHubMeasurementsEnabled = true;
if ($tab === 'dashboard' || ($tab === 'settings' && in_array($settingsSection, ['licenses', 'pinger'], true))) {
    $windowsPingerEnabled = windows_pinger_enabled($pdo);
    $websitePingerEnabled = website_pinger_enabled($pdo);
    $websitePingerCronSetting = $pdo->query(
        "SELECT setting_value FROM app_settings WHERE setting_key='website_pinger_cron_enabled'"
    )->fetchColumn();
    $websitePingerCronEnabled = $websitePingerCronSetting === false
        ? $websitePingerEnabled
        : (string) $websitePingerCronSetting === '1';
    $localMeasurementSetting = $pdo->query(
        "SELECT setting_value FROM app_settings WHERE setting_key='local_hub_measurements_enabled'"
    )->fetchColumn();
    $localHubMeasurementsEnabled = $localMeasurementSetting === false
        || (string) $localMeasurementSetting !== '0';
}
$activeWindowsPingerCount = count(array_filter(
    $remotePingerClients,
    static fn(array $client): bool => (int) $client['pinger_active'] === 1
));
$websiteCronStatus = !$localHubMeasurementsEnabled
    ? 'WYŁĄCZONY w ustawieniach pomiarów'
    : (!$websitePingerEnabled
        ? 'WYŁĄCZONY przełącznikiem Pinger WWW'
        : (!$websitePingerCronEnabled
            ? 'OCZEKUJE — cron cPanel jest wyłączony'
            : 'WŁĄCZONY niezależnie od aplikacji Windows'));
$pingerSettingsStmt = $tab === 'settings' && $settingsSection === 'pinger'
    ? $pdo->query("SELECT setting_key,setting_value FROM app_settings WHERE setting_key IN
        ('pinger_nick','pinger_description','pinger_password','pinger_version','pinger_email','pinger_connection','pinger_interval','pinger_pending_interval',
         'pinger_global_interval','pinger_reconnect_seconds',
         'website_pinger_enabled',
         'local_hub_measurements_enabled',
         'global_hub_measurements_enabled','polish_hub_measurements_enabled',
         'pinger_tag_client','pinger_tag_version','pinger_tag_mode','pinger_tag_hubs','pinger_tag_slots','pinger_presence_seconds')")
    : false;
$pingerPasswordConfigured = false;
foreach ($pingerSettingsStmt ? $pingerSettingsStmt->fetchAll() : [] as $setting) {
    if ($setting['setting_key'] === 'pinger_password') {
        $pingerPasswordConfigured = decrypt_secret_value((string) $setting['setting_value']) !== '';
        continue;
    }
    if (array_key_exists($setting['setting_key'], $pingerSettings)) {
        $pingerSettings[$setting['setting_key']] = (string) $setting['setting_value'];
    }
    $cpanelCronSettings = $tab === 'settings' && $settingsSection === 'pinger'
        ? cpanel_cron_settings($pdo)
        : ['host' => '', 'username' => '', 'token' => '', 'php' => ''];
    $cpanelCronConfigured = $cpanelCronSettings['host'] !== ''
        && $cpanelCronSettings['username'] !== ''
        && $cpanelCronSettings['token'] !== ''
        && $cpanelCronSettings['php'] !== '';
}
$editHubId = $tab === 'hubs' ? filter_var(is_string($_GET['edit_hub'] ?? null) ? $_GET['edit_hub'] : '', FILTER_VALIDATE_INT) : false;
$editHub = null;
if ($editHubId) {
    $stmt = $pdo->prepare('SELECT * FROM hubs WHERE id=?');
    $stmt->execute([$editHubId]);
    $editHub = $stmt->fetch() ?: null;
    if ($editHub !== null) {
        $endpointStmt = $pdo->prepare('SELECT protocol,host,port FROM hub_endpoints
            WHERE hub_id=? ORDER BY sort_order,id');
        $endpointStmt->execute([$editHubId]);
        $storedEndpoints = $endpointStmt->fetchAll();
        if ($storedEndpoints !== []) {
            $editHub['protocol'] = $storedEndpoints[0]['protocol'];
            $editHub['host'] = $storedEndpoints[0]['host'];
            $editHub['port'] = $storedEndpoints[0]['port'];
            $editHub['additional_endpoints'] = implode("\n", array_map(
                static fn (array $endpoint): string => $endpoint['protocol'] . ' ' . $endpoint['host'] . ' ' . $endpoint['port'],
                array_slice($storedEndpoints, 1)
            ));
        }
    }
}
$editDownloadId = $tab === 'downloads' ? filter_var(is_string($_GET['edit_download'] ?? null) ? $_GET['edit_download'] : '', FILTER_VALIDATE_INT) : false;
$editDownload = null;
if ($editDownloadId) {
    $stmt = $pdo->prepare('SELECT * FROM downloads WHERE id=?');
    $stmt->execute([$editDownloadId]);
    $editDownload = $stmt->fetch() ?: null;
}

$GLOBALS['admin_dashboard_stats'] = $tab === 'dashboard' ? [
    ['value' => $pendingCount, 'label' => 'Do moderacji'],
    ['value' => (int) $counts['approved'], 'label' => 'Opublikowane huby'],
    ['value' => (int) $counts['online'], 'label' => 'Dostępne huby'],
    ['value' => (int) $counts['ping_failures'], 'label' => 'Nieudane pingi'],
    ['value' => (int) $counts['visitors'], 'label' => 'Odwiedzający'],
    ['value' => (int) $counts['pending_members'], 'label' => 'Konta oczekujące'],
    ['value' => (int) $counts['hubs_added_today'], 'label' => 'Huby dzisiaj'],
    ['value' => (int) $counts['downloads'], 'label' => 'Pliki do pobrania'],
    ['value' => (int) $counts['demo_downloads'], 'label' => 'Żądania pobrania demo'],
    ['value' => (int) $counts['demo_client_downloads'], 'label' => 'Żądania pobrania demo klienta DC'],
] : null;
$GLOBALS['admin_header_context'] = [
    'title' => $tab === 'settings' ? $adminSettingsSections[$settingsSection] : $adminTabNames[$tab],
    'signed_in' => (string) $_SESSION['admin_name'],
    'last_login' => $tab === 'dashboard'
        ? utc_datetime($adminLoginInfo['last_login_at'] ?? null) . ' · IP ' . ($adminLoginInfo['last_login_ip'] ?? 'Brak danych')
        : null,
];
page_start('Panel administracyjny');
?>
<main>
    <?php
    $adminTabGroups = [
        'Huby i moderacja' => ['pending', 'hubs', 'polish_hubs'],
        'Hosting' => ['hosting'],
        'Zawartość strony' => ['downloads', 'articles', 'menu'],
        'Użytkownicy' => ['members', 'visitors'],
        'Ustawienia systemu' => ['settings', 'logs'],
    ];
    $tabGlyphs = ['dashboard' => '▦', 'pending' => '◷', 'hubs' => '◎', 'polish_hubs' => 'PL', 'hosting' => 'H', 'downloads' => '↓', 'articles' => '▤', 'members' => '♙', 'visitors' => '♙', 'menu' => '☷', 'profile' => '♙', 'settings' => '⚙', 'logs' => '!'];
    ?>
    <div class="admin-shell">
        <aside class="admin-sidebar">
            <div class="admin-sidebar-heading"><span>Zaplecze witryny</span><strong>Hublist.pl</strong></div>
            <nav class="admin-sidebar-nav" aria-label="Nawigacja panelu administracyjnego">
                <div class="admin-tab-group admin-tab-group-dashboard">
                    <a class="admin-tab<?= $tab === 'dashboard' ? ' is-current' : '' ?>" href="?tab=dashboard" <?= $tab === 'dashboard' ? 'aria-current="page"' : '' ?>>
                        <?php if ($adminTabIcons['dashboard'] !== null): ?><img class="admin-tab-icon" src="<?= e($adminTabIcons['dashboard']) ?>" alt=""><?php else: ?><span aria-hidden="true"><?= $tabGlyphs['dashboard'] ?></span><?php endif; ?>
                        <span><?= e($adminTabNames['dashboard']) ?></span>
                    </a>
                </div>
                <?php foreach ($adminTabGroups as $groupName => $groupTabs): ?>
                    <section class="admin-tab-group" aria-label="<?= e($groupName) ?>">
                        <h2><?= e($groupName) ?></h2>
                        <?php foreach ($groupTabs as $tabKey): ?>
                            <?php if ($tabKey === 'hosting'): ?>
                                <a class="admin-tab<?= $tab === 'hosting' && ($_GET['hosting_view'] ?? '') !== 'settings' ? ' is-current' : '' ?>" href="?tab=hosting&amp;section=winverlihub" <?= $tab === 'hosting' && ($_GET['section'] ?? '') === 'winverlihub' && !isset($_GET['hosting_view']) ? 'aria-current="page"' : '' ?>>
                                    <?php if ($adminTabIcons['hosting'] !== null): ?><img class="admin-tab-icon" src="<?= e($adminTabIcons['hosting']) ?>" alt=""><?php else: ?><span aria-hidden="true"><?= $tabGlyphs['hosting'] ?></span><?php endif; ?>
                                    <span>WinVerliHub</span>
                                </a>
                                <nav class="admin-settings-subnav" aria-label="WinVerliHub">
                                    <?php foreach (['add' => 'Dodaj hub', 'hubs' => 'Huby', 'requests' => 'Zgłoszenia'] as $viewKey => $viewName): ?>
                                        <a href="?tab=hosting&amp;section=winverlihub&amp;hosting_view=<?= e($viewKey) ?>" <?= $tab === 'hosting' && ($_GET['section'] ?? '') === 'winverlihub' && ($_GET['hosting_view'] ?? '') === $viewKey ? 'aria-current="page"' : '' ?>><?= e($viewName) ?></a>
                                    <?php endforeach; ?>
                                </nav>
                            <?php continue; endif; ?>
                            <?php $tabName = $adminTabNames[$tabKey]; ?>
                            <?php $firstView = isset($adminNavigationViews[$tabKey]) ? array_key_first($adminNavigationViews[$tabKey]) : null; ?>
                            <a class="admin-tab<?= $tab === $tabKey || ($tabKey === 'members' && $tab === 'profile') || ($tabKey === 'settings' && $tab === 'hosting' && ($_GET['hosting_view'] ?? '') === 'settings') ? ' is-current' : '' ?>" href="<?= $tabKey === 'settings' ? '?tab=settings&amp;section=website' : '?tab=' . e($tabKey) . ($firstView !== null ? '&amp;admin_view=' . e($firstView) : '') ?>">
                                <?php if ($adminTabIcons[$tabKey] !== null): ?><img class="admin-tab-icon" src="<?= e($adminTabIcons[$tabKey]) ?>" alt=""><?php else: ?><span aria-hidden="true"><?= $tabGlyphs[$tabKey] ?></span><?php endif; ?>
                                <span><?= e($tabName) ?><?php if ($tabKey === 'pending'): ?> (<?= $pendingCount ?>)<?php elseif ($tabKey === 'hubs'): ?> (<?= $hubCount ?>)<?php elseif ($tabKey === 'downloads'): ?> (<?= (int) $counts['downloads'] ?>)<?php elseif ($tabKey === 'articles'): ?> (<?= (int) $counts['published_articles'] ?>)<?php elseif ($tabKey === 'members'): ?> (<?= (int) $counts['pending_members'] ?> oczek.)<?php elseif ($tabKey === 'visitors'): ?> (<?= (int) $counts['visitors'] ?>)<?php elseif ($tabKey === 'menu'): ?> (<?= (int) $counts['menu_items'] ?>)<?php elseif ($tabKey === 'profile'): ?> (<?= (int) $counts['contact_links'] ?>)<?php elseif ($tabKey === 'settings'): ?> (<?= (int) $counts['ping_failures'] ?>)<?php endif; ?></span>
                            </a>
                            <?php if ($tabKey === 'settings'): ?>
                                <nav class="admin-settings-subnav" aria-label="Sekcje ustawień">
                                    <?php foreach ($adminSettingsSections as $sectionKey => $sectionName): ?>
                                        <a href="?tab=settings&amp;section=<?= e($sectionKey) ?>" <?= $tab === 'settings' && $settingsSection === $sectionKey ? 'aria-current="page"' : '' ?>><?= e($sectionName) ?></a>
                                    <?php endforeach; ?>
                                    <a href="?tab=hosting&amp;section=winverlihub&amp;hosting_view=settings" <?= $tab === 'hosting' && ($_GET['section'] ?? '') === 'winverlihub' && ($_GET['hosting_view'] ?? '') === 'settings' ? 'aria-current="page"' : '' ?>>WinVerliHub</a>
                                </nav>
                            <?php elseif (isset($adminNavigationViews[$tabKey])): ?>
                                <nav class="admin-settings-subnav" aria-label="<?= e($tabName) ?>">
                                    <?php foreach ($adminNavigationViews[$tabKey] as $viewKey => $viewName): ?>
                                        <a href="?tab=<?= e($tabKey) ?>&amp;admin_view=<?= e($viewKey) ?>" <?= $tab === $tabKey && $adminView === $viewKey ? 'aria-current="page"' : '' ?>><?= e($viewName) ?></a>
                                    <?php endforeach; ?>
                                    <?php if ($tabKey === 'members'): ?>
                                        <?php foreach ($adminNavigationViews['profile'] as $viewKey => $viewName): ?>
                                            <a href="?tab=profile&amp;admin_view=<?= e($viewKey) ?>" <?= $tab === 'profile' && $adminView === $viewKey ? 'aria-current="page"' : '' ?>><?= $viewKey === 'profile' ? 'Profil i kontakt' : e($viewName) ?></a>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </nav>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </section>
                <?php endforeach; ?>
            </nav>
            <a class="admin-view-site" href="index.php"><span aria-hidden="true">↗</span> Zobacz publiczną stronę</a>
        </aside>
        <div class="admin-workspace">
            <header class="admin-toolbar">
                <div class="admin-toolbar-actions">
                    <a class="button secondary" href="index.php">Podgląd witryny</a>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="logout">
                        <button class="secondary" type="submit">Wyloguj</button>
                    </form>
                </div>
            </header>
            <?php if (isset($_GET['setup'])): ?><p class="success">Instalacja zakończona. Hublista jest gotowa; huby możesz dodać samodzielnie lub zaimportować ręcznie w ustawieniach. Zapisz adres strony i skonfiguruj pinger co 48 minut.</p><?php endif; ?>
            <?php if ($notice !== ''): ?><p class="success"><?= e($notice) ?>
                <?php if (preg_match('/\b([a-f0-9]{64})\b/', $notice, $ownerCodeMatch)): ?>
                    <button class="secondary copy-code" type="button" data-copy="<?= e($ownerCodeMatch[1]) ?>">Kopiuj kod właściciela</button>
                <?php endif; ?>
            </p><?php endif; ?>
            <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($tab === 'dashboard'): ?>
        <section class="panel"><h2>Połączenia Pinger API</h2>
            <?php if ($remotePingerClients === []): ?><p class="empty">Brak aktywnych kluczy aplikacji Pinger.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Aplikacja</th><th>Klucz API</th><th>Ostatni adres IP</th><th>Ostatni kontakt</th><th>Połączenie API</th><th>Proces pingera</th></tr></thead><tbody>
                    <?php foreach ($remotePingerClients as $remoteClient): ?><tr>
                        <td><?= e($remoteClient['client_name']) ?></td>
                        <td><code><?= e(substr($remoteClient['token_hash'], 0, 12)) ?>…</code></td>
                        <td class="address"><?= e($remoteClient['last_ip'] ?: '—') ?></td>
                        <td><?= e(utc_datetime($remoteClient['last_seen_at'])) ?></td>
                        <td><?php if ((int) $remoteClient['online'] === 1): ?><span class="ok">Online</span><?php else: ?><span class="bad">Offline</span><?php endif; ?></td>
                        <td><?php if ((int) $remoteClient['pinger_active'] === 1): ?><span class="ok">Działa</span><?php else: ?><span class="bad">Zatrzymany / brak heartbeat</span><?php endif; ?></td>
                    </tr><?php endforeach; ?>
                </tbody></table></div>
                <p class="muted">Połączenie API oznacza kontakt w ciągu 5 minut. Proces pingera jest uznawany za działający, gdy aplikacja wysłała heartbeat w ciągu 3 minut. Identyfikator klucza to fragment skrótu, nie klucz do logowania.</p>
            <?php endif; ?>
            <p class="note">Tryb pingowania WWW: <strong><?= e($websiteCronStatus) ?></strong> · aktywne procesy Windows: <?= $activeWindowsPingerCount ?>. Przełączniki WWW i Windows są niezależne.</p>
        </section>
        <section class="panel"><h2>Aktywność wersji demo</h2>
            <?php if ($dashboardDemoInstallations === []): ?><p class="empty">Brak aktywowanych instalacji demo.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Rodzaj demo</th><th>Instalacja</th><th>Adres IP ostatniego połączenia</th><th>Ostatni kontakt</th><th>Status</th></tr></thead><tbody>
                <?php foreach ($dashboardDemoInstallations as $demoInstallation): ?><tr>
                    <td><?= ($demoInstallation['demo_type'] ?? 'hub') === 'dc_client' ? 'Klient DC' : 'Hub' ?></td>
                    <td><?= e($demoInstallation['display_name']) ?></td>
                    <td class="address"><?= e($demoInstallation['last_ip'] ?: '—') ?></td>
                    <td><?= e(utc_datetime($demoInstallation['last_seen_at'])) ?></td>
                    <td><?php if ($demoInstallation['revoked_at'] !== null): ?>Cofnięty<?php elseif ((int) $demoInstallation['online'] === 1): ?>Online<?php else: ?>Offline<?php endif; ?></td>
                </tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
        <section class="panel"><h2>Ostatnie akcje administratorów</h2>
            <?php if ($dashboardAudit === []): ?><p class="empty">Brak wpisów w dzienniku audytowym.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Administrator</th><th>Akcja</th><th>Obiekt</th><th>Data</th></tr></thead><tbody>
                <?php foreach ($dashboardAudit as $audit): ?><tr>
                    <td><?= e($audit['admin_name']) ?></td><td><?= e($audit['action']) ?></td>
                    <td><?= e($audit['object_type'] ?? '—') ?><?= $audit['object_id'] ? ' #' . (int) $audit['object_id'] : '' ?></td>
                    <td><?= e(utc_datetime($audit['created_at'])) ?></td>
                </tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
        <section class="panel"><h2>Najnowsze huby w katalogu</h2>
            <?php if ($dashboardRecentHubs === []): ?><p class="empty">Brak hubów w katalogu.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Hub</th><th>Status</th><th>Dodano</th></tr></thead><tbody>
                <?php foreach ($dashboardRecentHubs as $hub): ?><tr>
                    <td><a href="?tab=hubs&amp;edit_hub=<?= (int) $hub['id'] ?>"><?= e($hub['name']) ?></a></td>
                    <td><?= e(match ($hub['status']) {
                        'pending' => 'Oczekuje na weryfikację',
                        'approved' => 'Zatwierdzony',
                        'rejected' => 'Odrzucony',
                        default => 'Nieznany status',
                    }) ?></td><td><?= e(utc_datetime($hub['created_at'])) ?></td>
                </tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <p><a href="?tab=pending">Otwórz kolejkę zgłoszeń (<?= $pendingCount ?>) →</a></p>
        </section>
        <section class="panel"><h2>Ostatnie pomiary pingerem</h2>
            <?php if ($dashboardRecentPings === []): ?><p class="empty">Nie wykonano jeszcze pingów.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Hub</th><th>Wynik</th><th>Sprawdzono</th></tr></thead><tbody>
                <?php foreach ($dashboardRecentPings as $hub): ?><tr>
                    <td><?= e($hub['name']) ?></td><td><?= e(hub_verification_label(
                        $hub['pinger_status'] === null ? null : (string) $hub['pinger_status'],
                        $hub['measured_online_users'],
                        $hub['measured_shared_bytes']
                    )) ?></td>
                    <td><?= e(utc_datetime($hub['last_ping_at'])) ?></td>
                </tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
    <?php elseif ($tab === 'hosting'): ?>
        <?php require __DIR__ . '/winverli_hosting_admin_view.php'; ?>
    <?php elseif ($tab === 'pending'): ?>
        <?php if (admin_view_shows($adminView, 'submissions')): ?>
        <section class="panel"><h2>Nowe zgłoszenia oczekujące na weryfikację</h2>
        <p class="note">Brak pełnych statystyk lub brak odpowiedzi przy pojedynczym pomiarze nie jest podstawą do uznania huba za zły. Taki wynik oznacza, że wymaga dalszego sprawdzenia; ping nie odrzuca zgłoszenia automatycznie.</p>
        <?php
        $pendingQuickPingStatus = is_string($_GET['quick_ping'] ?? null) ? $_GET['quick_ping'] : '';
        $pendingQuickPingHubId = filter_var(
            is_string($_GET['quick_hub'] ?? null) ? $_GET['quick_hub'] : '',
            FILTER_VALIDATE_INT
        );
        ?>
        <?php if ($pendingQuickPingStatus !== ''): ?>
            <p class="note" role="status">Ponowny pomiar zakończony: <?= e(ping_status_text($pendingQuickPingStatus)) ?><?= $pendingQuickPingHubId ? ' · hub #' . (int) $pendingQuickPingHubId : '' ?>. Sprawdź dostępne statystyki poniżej; sam wynik nie rozstrzyga o odrzuceniu.</p>
        <?php endif; ?>
        <?php if ($pending === []): ?><p class="empty">Brak zgłoszeń hubów oczekujących na weryfikację.</p><?php else: ?>
        <form method="post" id="bulk-pending-form" onsubmit="return confirm('Zastosować wybraną akcję do zaznaczonych zgłoszeń?')">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="return_page" value="<?= $pendingPage ?>">
        </form>
        <div class="actions" style="margin-bottom:12px">
            <button type="submit" form="bulk-pending-form" name="action" value="bulk_approve_hubs">Zatwierdź zaznaczone</button>
            <button class="secondary" type="submit" form="bulk-pending-form" name="action" value="bulk_reject_hubs">Odrzuć zaznaczone</button>
            <span class="muted">Zaznacz maksymalnie 100 zgłoszeń.</span>
        </div>
        <div class="table-wrap"><table><thead><tr><th><input type="checkbox" aria-label="Zaznacz wszystkie widoczne" onclick="document.querySelectorAll('.pending-hub-checkbox').forEach((item) => item.checked = this.checked)"></th><th>Hub</th><th>Adres / protokół</th><th>Wynik sprawdzenia</th><th>Dodano</th><th>Decyzja</th></tr></thead><tbody>
        <?php foreach ($pending as $hub): ?><tr>
            <td><input class="pending-hub-checkbox" type="checkbox" name="selected_ids[]" value="<?= (int) $hub['id'] ?>" form="bulk-pending-form" aria-label="Zaznacz <?= e($hub['name']) ?>"></td>
            <td><strong><span class="hub-flag" title="<?= e($hub['country'] ? 'Kraj IP: ' . $hub['country'] : 'Kraj nieustalony') ?>"><?= flag_image($hub['country']) ?></span><?= e($hub['name']) ?></strong><small><?= e($hub['country'] ?: 'Nieustalony') ?> · <?= e($hub['description']) ?></small></td>
            <td><?= e($hub['host']) ?>:<?= (int) $hub['port'] ?> <span class="proto"><?= e($hub['protocol']) ?></span></td>
            <td><?= e(hub_verification_label(
                    $hub['pinger_status'] === null ? null : (string) $hub['pinger_status'],
                    $hub['latest_online_users'],
                    $hub['latest_shared_bytes']
                )) ?>
                <?php if ($hub['latest_checked_at'] !== null): ?>
                    <small>Sprawdzono: <?= e(utc_datetime($hub['latest_checked_at'])) ?> · użytkownicy: <?= $hub['latest_online_users'] === null ? '—' : number_format((int) $hub['latest_online_users'], 0, ',', ' ') ?> · share: <?= e(pretty_bytes($hub['latest_shared_bytes'] === null ? null : (int) $hub['latest_shared_bytes'])) ?> · operatorzy: <?= $hub['latest_operators_online'] === null ? '—' : number_format((int) $hub['latest_operators_online'], 0, ',', ' ') ?></small>
                <?php endif; ?>
                <?php if ($hub['pinger_error'] !== null && $hub['pinger_error'] !== ''): ?><small><?= e($hub['pinger_error']) ?></small><?php endif; ?>
            </td>
            <td><?= e(utc_datetime($hub['created_at'])) ?></td>
            <td><div class="actions">
                <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $hub['id'] ?>"><input type="hidden" name="return_page" value="<?= $pendingPage ?>"><button name="action" value="approve_hub">Zatwierdź</button></form>
                <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $hub['id'] ?>"><input type="hidden" name="return_page" value="<?= $pendingPage ?>"><button class="secondary" name="action" value="reject_hub">Odrzuć</button></form>
                <form method="post" onsubmit="return confirm('Usunąć ten hub i jego powiązane dane z katalogu?')">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="id" value="<?= (int) $hub['id'] ?>">
                    <input type="hidden" name="return_page" value="<?= $pendingPage ?>">
                    <button class="secondary" name="action" value="delete_pending_hub">Usuń hub</button>
                </form>
                <form method="post" action="hub_ping.php">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="hub_id" value="<?= (int) $hub['id'] ?>">
                    <input type="hidden" name="return_to" value="pending">
                    <button class="secondary" type="submit">Sprawdź ponownie</button>
                </form>
            </div></td>
        </tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
        <p class="muted">Strona <?= $pendingPage ?> z <?= $pendingPages ?> · huby oczekujące: <?= $pendingHubCount ?> · szybkie pomiary do przeglądu: <?= $pendingQuickPingCount ?>.</p>
        <?php if ($pendingPages > 1): ?><nav class="pager" aria-label="Strony oczekujących">
            <?php if ($pendingPage > 1): ?><a href="?tab=pending&amp;admin_view=submissions&amp;page=<?= $pendingPage - 1 ?>">← Nowsze</a><?php endif; ?>
            <span class="muted">Strona <?= $pendingPage ?> z <?= $pendingPages ?></span>
            <?php if ($pendingPage < $pendingPages): ?><a href="?tab=pending&amp;admin_view=submissions&amp;page=<?= $pendingPage + 1 ?>">Starsze →</a><?php endif; ?>
        </nav><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'pings')): ?>
        <section class="panel">
            <h2>Szybkie pomiary do ręcznego przeglądu (<?= $pendingQuickPingCount ?>)</h2>
            <p class="muted">Szybkie pingi WWW i pomiary jednorazowe administratora są tu widoczne przez 24 godziny. Usunięcie usuwa tylko wpis z tej kolejki; nie usuwa huba z katalogu ani jego historii.</p>
            <?php if ($pendingQuickPingEvents === []): ?><p class="empty">Brak szybkich pomiarów do przeglądu.</p><?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>Hub / host</th><th>Adres / protokół</th><th>Źródło</th><th>Wynik i statystyki</th><th>Czas</th><th>Akcja</th></tr></thead>
                    <tbody><?php foreach ($pendingQuickPingEvents as $pingEvent): ?><tr>
                        <td><?= e($pingEvent['hub_name'] ?: $pingEvent['host']) ?></td>
                        <td><?= e($pingEvent['host']) ?>:<?= (int) $pingEvent['port'] ?> <span class="proto"><?= e($pingEvent['protocol']) ?></span></td>
                        <td><?= e($pingEvent['event_source'] === 'website_quick'
                            ? 'Szybki ping WWW'
                            : 'Ping wykonany przez administratora') ?></td>
                        <td><?= e(hub_verification_label(
                                (string) $pingEvent['ping_status'],
                                $pingEvent['online_users'],
                                $pingEvent['shared_bytes']
                            )) ?>
                            <small>Użytkownicy: <?= $pingEvent['online_users'] === null ? '—' : number_format((int) $pingEvent['online_users'], 0, ',', ' ') ?>
                                · share: <?= e(pretty_bytes($pingEvent['shared_bytes'] === null ? null : (int) $pingEvent['shared_bytes'])) ?>
                                · operatorzy: <?= $pingEvent['operators_online'] === null ? '—' : number_format((int) $pingEvent['operators_online'], 0, ',', ' ') ?>
                                · odpowiedź: <?= $pingEvent['ping_ms'] === null ? '—' : (int) $pingEvent['ping_ms'] . ' ms' ?></small>
                            <?php if ($pingEvent['ping_error'] !== null && $pingEvent['ping_error'] !== ''): ?><small><?= e($pingEvent['ping_error']) ?></small><?php endif; ?>
                        </td>
                        <td><?= e(utc_datetime($pingEvent['checked_at'])) ?></td>
                        <td><form method="post" onsubmit="return confirm('Usunąć tylko ten pomiar z kolejki ręcznego przeglądu?')">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="event_id" value="<?= (int) $pingEvent['event_id'] ?>">
                            <input type="hidden" name="event_source" value="<?= e($pingEvent['event_source']) ?>">
                            <button class="secondary" name="action" value="delete_ping_review_event">Usuń wpis</button>
                        </form></td>
                    </tr><?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    <?php elseif ($tab === 'members'): ?>
        <?php if (admin_view_shows($adminView, 'accounts')): ?>
        <section class="panel"><h2>Konta użytkowników</h2>
            <p class="muted">Łącznie: <?= $memberCount ?> · Oczekujące: <?= (int) $counts['pending_members'] ?>. Nowe rejestracje wymagają zatwierdzenia. Administratorzy kont mają dostęp do panelu witryny.</p>
            <form method="get" class="grid">
                <input type="hidden" name="tab" value="members">
                <input type="hidden" name="admin_view" value="accounts">
                <label class="field">Szukaj loginu, nazwy lub e-maila<input name="members_q" maxlength="100" value="<?= e($memberQuery) ?>"></label>
                <label class="field">Status<select name="members_status">
                    <option value="">Wszystkie</option>
                    <option value="pending" <?= $memberStatusFilter === 'pending' ? 'selected' : '' ?>>Oczekujące</option>
                    <option value="approved" <?= $memberStatusFilter === 'approved' ? 'selected' : '' ?>>Zatwierdzone</option>
                    <option value="suspended" <?= $memberStatusFilter === 'suspended' ? 'selected' : '' ?>>Zawieszone</option>
                </select></label>
                <div class="field"><button type="submit">Filtruj użytkowników</button></div>
            </form>
            <?php if ($memberRows === []): ?><p class="empty">Brak kont użytkowników.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Użytkownik</th><th>Rola</th><th>Status</th><th>Rejestracja</th><th>Akcje</th></tr></thead><tbody>
                    <?php foreach ($memberRows as $memberRow): ?><tr>
                        <td><strong><?= e($memberRow['display_name']) ?></strong><small>@<?= e($memberRow['username']) ?> · <?= e($memberRow['email']) ?></small></td>
                        <td><?= $memberRow['role'] === 'admin' ? 'Administrator' : 'Użytkownik' ?></td>
                        <td><?= e(member_status_label($memberRow['status'])) ?></td>
                        <td><?= e(utc_datetime($memberRow['created_at'])) ?></td>
                        <td><div class="actions">
                            <a class="button secondary" href="?tab=members&amp;admin_view=accounts&amp;edit_member=<?= (int) $memberRow['id'] ?>&amp;members_page=<?= $memberPage ?>&amp;members_q=<?= rawurlencode($memberQuery) ?>&amp;members_status=<?= e($memberStatusFilter) ?>">Edytuj</a>
                            <?php if ($memberRow['status'] === 'pending'): ?>
                                <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $memberRow['id'] ?>"><input type="hidden" name="return_member_page" value="<?= $memberPage ?>"><input type="hidden" name="return_member_q" value="<?= e($memberQuery) ?>"><input type="hidden" name="return_member_status" value="<?= e($memberStatusFilter) ?>"><button name="action" value="approve_member">Zatwierdź konto</button></form>
                            <?php elseif ($memberRow['status'] === 'approved'): ?>
                                <?php if ($memberRow['role'] === 'user'): ?>
                                    <form method="post" onsubmit="return confirm('Przejść do witryny jako ten użytkownik?')"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $memberRow['id'] ?>"><button class="secondary" name="action" value="impersonate_member">Wejdź jako użytkownik</button></form>
                                <?php endif; ?>
                                <form method="post" onsubmit="return confirm('Zawiesić to konto użytkownika?')"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $memberRow['id'] ?>"><input type="hidden" name="return_member_page" value="<?= $memberPage ?>"><input type="hidden" name="return_member_q" value="<?= e($memberQuery) ?>"><input type="hidden" name="return_member_status" value="<?= e($memberStatusFilter) ?>"><button class="secondary" name="action" value="suspend_member">Zawieś</button></form>
                            <?php else: ?>
                                <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $memberRow['id'] ?>"><input type="hidden" name="return_member_page" value="<?= $memberPage ?>"><input type="hidden" name="return_member_q" value="<?= e($memberQuery) ?>"><input type="hidden" name="return_member_status" value="<?= e($memberStatusFilter) ?>"><button name="action" value="restore_member">Przywróć konto</button></form>
                            <?php endif; ?>
                        </div></td>
                    </tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <p class="muted">Strona <?= $memberPage ?> z <?= $memberPages ?> · <?= $memberCount ?> kont.</p>
            <?php if ($memberPages > 1): ?><nav class="pager" aria-label="Strony użytkowników">
                <?php if ($memberPage > 1): ?><a href="?tab=members&amp;admin_view=accounts&amp;members_page=<?= $memberPage - 1 ?>&amp;members_q=<?= rawurlencode($memberQuery) ?>&amp;members_status=<?= e($memberStatusFilter) ?>">← Nowsze</a><?php endif; ?>
                <span class="muted">Strona <?= $memberPage ?> z <?= $memberPages ?></span>
                <?php if ($memberPage < $memberPages): ?><a href="?tab=members&amp;admin_view=accounts&amp;members_page=<?= $memberPage + 1 ?>&amp;members_q=<?= rawurlencode($memberQuery) ?>&amp;members_status=<?= e($memberStatusFilter) ?>">Starsze →</a><?php endif; ?>
            </nav><?php endif; ?>
        </section>
        <?php if (is_array($memberEdit)): ?>
            <section class="panel"><h2>Edycja konta: <?= e($memberEdit['username']) ?></h2>
                <form method="post" class="grid">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_member">
                    <input type="hidden" name="id" value="<?= (int) $memberEdit['id'] ?>">
                    <input type="hidden" name="return_member_page" value="<?= $memberPage ?>"><input type="hidden" name="return_member_q" value="<?= e($memberQuery) ?>"><input type="hidden" name="return_member_status" value="<?= e($memberStatusFilter) ?>">
                    <label class="field">Login<input name="username" pattern="[A-Za-z0-9][A-Za-z0-9_.-]{2,31}" minlength="3" maxlength="32" value="<?= e($memberEdit['username']) ?>" required></label>
                    <label class="field">Adres e-mail<input name="email" type="email" maxlength="254" value="<?= e($memberEdit['email']) ?>" required></label>
                    <label class="field">Nazwa wyświetlana<input name="display_name" minlength="2" maxlength="60" value="<?= e($memberEdit['display_name']) ?>" required></label>
                    <label class="field">Rola<select name="role" required>
                        <option value="user" <?= $memberEdit['role'] === 'user' ? 'selected' : '' ?>>Zwykły użytkownik</option>
                        <option value="admin" <?= $memberEdit['role'] === 'admin' ? 'selected' : '' ?>>Administrator witryny</option>
                    </select></label>
                    <label class="field">Status<select name="status" required>
                        <option value="pending" <?= $memberEdit['status'] === 'pending' ? 'selected' : '' ?>>Oczekuje na zatwierdzenie</option>
                        <option value="approved" <?= $memberEdit['status'] === 'approved' ? 'selected' : '' ?>>Zatwierdzone</option>
                        <option value="suspended" <?= $memberEdit['status'] === 'suspended' ? 'selected' : '' ?>>Zawieszone</option>
                    </select></label>
                    <label class="field full">Ustaw nowe hasło (pozostaw puste, aby nie zmieniać)<input name="new_password" type="password" minlength="12" maxlength="4096" autocomplete="new-password"></label>
                    <div class="field full"><button type="submit">Zapisz konto</button> <a class="button secondary" href="?tab=members&amp;admin_view=accounts&amp;members_page=<?= $memberPage ?>&amp;members_q=<?= rawurlencode($memberQuery) ?>&amp;members_status=<?= e($memberStatusFilter) ?>">Anuluj</a></div>
                </form>
            </section>
        <?php elseif (isset($_GET['edit_member'])): ?>
            <p class="error">Nie znaleziono wskazanego użytkownika.</p>
        <?php endif; ?>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'reviews')): ?>
        <section class="panel"><h2>Ostatnie opinie hubów</h2>
            <?php if ($memberReviewRows === []): ?><p class="empty">Brak opinii.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Hub</th><th>Autor</th><th>Ocena</th><th>Komentarz</th><th>Data</th><th>Moderacja</th></tr></thead><tbody>
                    <?php foreach ($memberReviewRows as $reviewRow): ?><tr>
                        <td><a href="hub.php?id=<?= (int) $reviewRow['hub_id'] ?>"><?= e($reviewRow['hub_name']) ?></a></td>
                        <td><?= e($reviewRow['display_name']) ?></td>
                        <td><?= (int) $reviewRow['rating'] ?>/5</td>
                        <td><?= e($reviewRow['comment']) ?></td>
                        <td><?= e(utc_datetime($reviewRow['updated_at'])) ?></td>
                        <td><form method="post" onsubmit="return confirm('Usunąć tę opinię?')">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $reviewRow['id'] ?>">
                            <button class="secondary" name="action" value="delete_member_review">Usuń opinię</button>
                        </form></td>
                    </tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    <?php elseif ($tab === 'polish_hubs'): ?>
        <section class="panel">
            <h2>Polskie huby z list globalnych</h2>
            <p class="muted">Dopasowanie po zmierzonym IP, domenie .pl lub nazwie. Sam kraj deklarowany przez feed nie potwierdza lokalizacji. Wpisy nie są automatycznie zatwierdzane.</p>
            <p class="muted"><?= number_format($polishCount, 0, ',', ' ') ?> wpisów · strona <?= $polishPage ?> z <?= max(1, (int) ceil($polishCount / 50)) ?></p>
            <div class="table-wrap"><table><thead><tr><th>Hub</th><th>Adres</th><th>Powód</th><th>Pomiar</th></tr></thead><tbody>
                <?php foreach ($polishRows as $hub): ?><tr>
                    <td><?= e($hub['name']) ?></td>
                    <td><?= e($hub['protocol'] . '://' . $hub['host'] . ':' . $hub['port']) ?></td>
                    <td><?= e(polish_global_hub_reason($hub)) ?></td>
                    <td><?= e($hub['pinger_status'] ?: 'Brak pomiaru') ?><?= $hub['last_ping_at'] ? ' · ' . e(utc_datetime($hub['last_ping_at'])) : '' ?></td>
                </tr><?php endforeach; ?>
                <?php if ($polishRows === []): ?><tr><td colspan="4" class="empty">Brak polskich hubów w listach globalnych.</td></tr><?php endif; ?>
            </tbody></table></div>
            <?php if ($polishCount > 50): ?><nav class="pager" aria-label="Strony polskich hubów">
                <?php if ($polishPage > 1): ?><a href="?tab=polish_hubs&amp;page=<?= $polishPage - 1 ?>">← Poprzednie</a><?php endif; ?>
                <?php if ($polishPage * 50 < $polishCount): ?><a href="?tab=polish_hubs&amp;page=<?= $polishPage + 1 ?>">Następne →</a><?php endif; ?>
            </nav><?php endif; ?>
        </section>
    <?php elseif ($tab === 'hubs'): ?>
        <?php if (admin_view_shows($adminView, 'add')): ?>
        <section class="panel"><h2>Dodaj hub ręcznie</h2>
        <form method="post" class="grid" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_hub">
            <?php render_hub_fields(); ?>
            <label class="field">Widoczność<select name="status"><option value="approved">Opublikowany</option><option value="pending">Oczekuje</option></select></label>
            <div class="field full"><button type="submit">Dodaj hub</button></div>
        </form></section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'list')): ?>
        <section class="panel">
        <h2>Zarządzaj hubami</h2>
        <p class="muted">Automatyczne pomiary są wykonywane według interwału ustawionego w panelu. Administrator może też uruchomić jednorazowy pomiar WWW dla dowolnego huba; nie używa on aplikacji Pinger Windows ani kolejki.</p>
        <?php
        $quickPingStatus = is_string($_GET['quick_ping'] ?? null) ? $_GET['quick_ping'] : '';
        $quickPingHubId = filter_var(is_string($_GET['quick_hub'] ?? null) ? $_GET['quick_hub'] : '', FILTER_VALIDATE_INT);
        $quickPingMessage = match ($quickPingStatus) {
            'online' => 'Szybki pomiar WWW zakończony: hub odpowiedział.',
            'offline', 'tls_error', 'dns_error', 'invalid_address', 'protocol_error', 'auth_required', 'rejected', 'redirected' =>
                'Szybki pomiar WWW zakończony. Wynik: ' . ping_status_text($quickPingStatus) . '.',
            'busy' => 'Inny pomiar WWW jest już uruchomiony. Spróbuj ponownie za chwilę.',
            'rate_limited' => 'Dla tego huba można uruchomić jeden pomiar WWW co 5 minut.',
            default => '',
        };
        ?>
        <?php if ($quickPingMessage !== ''): ?><p class="<?= $quickPingStatus === 'online' ? 'success' : 'note' ?>" role="status"><?= e($quickPingMessage) ?><?= $quickPingHubId ? ' (hub #' . (int) $quickPingHubId . ')' : '' ?></p><?php endif; ?>
        <form method="get" class="actions">
            <input type="hidden" name="tab" value="hubs">
            <input type="hidden" name="admin_view" value="list">
            <label>Szukaj nazwy, hosta lub portu <input type="search" name="hub_q" maxlength="100" value="<?= e($hubQuery) ?>"></label>
            <label>Status<select name="hub_status">
                <option value="">Wszystkie</option>
                <option value="pending" <?= $hubStatus === 'pending' ? 'selected' : '' ?>>Oczekuje</option>
                <option value="approved" <?= $hubStatus === 'approved' ? 'selected' : '' ?>>Opublikowany</option>
                <option value="rejected" <?= $hubStatus === 'rejected' ? 'selected' : '' ?>>Odrzucony</option>
            </select></label>
            <button type="submit">Szukaj</button>
            <a href="?tab=hubs&amp;admin_view=list">Wyczyść</a>
        </form>
        <p class="muted">Znaleziono <?= number_format($hubCountFiltered, 0, ',', ' ') ?> hubów; wyświetlam <?= count($hubRows) ?> na stronie <?= $hubPage ?> z <?= $hubPages ?>.</p>
        <details class="destructive-actions" id="clear-hub-lists"><summary>Czyszczenie list hubów</summary>
        <p class="note">Lokalna lista zawiera <?= number_format($hubCount, 0, ',', ' ') ?> hubów; HubListGlobal zawiera <?= number_format($globalHubCount, 0, ',', ' ') ?> wpisów. Polskie huby są filtrem tej samej listy globalnej, nie osobną tabelą. Synchronizacja źródeł może ponownie zaimportować skasowane wpisy.</p>
        <form method="post" class="grid" style="margin:16px 0" onsubmit="return confirm('Usunąć wszystkie lokalne huby oraz ich historię pomiarów, opinie i dane powiązane?')">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <label class="field">Wyczyść tylko katalog lokalny. Wpisz: USUN LOKALNE HUBY
                <input name="confirmation" required autocomplete="off">
            </label>
            <div class="field"><button class="secondary" name="action" value="clear_local_hubs">Wyczyść lokalną listę</button></div>
        </form>
        <form method="post" class="grid" style="margin:16px 0" onsubmit="return confirm('Usunąć wszystkie wpisy z HubListGlobal i polskiej listy? Skonfigurowane źródła zostaną zachowane i mogą ponownie zaimportować huby przy synchronizacji.')">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <label class="field">Wyczyść HubListGlobal i polskie huby. Wpisz: USUN HUBLISTGLOBAL
                <input name="confirmation" required autocomplete="off">
            </label>
            <div class="field"><button class="secondary" name="action" value="clear_global_hubs">Wyczyść listy globalne i polską</button></div>
        </form>
        <form method="post" class="grid" style="margin:16px 0" onsubmit="return confirm('To usunie lokalne, globalne i polskie huby oraz powiązane dane i bieżące migawki. Konta, ustawienia i konfiguracje źródeł zostaną zachowane. Kontynuować?')">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <label class="field">Wyczyść wszystkie trzy widoki list. Wpisz: USUN WSZYSTKIE LISTY
                <input name="confirmation" required autocomplete="off">
            </label>
            <div class="field"><button class="secondary" name="action" value="clear_all_hub_lists">Wyczyść wszystkie listy</button></div>
        </form>
        </details>
        <div class="table-wrap"><table>
        <thead><tr><th>Hub</th><th>Adres</th><th>Status</th><th>Ostatni ping</th><th>Akcje</th></tr></thead><tbody>
        <?php foreach ($hubRows as $hub): ?><tr>
            <td><strong><?= e($hub['name']) ?></strong><small><?= e($hub['description']) ?></small></td>
            <td><?= e($hub['protocol']) ?>://<?= e($hub['host']) ?>:<?= (int) $hub['port'] ?></td>
            <td><?= e(match ($hub['status']) {
                'pending' => 'Oczekuje na weryfikację',
                'approved' => 'Zatwierdzony',
                'rejected' => 'Odrzucony',
                default => 'Nieznany status',
            }) ?></td><td>
                <?= e(hub_verification_label(
                    $hub['pinger_status'] === null ? null : (string) $hub['pinger_status'],
                    $hub['latest_online_users'],
                    $hub['latest_shared_bytes']
                )) ?>
                <small>Sprawdzono: <?= e(utc_datetime($hub['last_ping_at'])) ?> · użytkownicy: <?= $hub['latest_online_users'] === null ? '—' : number_format((int) $hub['latest_online_users'], 0, ',', ' ') ?> · share: <?= e(pretty_bytes($hub['latest_shared_bytes'] === null ? null : (int) $hub['latest_shared_bytes'])) ?> · operatorzy: <?= $hub['latest_operators_online'] === null ? '—' : number_format((int) $hub['latest_operators_online'], 0, ',', ' ') ?></small>
            </td>
            <td><div class="actions"><a class="button secondary" href="?tab=hubs&amp;admin_view=list&amp;edit_hub=<?= (int) $hub['id'] ?>&amp;page=<?= $hubPage ?>&amp;hub_q=<?= rawurlencode($hubQuery) ?>&amp;hub_status=<?= rawurlencode($hubStatus) ?>">✏️ Edytuj</a>
            <form method="post" action="hub_ping.php">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="hub_id" value="<?= (int) $hub['id'] ?>">
                <input type="hidden" name="return_to" value="admin">
                <button class="secondary" type="submit">Pinguj WWW</button>
            </form>
            <form method="post" onsubmit="return confirm('Usunąć hub i jego powiązaną historię pingów?')">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $hub['id'] ?>">
                <input type="hidden" name="return_page" value="<?= $hubPage ?>"><input type="hidden" name="return_q" value="<?= e($hubQuery) ?>"><input type="hidden" name="return_status" value="<?= e($hubStatus) ?>">
                <button class="secondary" name="action" value="delete_hub">Usuń</button>
            </form><form method="post" onsubmit="return confirm('Wygenerować nowy prywatny kod właściciela? Poprzedni kod przestanie działać.')">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $hub['id'] ?>">
                <input type="hidden" name="return_page" value="<?= $hubPage ?>"><input type="hidden" name="return_q" value="<?= e($hubQuery) ?>"><input type="hidden" name="return_status" value="<?= e($hubStatus) ?>">
                <button class="secondary" name="action" value="issue_owner_code">Kod właściciela</button>
            </form></div></td>
        </tr>
        <?php if ($editHub !== null && (int) $editHub['id'] === (int) $hub['id']): ?><tr class="inline-edit-row"><td colspan="5">
            <details open><summary>Edytuj hub: <?= e($editHub['name']) ?></summary>
            <form method="post" class="grid" enctype="multipart/form-data">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_hub">
                <input type="hidden" name="id" value="<?= (int) $editHub['id'] ?>">
                <input type="hidden" name="return_page" value="<?= $hubPage ?>"><input type="hidden" name="return_q" value="<?= e($hubQuery) ?>"><input type="hidden" name="return_status" value="<?= e($hubStatus) ?>">
                <?php render_hub_fields($editHub); ?>
                <label class="field">Widoczność<select name="status">
                    <option value="approved" <?= $editHub['status'] === 'approved' ? 'selected' : '' ?>>Opublikowany</option>
                    <option value="pending" <?= $editHub['status'] === 'pending' ? 'selected' : '' ?>>Oczekuje</option>
                </select></label>
                <div class="field full"><button type="submit">Zapisz zmiany</button> <a class="button secondary" href="?<?= e(http_build_query(['tab' => 'hubs', 'admin_view' => 'list', 'page' => $hubPage, 'hub_q' => $hubQuery, 'hub_status' => $hubStatus])) ?>">Anuluj</a></div>
            </form>
            <?php
            $editHubSecure = in_array($editHub['protocol'], ['ADCS', 'NMDCS'], true);
            $editHubFingerprint = strtolower((string) ($editHub['tls_fingerprint'] ?? ''));
            $editHubTrustedFingerprint = strtolower((string) ($editHub['tls_trusted_fingerprint'] ?? ''));
            $editHubCertificateTrusted = $editHubFingerprint !== ''
                && preg_match('/^[a-f0-9]{64}$/', $editHubFingerprint)
                && hash_equals($editHubFingerprint, $editHubTrustedFingerprint);
            $editHubLastPingAt = (string) ($editHub['last_ping_at'] ?? '');
            $editHubLastPingTimestamp = $editHubLastPingAt !== ''
                ? strtotime($editHubLastPingAt . ' UTC') : false;
            $editHubTrustableMeasurement = $editHubLastPingTimestamp !== false
                && $editHubLastPingTimestamp >= time() - 86400;
            ?>
            <?php if ($editHubSecure): ?>
                <section class="field full">
                    <h3>Certyfikat TLS</h3>
                    <?php if ($editHubFingerprint !== '' && preg_match('/^[a-f0-9]{64}$/', $editHubFingerprint)): ?>
                        <p>Odcisk SHA-256: <code><?= e(strtoupper($editHubFingerprint)) ?></code></p>
                        <p><?= $editHubCertificateTrusted
                            ? 'Ten odcisk jest ręcznie zaufany.'
                            : 'Pinger odebrał ten certyfikat TLS, ale nie potwierdził jeszcze jego zaufania. Zatwierdzenie odcisku pozwala kontynuować pomiar, nawet jeśli hub nie zwrócił danych.' ?></p>
                        <?php if (!$editHubCertificateTrusted && !$editHubTrustableMeasurement): ?>
                            <p>Do zatwierdzenia potrzebny jest odcisk odczytany przez pinger w ciągu ostatnich 24 godzin. Użyj przycisku „Pinguj” na liście hubów, aby ponownie odczytać certyfikat.</p>
                        <?php endif; ?>
                        <?php if ($editHubCertificateTrusted || $editHubTrustableMeasurement): ?>
                        <form method="post" class="actions" onsubmit="return confirm('Zaufać dokładnie temu odciskowi SHA-256 dla tego huba?')">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="id" value="<?= (int) $editHub['id'] ?>">
                            <input type="hidden" name="return_page" value="<?= $hubPage ?>">
                            <input type="hidden" name="return_q" value="<?= e($hubQuery) ?>">
                            <input type="hidden" name="return_status" value="<?= e($hubStatus) ?>">
                            <input type="hidden" name="return_edit_hub" value="<?= (int) $editHub['id'] ?>">
                            <?php if ($editHubCertificateTrusted): ?>
                                <button class="secondary" name="action" value="untrust_hub_certificate">Cofnij zaufanie</button>
                            <?php elseif ($editHubTrustableMeasurement): ?>
                                <button class="secondary" name="action" value="trust_hub_certificate">Zaufaj temu certyfikatowi</button>
                            <?php endif; ?>
                        </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <p>Brak odczytanego odcisku certyfikatu. Najpierw uruchom pingowanie tego huba.</p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            </details>
        </td></tr><?php endif; endforeach; ?>
        </tbody></table></div><?php if ($hubRows === []): ?><p class="empty">Brak hubów pasujących do wybranych filtrów.</p><?php endif; ?>
        <?php if ($hubPages > 1): ?><nav class="pager" aria-label="Strony hubów">
            <?php if ($hubPage > 1): ?><a href="?<?= e(http_build_query(['tab' => 'hubs', 'admin_view' => 'list', 'page' => $hubPage - 1, 'hub_q' => $hubQuery, 'hub_status' => $hubStatus])) ?>">← Poprzednie</a><?php endif; ?>
            <span class="muted">Strona <?= $hubPage ?> z <?= $hubPages ?></span>
            <?php if ($hubPage < $hubPages): ?><a href="?<?= e(http_build_query(['tab' => 'hubs', 'admin_view' => 'list', 'page' => $hubPage + 1, 'hub_q' => $hubQuery, 'hub_status' => $hubStatus])) ?>">Następne →</a><?php endif; ?>
        </nav><?php endif; ?>
        </section>
        <?php endif; ?>
    <?php elseif ($tab === 'downloads'): ?>
        <?php if (admin_view_shows($adminView, 'demo')): ?>
        <section class="panel">
            <h2>Panel Direct Connect Demo</h2>
            <p>Żądania pobrania pliku <code>PanelDirectConnect-Demo-Windows.zip</code> od uruchomienia licznika:
                <strong><?= number_format((int) $counts['demo_downloads'], 0, ',', ' ') ?></strong>.</p>
            <p>Żądania pobrania pliku <code>PanelDirectConnect-Client-Demo-Windows.zip</code>:
                <strong><?= number_format((int) $counts['demo_client_downloads'], 0, ',', ' ') ?></strong>.</p>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'requests')): ?>
        <section class="panel">
            <h2>Zgłoszenia programów do weryfikacji (<?= count($pendingDownloadRows) ?> z maks. 100)</h2>
            <p class="note">Zatwierdzenie publikuje opis, grafiki i plik w Pobieralni. Przed akceptacją sprawdź źródło, plik i sumę SHA-256. Moderacja nie zastępuje skanowania antywirusowego ani weryfikacji licencji.</p>
            <?php if ($pendingDownloadRows === []): ?><p class="empty">Brak oczekujących zgłoszeń.</p><?php else: ?>
                <div class="download-review-list">
                    <?php foreach ($pendingDownloadRows as $submission): ?>
                        <article class="download-review">
                            <div class="download-review-heading">
                                <?php if (($reviewIcon = catalog_image_path($submission['icon_path'])) !== null): ?><img class="download-review-icon" src="<?= e($reviewIcon) ?>" alt=""><?php endif; ?>
                                <div><h3><?= e($submission['name']) ?> <small>#<?= (int) $submission['id'] ?></small></h3>
                                    <p><?= e($downloadCategories[$submission['category']] ?? $submission['category']) ?>
                                        · <?= e($submission['version'] ?: 'Wersja niepodana') ?>
                                        · <?= e($submission['platform'] ?: 'Platforma niepodana') ?>
                                        · <?= e(utc_datetime($submission['created_at'])) ?></p>
                                </div>
                            </div>
                            <p><?= nl2br(e($submission['description'])) ?></p>
                            <?php if ($submission['website'] !== ''): ?><p>Strona projektu: <a href="<?= e($submission['website']) ?>" target="_blank" rel="noopener noreferrer"><?= e($submission['website']) ?></a></p><?php endif; ?>
                            <?php if ($submission['account_submitter'] || $submission['submitter_name'] || $submission['submitter_email']): ?><p class="muted">Konto: <?= e($submission['account_submitter'] ?: 'gość') ?> · <?= e($submission['account_email'] ?: $submission['submitter_email'] ?: 'brak e-maila') ?><?php if ($submission['submitter_name']): ?> · Zgłaszający: <?= e($submission['submitter_name']) ?><?php endif; ?></p><?php endif; ?>
                            <?php if (($reviewScreenshot = catalog_image_path($submission['screenshot_path'])) !== null): ?>
                                <button class="download-screenshot preview-image" type="button" data-preview-src="<?= e($reviewScreenshot) ?>" data-preview-alt="Zrzut ekranu — <?= e($submission['name']) ?>"><img src="<?= e($reviewScreenshot) ?>" alt="" loading="lazy"><span>Powiększ zrzut ekranu</span></button>
                            <?php endif; ?>
                            <?php if ($submission['file_key']): ?>
                                <p>Plik: <strong><?= e($submission['original_filename']) ?></strong>
                                    (<?= number_format((int) $submission['file_size'] / 1048576, 2, ',', ' ') ?> MB)
                                    · SHA-256: <code class="hash-value"><?= e($submission['file_sha256']) ?></code>
                                    <a class="button secondary" href="download.php?review=<?= (int) $submission['id'] ?>">Pobierz do kontroli</a>
                                </p>
                            <?php endif; ?>
                            <div class="actions">
                                <form method="post" onsubmit="return confirm('Opublikować to zgłoszenie i udostępnić jego plik publicznie?')">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $submission['id'] ?>">
                                    <button name="action" value="approve_download_submission">Zatwierdź i opublikuj</button>
                                </form>
                                <form method="post" onsubmit="return confirm('Odrzucić zgłoszenie i trwale usunąć przesłany plik oraz grafiki?')">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $submission['id'] ?>">
                                    <button class="secondary" name="action" value="reject_download_submission">Odrzuć i usuń pliki</button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'list')): ?>
        <?php if ($editDownload !== null): ?>
        <section class="panel"><h2>Edytuj: <?= e($editDownload['name']) ?></h2>
        <form method="post" class="grid">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_download">
            <input type="hidden" name="id" value="<?= (int) $editDownload['id'] ?>">
            <input type="hidden" name="return_page" value="<?= $downloadPage ?>"><input type="hidden" name="return_q" value="<?= e($downloadQuery) ?>"><input type="hidden" name="return_category" value="<?= e($downloadCategory) ?>">
            <?php render_download_fields($editDownload); ?>
            <div class="field full"><button type="submit">Zapisz zmiany</button> <a class="button secondary" href="?<?= e(http_build_query(['tab' => 'downloads', 'admin_view' => 'list', 'page' => $downloadPage, 'download_q' => $downloadQuery, 'download_category' => $downloadCategory])) ?>">Anuluj</a></div>
        </form></section>
        <?php endif; ?>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'add')): ?>
        <section class="panel"><h2>Dodaj wpis do katalogu</h2>
        <form method="post" class="grid" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_download">
            <input type="hidden" name="return_page" value="<?= $downloadPage ?>"><input type="hidden" name="return_q" value="<?= e($downloadQuery) ?>"><input type="hidden" name="return_category" value="<?= e($downloadCategory) ?>">
            <?php render_download_fields(); ?>
            <div class="field full"><button type="submit">Dodaj do katalogu</button></div>
        </form></section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'list')): ?>
        <section class="panel"><h2>Katalog pobieralni</h2>
        <form method="get" class="actions">
            <input type="hidden" name="tab" value="downloads">
            <input type="hidden" name="admin_view" value="list">
            <label>Szukaj nazwy, wersji, platformy lub adresu <input type="search" name="download_q" maxlength="100" value="<?= e($downloadQuery) ?>"></label>
            <label>Kategoria<select name="download_category"><option value="">Wszystkie</option>
                <?php foreach ($downloadCategories as $categoryKey => $categoryName): ?><option value="<?= e($categoryKey) ?>" <?= $downloadCategory === $categoryKey ? 'selected' : '' ?>><?= e($categoryName) ?></option><?php endforeach; ?>
            </select></label>
            <button type="submit">Szukaj</button><a href="?tab=downloads&amp;admin_view=list">Wyczyść</a>
        </form>
        <p class="muted">Znaleziono <?= number_format($downloadCountFiltered, 0, ',', ' ') ?> wpisów; strona <?= $downloadPage ?> z <?= $downloadPages ?>.</p>
        <div class="table-wrap"><table class="sortable-table">
        <thead><tr><th>Kategoria</th><th>Nazwa i wersja</th><th>Oficjalny link</th><th>Kliknięcia pobrania</th><th data-sort-ignore>Akcje</th></tr></thead><tbody>
        <?php foreach ($downloadRows as $item): ?><tr>
            <td><?= e($downloadCategories[$item['category']] ?? $item['category']) ?></td>
            <td><?= e($item['name']) ?><small><?= e($item['version']) ?> · <?= e($item['platform']) ?></small></td>
            <td><a href="<?= e($item['website']) ?>" target="_blank" rel="noopener noreferrer"><?= e($item['website']) ?></a></td>
            <td><?= number_format((int) $item['download_count'], 0, ',', ' ') ?></td>
            <td><div class="actions"><a class="button secondary" href="?<?= e(http_build_query(['tab' => 'downloads', 'admin_view' => 'list', 'edit_download' => (int) $item['id'], 'page' => $downloadPage, 'download_q' => $downloadQuery, 'download_category' => $downloadCategory])) ?>">✏️ Edytuj</a><form method="post" onsubmit="return confirm('Usunąć wpis z katalogu?')">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                <input type="hidden" name="return_page" value="<?= $downloadPage ?>"><input type="hidden" name="return_q" value="<?= e($downloadQuery) ?>"><input type="hidden" name="return_category" value="<?= e($downloadCategory) ?>">
                <button class="secondary" name="action" value="delete_download">Usuń</button>
            </form></div></td>
        </tr><?php endforeach; ?>
        </tbody></table></div>
        <?php if ($downloadRows === []): ?><p class="empty">Brak wpisów pasujących do wybranych filtrów.</p><?php endif; ?>
        <?php if ($downloadPages > 1): ?><nav class="pager" aria-label="Strony pobieralni">
            <?php if ($downloadPage > 1): ?><a href="?<?= e(http_build_query(['tab' => 'downloads', 'admin_view' => 'list', 'page' => $downloadPage - 1, 'download_q' => $downloadQuery, 'download_category' => $downloadCategory])) ?>">← Poprzednie</a><?php endif; ?>
            <span class="muted">Strona <?= $downloadPage ?> z <?= $downloadPages ?></span>
            <?php if ($downloadPage < $downloadPages): ?><a href="?<?= e(http_build_query(['tab' => 'downloads', 'admin_view' => 'list', 'page' => $downloadPage + 1, 'download_q' => $downloadQuery, 'download_category' => $downloadCategory])) ?>">Następne →</a><?php endif; ?>
        </nav><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'categories')): ?>
        <section class="panel"><h2>Zarządzaj kategoriami</h2>
            <p class="muted">Kategorie zawierające wpisy można usunąć dopiero po przeniesieniu lub usunięciu tych wpisów. Licznik oznacza kliknięcia linku, a nie potwierdzone zakończenie pobierania.</p>
            <div class="grid">
                <?php foreach ($downloadCategoryRows as $categoryRow): ?>
                    <form method="post" class="grid" style="border:1px solid #dce5ee;border-radius:10px;padding:16px">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="save_download_category">
                        <input type="hidden" name="category_key" value="<?= e($categoryRow['category_key']) ?>">
                        <label class="field">Identyfikator<input value="<?= e($categoryRow['category_key']) ?>" disabled></label>
                        <label class="field">Nazwa<input name="category_name" maxlength="100" required value="<?= e($categoryRow['name']) ?>"></label>
                        <label class="field">Kolejność<input name="category_order" type="number" value="<?= (int) $categoryRow['sort_order'] ?>"></label>
                        <label class="field full">Opis kategorii<textarea name="category_description" maxlength="2000"><?= e($categoryRow['description'] ?? '') ?></textarea></label>
                        <div class="field full"><button type="submit">Zapisz kategorię</button></div>
                    </form>
                <?php endforeach; ?>
            </div>
            <h3>Dodaj kategorię</h3>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_download_category">
                <label class="field">Identyfikator<input name="category_key" maxlength="24" pattern="[a-z0-9][a-z0-9_-]{0,23}" placeholder="np. tools" required></label>
                <label class="field">Nazwa<input name="category_name" maxlength="100" required></label>
                <label class="field">Kolejność<input name="category_order" type="number" value="50"></label>
                <label class="field full">Opis kategorii<textarea name="category_description" maxlength="2000"></textarea></label>
                <div class="field full"><button type="submit">Dodaj kategorię</button></div>
            </form>
            <?php foreach ($downloadCategoryRows as $categoryRow):
                $categoryCount = $downloadCategoryCounts[$categoryRow['category_key']] ?? 0;
                if ($categoryCount === 0): ?>
                    <form method="post" onsubmit="return confirm('Usunąć pustą kategorię?')" style="display:inline-block;margin:6px 6px 0 0">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="category_key" value="<?= e($categoryRow['category_key']) ?>">
                        <button class="secondary" name="action" value="delete_download_category">Usuń pustą kategorię: <?= e($categoryRow['name']) ?></button>
                    </form>
                <?php endif;
            endforeach; ?>
        </section>
        <?php endif; ?>
    <?php elseif ($tab === 'articles'): ?>
        <?php if (admin_view_shows($adminView, 'list')): ?>
        <section class="panel">
            <h2>Artykuły i strony informacyjne</h2>
            <p class="muted">Artykuły i FAQ można edytować jako osobne wpisy oraz filtrować według kategorii; nieopublikowane szkice są widoczne wyłącznie w panelu. Treść artykułów obsługuje akapity, nagłówki <code>##</code>/<code>###</code>, listy <code>-</code> i linki <code>[etykieta](adres)</code>. Stałe strony informacyjne edytuje się w dziale „Strony informacyjne” jako ograniczony HTML.</p>
            <form method="get" class="actions">
                <input type="hidden" name="tab" value="articles">
                <input type="hidden" name="admin_view" value="list">
                <label>Szukaj tytułu/adresu<input type="search" name="article_q" maxlength="100" value="<?= e($articleQuery) ?>"></label>
                <label>Kategoria<select name="article_category">
                    <option value="0">Wszystkie kategorie</option>
                    <?php foreach ($articleCategories as $categoryRow): ?><option value="<?= (int) $categoryRow['id'] ?>" <?= $articleCategoryFilter === (int) $categoryRow['id'] ? 'selected' : '' ?>><?= e($categoryRow['name']) ?></option><?php endforeach; ?>
                </select></label>
                <label>Status<select name="article_status">
                    <option value="">Wszystkie</option>
                    <option value="draft" <?= $articleStatusFilter === 'draft' ? 'selected' : '' ?>>Szkice</option>
                    <option value="published" <?= $articleStatusFilter === 'published' ? 'selected' : '' ?>>Opublikowane</option>
                </select></label>
                <button type="submit">Filtruj</button><a href="?tab=articles&amp;admin_view=list">Wyczyść</a>
            </form>
            <p class="muted">Artykułów: <?= $articleCount ?> · strona <?= $articlePage ?> z <?= $articlePages ?>.</p>
            <?php if ($articleRows === []): ?><p class="empty">Brak artykułów w tym filtrze.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Tytuł / adres</th><th>Kategoria</th><th>Status</th><th>Aktualizacja</th><th>Akcje</th></tr></thead><tbody>
                    <?php foreach ($articleRows as $articleRow): ?><tr>
                        <td><strong><?= e($articleRow['title']) ?></strong><small><code><?= e($articleRow['slug']) ?></code></small></td>
                        <td><?= e($articleRow['category_name'] ?? 'Bez kategorii') ?></td>
                        <td><?= $articleRow['status'] === 'published' ? 'Opublikowany' : 'Szkic' ?></td>
                        <td><?= e(utc_datetime($articleRow['updated_at'])) ?></td>
                        <td><div class="actions">
                            <a class="button secondary" href="?tab=articles&amp;admin_view=list&amp;edit_article=<?= (int) $articleRow['id'] ?>&amp;article_page=<?= $articlePage ?>&amp;article_q=<?= rawurlencode($articleQuery) ?>&amp;article_status=<?= e($articleStatusFilter) ?>&amp;article_category=<?= $articleCategoryFilter ?>">Edytuj</a>
                            <?php if ($articleRow['status'] === 'published'): ?><a class="button secondary" target="_blank" rel="noopener noreferrer" href="article.php?slug=<?= rawurlencode($articleRow['slug']) ?>">Podgląd</a><?php endif; ?>
                            <form method="post" onsubmit="return confirm('Usunąć ten artykuł?')">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="article_id" value="<?= (int) $articleRow['id'] ?>">
                                <input type="hidden" name="return_article_page" value="<?= $articlePage ?>"><input type="hidden" name="return_article_q" value="<?= e($articleQuery) ?>"><input type="hidden" name="return_article_status" value="<?= e($articleStatusFilter) ?>"><input type="hidden" name="return_article_category" value="<?= $articleCategoryFilter ?>">
                                <button class="secondary" name="action" value="delete_article">Usuń</button>
                            </form>
                        </div></td>
                    </tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <?php if ($articlePages > 1): ?><nav class="pager" aria-label="Strony artykułów">
                <?php if ($articlePage > 1): ?><a href="?<?= e(http_build_query(['tab' => 'articles', 'admin_view' => 'list', 'article_page' => $articlePage - 1, 'article_q' => $articleQuery, 'article_status' => $articleStatusFilter, 'article_category' => $articleCategoryFilter])) ?>">← Nowsze</a><?php endif; ?>
                <span class="muted">Strona <?= $articlePage ?> z <?= $articlePages ?></span>
                <?php if ($articlePage < $articlePages): ?><a href="?<?= e(http_build_query(['tab' => 'articles', 'admin_view' => 'list', 'article_page' => $articlePage + 1, 'article_q' => $articleQuery, 'article_status' => $articleStatusFilter, 'article_category' => $articleCategoryFilter])) ?>">Starsze →</a><?php endif; ?>
            </nav><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'add') || ($adminView === 'list' && isset($_GET['edit_article']))): ?>
        <?php if (is_array($articleEdit)): ?><section class="panel"><h2>Edytuj artykuł: <?= e($articleEdit['title']) ?></h2><?php else: ?><section class="panel"><h2>Dodaj artykuł</h2><?php endif; ?>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_article">
                <input type="hidden" name="article_id" value="<?= (int) ($articleEdit['id'] ?? 0) ?>">
                <input type="hidden" name="return_article_page" value="<?= $articlePage ?>"><input type="hidden" name="return_article_q" value="<?= e($articleQuery) ?>"><input type="hidden" name="return_article_status" value="<?= e($articleStatusFilter) ?>"><input type="hidden" name="return_article_category" value="<?= $articleCategoryFilter ?>">
                <label class="field">Tytuł<input name="title" maxlength="180" required value="<?= e($articleEdit['title'] ?? '') ?>"></label>
                <label class="field">Adres URL (slug)<input name="slug" maxlength="190" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="np. jak-dodac-hub" required value="<?= e($articleEdit['slug'] ?? '') ?>"></label>
                <label class="field">Kategoria<select name="category_id"><option value="0">Bez kategorii</option>
                    <?php foreach ($articleCategories as $categoryRow): ?><option value="<?= (int) $categoryRow['id'] ?>" <?= (int) ($articleEdit['category_id'] ?? 0) === (int) $categoryRow['id'] ? 'selected' : '' ?>><?= e($categoryRow['name']) ?></option><?php endforeach; ?>
                </select></label>
                <label class="field">Status<select name="status"><option value="draft" <?= ($articleEdit['status'] ?? 'draft') === 'draft' ? 'selected' : '' ?>>Szkic</option><option value="published" <?= ($articleEdit['status'] ?? '') === 'published' ? 'selected' : '' ?>>Opublikowany</option></select></label>
                <label class="field full">Krótki opis / zajawka<textarea name="summary" maxlength="500"><?= e($articleEdit['summary'] ?? '') ?></textarea></label>
                <label class="field full">Treść artykułu<textarea name="body" rows="16" maxlength="100000" required><?= e($articleEdit['body'] ?? '') ?></textarea></label>
                <label class="field">Kolejność<input name="sort_order" type="number" value="<?= e(isset($articleEdit['sort_order']) ? (string) $articleEdit['sort_order'] : '0') ?>"></label>
                <div class="field full"><button type="submit">Zapisz artykuł</button><?php if (is_array($articleEdit)): ?> <a class="button secondary" href="?tab=articles&amp;admin_view=list">Anuluj edycję</a><?php endif; ?></div>
            </form>
        </section>
        <?php if (isset($_GET['edit_article']) && !is_array($articleEdit)): ?><p class="error">Nie znaleziono artykułu.</p><?php endif; ?>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'pages')): ?>
        <section class="panel">
            <h2>Strony informacyjne</h2>
            <p class="muted">Edytuj stałe podstrony w dziale Treści. Zawartość zapisuje ograniczony, bezpieczny HTML. Sekcja „Profil i kontakt” nadal zarządza danymi kontaktowymi.</p>
            <?php if ($sitePageRows === []): ?><p class="empty">Nie znaleziono stron informacyjnych.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Strona</th><th>Opis</th><th>Aktualizacja</th><th>Akcja</th></tr></thead><tbody>
                    <?php foreach ($sitePageRows as $pageRow):
                        $pageNames = ['about' => 'O serwisie', 'privacy' => 'Prywatność', 'rules' => 'Regulamin', 'cookies' => 'Ciasteczka', 'faq' => 'Wstęp do FAQ']; ?>
                        <tr>
                            <td><strong><?= e($pageNames[$pageRow['page_key']] ?? $pageRow['page_key']) ?></strong><small><?= e($pageRow['title']) ?></small></td>
                            <td><?= e($pageRow['summary']) ?></td>
                            <td><?= e(utc_datetime($pageRow['updated_at'])) ?></td>
                            <td><a class="button secondary" href="?tab=articles&amp;admin_view=pages&amp;edit_page=<?= rawurlencode($pageRow['page_key']) ?>">Edytuj</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
        <?php if (is_array($sitePageEdit)): ?>
            <section class="panel">
                <h2>Edytuj stronę: <?= e($sitePageEdit['title']) ?></h2>
                <p class="muted">Dozwolone są akapity, sekcje, nagłówki, listy, linki, pogrubienie i kod. Skrypty, formularze i niebezpieczne atrybuty są usuwane przy zapisie.</p>
                <form method="post" class="grid">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_site_page">
                    <input type="hidden" name="page_key" value="<?= e($sitePageEdit['page_key']) ?>">
                    <label class="field">Tytuł strony<input name="page_title" maxlength="180" required value="<?= e($sitePageEdit['title']) ?>"></label>
                    <label class="field full">Opis<textarea name="page_summary" maxlength="500"><?= e($sitePageEdit['summary']) ?></textarea></label>
                    <label class="field full">Treść strony (HTML)<textarea name="page_body_html" rows="20" maxlength="120000" required><?= e($sitePageEdit['body_html']) ?></textarea></label>
                    <div class="field full"><button type="submit">Zapisz stronę</button> <a class="button secondary" href="?tab=articles&amp;admin_view=pages">Anuluj</a></div>
                </form>
            </section>
        <?php elseif (isset($_GET['edit_page'])): ?><p class="error">Nie znaleziono strony do edycji.</p><?php endif; ?>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'categories')): ?>
        <section class="panel">
            <h2>Kategorie artykułów</h2>
            <p class="muted">Kategorie są pokazywane publicznie na stronie Artykuły. Usunięcie kategorii nie usuwa jej artykułów.</p>
            <?php if ($articleCategories !== []): ?><div class="grid">
                <?php foreach ($articleCategories as $categoryRow): ?><form method="post" class="grid panel" style="margin:0">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_article_category">
                    <input type="hidden" name="category_id" value="<?= (int) $categoryRow['id'] ?>">
                    <label class="field">Nazwa<input name="category_name" maxlength="80" required value="<?= e($categoryRow['name']) ?>"></label>
                    <label class="field">Slug<input name="category_slug" maxlength="90" pattern="[a-z0-9]+(-[a-z0-9]+)*" required value="<?= e($categoryRow['slug']) ?>"></label>
                    <label class="field">Kolejność<input name="category_order" type="number" value="<?= (int) $categoryRow['sort_order'] ?>"></label>
                    <div class="field full actions"><button type="submit">Zapisz kategorię</button>
                        <button class="secondary" type="submit" name="action" value="delete_article_category" onclick="return confirm('Usunąć kategorię? Artykuły pozostaną bez kategorii.')">Usuń</button>
                    </div>
                </form><?php endforeach; ?>
            </div><?php endif; ?>
            <h3>Dodaj kategorię</h3>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_article_category">
                <input type="hidden" name="category_id" value="0">
                <label class="field">Nazwa<input name="category_name" maxlength="80" required></label>
                <label class="field">Slug<input name="category_slug" maxlength="90" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="np. poradniki" required></label>
                <label class="field">Kolejność<input name="category_order" type="number" value="50"></label>
                <div class="field full"><button type="submit">Dodaj kategorię</button></div>
            </form>
        </section>
        <?php endif; ?>
    <?php elseif ($tab === 'menu'): ?>
        <?php $menuGroups = [
            'main' => 'Menu główne — nagłówek strony',
            'secondary' => 'Menu dodatkowe — pozycje z dawnego „Więcej”',
            'connect' => 'Pasek połączenia — hub i serwer REG',
        ]; ?>
        <?php if (admin_view_shows($adminView, 'items')): ?>
        <section class="panel">
            <h2>Zarządzanie menu witryny</h2>
            <p class="muted">Zarządzaj trzema osobnymi paskami widocznymi na stronie. Dla każdej pozycji możesz zmienić nazwę, adres, grupę, kolejność i widoczność. Pozycje własne można usuwać; wbudowane można wyłączać.</p>
        </section>
        <?php foreach ($menuGroups as $menuGroupKey => $menuGroupTitle):
            $groupItems = array_values(array_filter($menuItems, static fn(array $item): bool => $item['menu_group'] === $menuGroupKey)); ?>
        <section class="panel">
            <h2><?= e($menuGroupTitle) ?></h2>
            <?php if ($groupItems === []): ?><p class="empty">Brak pozycji w tej grupie.</p><?php else: ?>
            <div class="grid">
                <?php foreach ($groupItems as $item): ?>
                    <div class="panel" style="margin:0">
                        <form method="post" class="grid" enctype="multipart/form-data">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="save_menu_item">
                            <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                            <label class="field">Nazwa widoczna<input name="label" maxlength="60" required value="<?= e($item['label']) ?>"></label>
                            <label class="field"><?= $item['item_type'] === 'copy' ? 'Tekst do skopiowania' : 'Adres / URL' ?><input name="url" maxlength="500" required value="<?= e($item['url']) ?>"></label>
                            <label class="field">Pasek menu<select name="menu_group" required>
                                <?php foreach ($menuGroups as $groupKey => $groupLabel): ?><option value="<?= e($groupKey) ?>" <?= $menuGroupKey === $groupKey ? 'selected' : '' ?>><?= e($groupLabel) ?></option><?php endforeach; ?>
                            </select></label>
                            <label class="field">Rodzaj pozycji<select name="item_type" required>
                                <option value="link" <?= $item['item_type'] === 'link' ? 'selected' : '' ?>>Link / przycisk</option>
                                <option value="copy" <?= $item['item_type'] === 'copy' ? 'selected' : '' ?>>Przycisk kopiowania (tylko pasek połączenia)</option>
                            </select></label>
                            <label class="field">Kolejność<input name="sort_order" type="number" min="0" max="10000" required value="<?= (int) $item['sort_order'] ?>"></label>
                            <label class="field"><span><input type="checkbox" name="is_active" value="1" <?= (int) $item['is_active'] === 1 ? 'checked' : '' ?>> Widoczna w menu</span></label>
                            <label class="field full">Obrazek przycisku (PNG, JPG, GIF lub WebP, maks. 2 MB)
                                <input type="file" name="icon_image" accept="image/png,image/jpeg,image/gif,image/webp">
                                <?php if (($menuIcon = menu_image_path($item['icon_path'])) !== null): ?>
                                    <span class="menu-image-preview"><img src="<?= e($menuIcon) ?>" alt=""> Obecny obrazek</span>
                                    <span><input type="checkbox" name="remove_icon" value="1"> Usuń obrazek</span>
                                <?php elseif ($item['item_key'] === 'promo_hub_connect'): ?>
                                    <span class="menu-image-preview"><img src="assets/dc-client-icons/dcplusplus.png" alt=""> Domyślna ikona DC++ (możesz ją zastąpić własnym obrazkiem)</span>
                                <?php endif; ?>
                            </label>
                            <div class="field full"><button type="submit">Zapisz pozycję</button></div>
                        </form>
                        <form method="post" style="margin-top:8px" onsubmit="return confirm('<?= (int) $item['is_builtin'] === 1 ? 'Usunąć tę wbudowaną pozycję z witryny? Możesz ją później ponownie włączyć.' : 'Usunąć tę własną pozycję menu?' ?>');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete_menu_item">
                                <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                                <button class="secondary" type="submit"><?= (int) $item['is_builtin'] === 1 ? 'Usuń z witryny' : 'Usuń pozycję' ?></button>
                        </form>
                        <?php if ((int) $item['is_builtin'] === 1): ?><p class="muted">Pozycja wbudowana pozostaje w konfiguracji i można ją ponownie włączyć.</p><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'add')): ?>
        <section class="panel">
            <h2>Dodaj pozycję menu</h2>
            <p class="muted">Wybierz pasek docelowy. Linki do stron zewnętrznych muszą używać HTTPS; przycisk kopiowania przyjmuje zwykły tekst i jest dostępny na pasku połączenia. Obrazki są zapisywane lokalnie.</p>
            <form method="post" class="grid" enctype="multipart/form-data">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="add_menu_item">
                <label class="field">Nazwa widoczna<input name="label" maxlength="60" required placeholder="np. Forum"></label>
                <label class="field">Adres / tekst do skopiowania<input name="url" maxlength="500" required placeholder="np. forum.php, dchub://hub.example.org lub tekst"></label>
                <label class="field">Pasek menu<select name="menu_group" required>
                    <?php foreach ($menuGroups as $groupKey => $groupLabel): ?><option value="<?= e($groupKey) ?>"><?= e($groupLabel) ?></option><?php endforeach; ?>
                </select></label>
                <label class="field">Rodzaj pozycji<select name="item_type" required>
                    <option value="link">Link / przycisk</option>
                    <option value="copy">Przycisk kopiowania (tylko pasek połączenia)</option>
                </select></label>
                <label class="field">Kolejność<input name="sort_order" type="number" min="0" max="10000" value="100" required></label>
                <label class="field full">Obrazek przycisku (PNG, JPG, GIF lub WebP, maks. 2 MB)<input type="file" name="icon_image" accept="image/png,image/jpeg,image/gif,image/webp"></label>
                <div class="field"><button type="submit">Dodaj do menu</button></div>
            </form>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'icons')): ?>
        <section class="panel">
            <h2>Obrazki zakładek panelu</h2>
            <p class="muted">Ustaw opcjonalną grafikę dla przycisków zakładek administracyjnych. Obrazki są przechowywane lokalnie na serwerze.</p>
            <div class="grid">
                <?php foreach ($adminTabNames as $tabKey => $tabName): ?>
                    <form method="post" class="grid" enctype="multipart/form-data">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="save_admin_tab_icon">
                        <input type="hidden" name="tab_key" value="<?= e($tabKey) ?>">
                        <strong class="field full"><?= e($tabName) ?></strong>
                        <?php if ($adminTabIcons[$tabKey] !== null): ?>
                            <span class="field full menu-image-preview"><img src="<?= e($adminTabIcons[$tabKey]) ?>" alt=""> Obecny obrazek</span>
                        <?php endif; ?>
                        <label class="field full">Nowy obrazek (PNG, JPG, GIF lub WebP, maks. 2 MB)
                            <input type="file" name="admin_icon_image" accept="image/png,image/jpeg,image/gif,image/webp">
                        </label>
                        <?php if ($adminTabIcons[$tabKey] !== null): ?><label class="field full"><span><input type="checkbox" name="remove_icon" value="1"> Usuń obrazek</span></label><?php endif; ?>
                        <div class="field full"><button type="submit">Zapisz obrazek</button></div>
                    </form>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>
    <?php elseif ($tab === 'profile'): ?>
        <?php if (admin_view_shows($adminView, 'profile')): ?>
        <section class="panel">
            <h2>Profil administratora</h2>
            <p class="note">Dane prywatne są zapisywane wyłącznie w panelu administratora. Strona Kontakt łączy publiczne kanały i odnośniki profilu z publicznymi profilami społecznościowymi ustawionymi w konfiguracji witryny.</p>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="save_admin_profile">
                <label class="field">Nazwa prywatna<input name="private_name" maxlength="150" value="<?= e($adminProfile['private_name']) ?>"></label>
                <label class="field">Prywatny e-mail<input name="private_email" type="email" maxlength="254" value="<?= e($adminProfile['private_email']) ?>"></label>
                <label class="field">Prywatny telefon<input name="private_phone" type="tel" maxlength="40" value="<?= e($adminProfile['private_phone']) ?>"></label>
                <span class="field muted">Te trzy pola nie są publikowane na stronie serwisu.</span>
                <label class="field">Nazwa wyświetlana na stronie Kontakt<input name="public_name" maxlength="100" required value="<?= e($adminProfile['public_name'] ?: (string) $_SESSION['admin_name']) ?>"></label>
                <label class="field full">Opis publiczny<textarea name="public_bio" maxlength="3000"><?= e($adminProfile['public_bio']) ?></textarea></label>
                <label class="field">Publiczny e-mail<input name="public_email" type="email" maxlength="254" value="<?= e($adminProfile['public_email']) ?>"></label>
                <label class="field"><span><input type="checkbox" name="show_email" value="1" <?= (int) $adminProfile['show_email'] === 1 ? 'checked' : '' ?>> Pokaż ten adres e-mail na stronie Kontakt</span></label>
                <label class="field">Publiczny numer Gadu-Gadu<input name="public_gadu_gadu" inputmode="numeric" pattern="[0-9]{1,20}" maxlength="20" value="<?= e($adminProfile['public_gadu_gadu']) ?>"></label>
                <label class="field"><span><input type="checkbox" name="show_gadu_gadu" value="1" <?= (int) $adminProfile['show_gadu_gadu'] === 1 ? 'checked' : '' ?>> Pokaż ten numer na stronie Kontakt</span></label>
                <div class="field full"><button type="submit">Zapisz profil</button> <a class="button secondary" href="contact.php" target="_blank" rel="noopener noreferrer">Podgląd strony Kontakt</a></div>
            </form>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'contacts')): ?>
        <section class="panel">
            <h2>Strony i media społecznościowe</h2>
            <p class="muted">Dodaj własną stronę lub profil społecznościowy, np. GitHub, Facebook albo YouTube. Każdy wpis pozostaje prywatny, dopóki nie zaznaczysz opcji publikacji. Obsługiwane są adresy HTTPS.</p>
            <?php if ($adminContactLinks !== []): ?>
                <div class="grid">
                    <?php foreach ($adminContactLinks as $contactLink): ?>
                        <form method="post" class="grid contact-link-form">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="save_admin_contact_link">
                            <input type="hidden" name="id" value="<?= (int) $contactLink['id'] ?>">
                            <label class="field">Nazwa<input name="label" maxlength="60" required value="<?= e($contactLink['label']) ?>"></label>
                            <label class="field">Adres HTTPS<input name="url" type="url" maxlength="500" required value="<?= e($contactLink['url']) ?>"></label>
                            <label class="field">Kolejność<input name="sort_order" type="number" value="<?= (int) $contactLink['sort_order'] ?>"></label>
                            <label class="field"><span><input type="checkbox" name="is_public" value="1" <?= (int) $contactLink['is_public'] === 1 ? 'checked' : '' ?>> Widoczne publicznie</span></label>
                            <div class="field full actions">
                                <button type="submit">Zapisz kontakt</button>
                                <button class="secondary" type="submit" name="action" value="delete_admin_contact_link"
                                    onclick="return confirm('Usunąć ten kontakt?')">Usuń</button>
                            </div>
                        </form>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="empty">Nie dodano jeszcze żadnych odnośników.</p>
            <?php endif; ?>
            <h3>Dodaj nowy odnośnik</h3>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="add_admin_contact_link">
                <label class="field">Nazwa, np. WWW, Facebook, Instagram<input name="label" maxlength="60" required></label>
                <label class="field">Adres HTTPS<input name="url" type="url" maxlength="500" placeholder="https://example.org/profil" required></label>
                <label class="field">Kolejność<input name="sort_order" type="number" value="10"></label>
                <label class="field"><span><input type="checkbox" name="is_public" value="1"> Pokaż publicznie od razu</span></label>
                <div class="field full"><button type="submit">Dodaj odnośnik</button></div>
            </form>
        </section>
        <?php endif; ?>
    <?php elseif ($tab === 'visitors'): ?>
        <?php if (admin_view_shows($adminView, 'traffic')): ?>
        <section class="panel">
            <h2>Ruch na stronie</h2>
            <div class="cards">
                <div class="card"><strong><?= number_format($visitorPageViews24h, 0, ',', ' ') ?></strong><span class="muted">odsłon w ostatnich 24 godz.</span></div>
                <div class="card"><strong><?= number_format($visitorUniqueIps24h, 0, ',', ' ') ?></strong><span class="muted">unikatowych IP w ostatnich 24 godz.</span></div>
                <div class="card"><strong><?= number_format($activeVisitorCount, 0, ',', ' ') ?></strong><span class="muted">aktywnych sesji (5 min)</span></div>
            </div>
        </section>
        <section class="panel">
            <h2>Najczęściej odwiedzane strony (30 dni)</h2>
            <?php if ($visitorTopPages === []): ?><p class="empty">Brak zarejestrowanych odsłon.</p><?php else: ?>
            <div class="table-wrap"><table><thead><tr><th>Strona</th><th>Odsłony</th><th>Unikatowe IP</th></tr></thead><tbody>
                <?php foreach ($visitorTopPages as $page): ?><tr>
                    <td><code><?= e($page['path']) ?></code></td>
                    <td><?= number_format((int) $page['views'], 0, ',', ' ') ?></td>
                    <td><?= number_format((int) $page['unique_ips'], 0, ',', ' ') ?></td>
                </tr><?php endforeach; ?>
            </tbody></table></div><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'active')): ?>
        <section class="panel">
            <h2>Aktywni odwiedzający: <?= $activeVisitorCount ?></h2>
            <p class="note">Aktywność oznacza odsłonę strony lub sygnał przeglądarki w ciągu ostatnich 5 minut. Liczymy odsłony i unikatowe IP; odświeżenie strony tworzy kolejną odsłonę. Zalogowani użytkownicy są oznaczeni loginem, goście pozostają anonimowi. Panel zapisuje IP i nagłówek przeglądarki; dane nie są wysyłane do zewnętrznej usługi. Historia odsłon jest przechowywana do 12 miesięcy, a nieaktywne sesje do 30 dni. Wspólny adres IP może oznaczać wiele osób.</p>
            <?php if ($activeVisitors === []): ?><p class="empty">Brak aktywnych odwiedzających.</p><?php else: ?>
            <div class="table-wrap"><table><thead><tr><th>Użytkownik</th><th>Adres IP</th><th>Przeglądarka / system</th><th>Aktualnie przegląda</th><th>Odsłony sesji</th><th>Pierwsza wizyta</th><th>Ostatnia aktywność</th><th>Blokada</th></tr></thead><tbody>
            <?php foreach ($activeVisitors as $visitor): ?><tr>
                <td><?php if ($visitor['member_id'] !== null && $visitor['member_username'] !== null): ?>
                    <a href="member_profile.php?id=<?= (int) $visitor['member_id'] ?>"><?= e($visitor['member_username']) ?></a>
                    <?php if (($visitor['member_role'] ?? '') === 'admin'): ?> <span class="muted">(administrator)</span><?php endif; ?>
                    <?php else: ?>Gość<?php endif; ?></td>
                <td class="address"><?= e($visitor['ip_address']) ?></td>
                <td><?= e(visitor_browser_label($visitor['user_agent'])) ?></td>
                <td><code><?= e($visitor['current_path']) ?></code></td>
                <td><?= number_format((int) $visitor['session_views'], 0, ',', ' ') ?></td>
                <td><?= e(utc_datetime($visitor['first_seen'])) ?></td>
                <td><?= e(utc_datetime($visitor['last_seen'])) ?></td>
                <td><form method="post" onsubmit="return confirm('Zablokować ten adres IP?');">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="ban_ip">
                    <input type="hidden" name="ip_address" value="<?= e($visitor['ip_address']) ?>"><button class="secondary" type="submit">Zablokuj IP</button>
                </form></td>
            </tr><?php endforeach; ?>
            </tbody></table></div><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'blocked')): ?>
        <section class="panel"><h2>Zablokuj adres IP</h2>
            <form method="post" class="grid" onsubmit="return confirm('Zablokować dostęp z podanego adresu IP?');">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="ban_ip">
                <label class="field">Adres IPv4 lub IPv6<input name="ip_address" maxlength="45" required placeholder="203.0.113.10"></label>
                <label class="field">Powód (opcjonalnie)<input name="reason" maxlength="255"></label>
                <div class="field"><button type="submit">Zablokuj IP</button></div>
            </form>
        </section>
        <section class="panel"><h2>Zablokowane adresy IP</h2>
            <?php if ($bannedIps === []): ?><p class="empty">Brak zablokowanych adresów.</p><?php else: ?>
            <div class="table-wrap"><table><thead><tr><th>Adres IP</th><th>Powód</th><th>Dodano</th><th>Akcja</th></tr></thead><tbody>
            <?php foreach ($bannedIps as $ban): ?><tr>
                <td class="address"><?= e($ban['ip_address']) ?></td><td><?= e($ban['reason'] !== '' ? $ban['reason'] : '—') ?></td>
                <td><?= e(utc_datetime($ban['created_at'])) ?></td><td><form method="post">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="unban_ip">
                    <input type="hidden" name="ip_address" value="<?= e($ban['ip_address']) ?>"><button class="secondary" type="submit">Odblokuj</button>
                </form></td>
            </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (admin_view_shows($adminView, 'history')): ?>
        <section class="panel"><h2>Historia odwiedzin (<?= number_format($visitorHistoryCount, 0, ',', ' ') ?> odsłon)</h2>
            <form method="get" class="actions">
                <input type="hidden" name="tab" value="visitors">
                <input type="hidden" name="admin_view" value="history">
                <label>Filtruj historię po IP <input name="history_ip" maxlength="45" value="<?= e($visitorHistoryIpRaw) ?>" placeholder="IPv4 lub IPv6"></label>
                <button type="submit">Filtruj</button><a href="?tab=visitors&amp;admin_view=history">Wyczyść</a>
            </form>
            <?php if ($visitorHistoryIpRaw !== '' && $visitorHistoryIp === null): ?><p class="error">Podany filtr nie jest prawidłowym adresem IPv4 ani IPv6.</p><?php endif; ?>
            <?php if ($visitorHistory === []): ?><p class="empty">Brak zapisanej historii.</p><?php else: ?>
            <div class="table-wrap"><table><thead><tr><th>Data i czas</th><th>Użytkownik</th><th>Adres IP</th><th>Przeglądarka / system</th><th>Odwiedzona strona</th></tr></thead><tbody>
            <?php foreach ($visitorHistory as $visit): ?><tr>
                <td><?= e(utc_datetime($visit['visited_at'])) ?></td>
                <td><?= e($visit['member_username'] !== null ? $visit['member_username'] : 'Gość') ?></td>
                <td class="address"><?= e($visit['ip_address']) ?></td>
                <td><?= e(visitor_browser_label($visit['user_agent'])) ?></td><td><code><?= e($visit['path']) ?></code></td>
            </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
            <?php if ($visitorHistoryPages > 1): ?><nav class="pager" aria-label="Strony historii">
                <?php if ($visitorHistoryPage > 1): ?><a href="?<?= e(http_build_query(['tab' => 'visitors', 'admin_view' => 'history', 'history_ip' => $visitorHistoryIpRaw, 'history_page' => $visitorHistoryPage - 1])) ?>">← Nowsze</a><?php endif; ?>
                <span class="muted">Strona <?= $visitorHistoryPage ?> z <?= $visitorHistoryPages ?></span>
                <?php if ($visitorHistoryPage < $visitorHistoryPages): ?><a href="?<?= e(http_build_query(['tab' => 'visitors', 'admin_view' => 'history', 'history_ip' => $visitorHistoryIpRaw, 'history_page' => $visitorHistoryPage + 1])) ?>">Starsze →</a><?php endif; ?>
            </nav><?php endif; ?>
        </section>
        <?php endif; ?>
    <?php elseif ($tab === 'logs'): ?>
        <section class="panel">
            <h2>Dziennik błędów i diagnostyka</h2>
            <p>Logi są widoczne wyłącznie po zalogowaniu administratora. Zawierają błędy operacji panelu i synchronizacji, bez haseł ani danych formularzy. Wpisy są automatycznie ograniczane do ostatnich 1000 i 30 dni.</p>
            <p><a class="button secondary" href="health.php" target="_blank" rel="noopener noreferrer">Otwórz bezpieczny status witryny</a></p>
            <form method="post" onsubmit="return confirm('Usunąć wszystkie wpisy dziennika błędów?');">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <button class="secondary" type="submit" name="action" value="clear_application_error_logs">Wyczyść logi</button>
            </form>
            <p class="muted">Wpisów: <?= number_format($errorLogCount, 0, ',', ' ') ?> · wyświetlono do <?= $errorLogPageSize ?> na stronę.</p>
            <?php if ($errorLogRows === []): ?><p class="empty">Brak błędów. Uruchom synchronizację ponownie, aby zapisać wynik i sprawdzić źródła.</p><?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>Data</th><th>Poziom</th><th>Obszar</th><th>Opis</th><th>Miejsce</th></tr></thead>
                    <tbody><?php foreach ($errorLogRows as $log): ?>
                        <tr>
                            <td><?= e(utc_datetime($log['created_at'])) ?></td>
                            <td class="<?= $log['severity'] === 'error' ? 'bad' : ($log['severity'] === 'warning' ? 'wait' : 'ok') ?>"><?= e(strtoupper($log['severity'])) ?></td>
                            <td><code><?= e($log['component']) ?></code></td>
                            <td><?= e($log['message']) ?></td>
                            <td><?= $log['file_name'] ? e($log['file_name']) . ($log['line_number'] ? ':' . (int) $log['line_number'] : '') : '—' ?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
            <?php if ($errorLogPages > 1): ?><nav class="pager" aria-label="Strony dziennika błędów">
                <?php if ($errorLogPage > 1): ?><a href="?tab=logs&log_page=<?= $errorLogPage - 1 ?>">← Nowsze</a><?php endif; ?>
                <span class="muted">Strona <?= $errorLogPage ?> z <?= $errorLogPages ?></span>
                <?php if ($errorLogPage < $errorLogPages): ?><a href="?tab=logs&log_page=<?= $errorLogPage + 1 ?>">Starsze →</a><?php endif; ?>
            </nav><?php endif; ?>
        </section>
    <?php else: ?>
        <?php if ($settingsSection === 'website'): ?>
        <section class="panel"><h2>Ustawienia strony internetowej</h2>
            <p>Zmień nazwę, opis SEO, faviconę, widoczność w wyszukiwarkach, dostępność katalogów publicznych, odnośniki społecznościowe oraz sezonowy wygląd witryny.</p>
            <form method="post" class="grid" enctype="multipart/form-data">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_site_settings">
                <label class="field full">Nazwa witryny<input name="site_name" maxlength="80" minlength="2" required value="<?= e((string) $siteAdminSettings['site_name']) ?>"></label>
                <label class="field full">Główny adres witryny (HTTPS)<input name="site_base_url" type="url" required value="<?= e(site_base_url($pdo)) ?>" placeholder="https://example.org"><small>Używany do adresów kanonicznych oraz przekazywany aplikacji Pinger jako adres tej instalacji. Przy zmianie domeny utrzymaj starą domenę jako alias tej samej witryny do czasu aktualizacji aplikacji — samo przekierowanie HTTP nie wystarczy do synchronizacji API.</small></label>
                <h3 class="full">Ważna informacja na stronie głównej</h3>
                <label class="field full">Nagłówek (opcjonalny)<input name="home_notice_title" maxlength="100" value="<?= e((string) ($siteAdminSettings['home_notice_title'] ?? '')) ?>" placeholder="Ważny komunikat"></label>
                <label class="field full">Treść<textarea name="home_notice_message" maxlength="3000" rows="5" placeholder="Wpisz informację dla osób odwiedzających stronę. Puste pole ukryje komunikat."><?= e((string) ($siteAdminSettings['home_notice_message'] ?? '')) ?></textarea><small>Wyświetlana pod głównymi przyciskami menu tylko na stronie głównej. Zwykły tekst, z zachowaniem podziału na wiersze; pusta treść ukrywa panel.</small></label>
                <label class="field full">Opis witryny / meta description<textarea name="site_description" maxlength="240" minlength="10" required><?= e((string) $siteAdminSettings['site_description']) ?></textarea></label>
                <label class="field full">Słowa kluczowe meta (oddziel przecinkami)<input name="site_keywords" maxlength="240" value="<?= e((string) $siteAdminSettings['site_keywords']) ?>"></label>
                <label class="field">Widoczność w wyszukiwarkach<select name="site_meta_robots">
                    <option value="index,follow" <?= $siteAdminSettings['site_meta_robots'] === 'index,follow' ? 'selected' : '' ?>>Indeksuj stronę</option>
                    <option value="noindex,nofollow" <?= $siteAdminSettings['site_meta_robots'] === 'noindex,nofollow' ? 'selected' : '' ?>>Nie indeksuj strony</option>
                </select></label>
                <label class="field">Logo w nagłówku publicznej strony<select name="site_logo_enabled" required>
                    <option value="0" <?= ($siteAdminSettings['site_logo_enabled'] ?? '0') === '0' ? 'selected' : '' ?>>Wyłączone</option>
                    <option value="1" <?= ($siteAdminSettings['site_logo_enabled'] ?? '0') === '1' ? 'selected' : '' ?>>Włączone</option>
                </select><small>Dotyczy publicznej witryny. Logo panelu administracyjnego pozostaje widoczne.</small></label>
                <h3 class="full">Publiczne katalogi hubów</h3>
                <label class="field">Globalna lista<select name="global_hublist_enabled" required>
                    <option value="1" <?= ($siteAdminSettings['global_hublist_enabled'] ?? '1') === '1' ? 'selected' : '' ?>>Włączona</option>
                    <option value="0" <?= ($siteAdminSettings['global_hublist_enabled'] ?? '1') === '0' ? 'selected' : '' ?>>Wyłączona</option>
                </select><small>Wyłączenie ukrywa link w menu i blokuje publiczną listę oraz jej szczegóły.</small></label>
                <label class="field">Polskie huby z list globalnych<select name="polish_hubs_enabled" required>
                    <option value="1" <?= ($siteAdminSettings['polish_hubs_enabled'] ?? '1') === '1' ? 'selected' : '' ?>>Włączone</option>
                    <option value="0" <?= ($siteAdminSettings['polish_hubs_enabled'] ?? '1') === '0' ? 'selected' : '' ?>>Wyłączone</option>
                </select><small>Ten przełącznik działa niezależnie od globalnej listy; wyłącza polską listę i jej szczegóły.</small></label>
                <label class="field">Favicon (PNG/JPG/GIF/WebP, maks. 2 MB)<input name="site_favicon" type="file" accept="image/png,image/jpeg,image/gif,image/webp">
                    <?php if (($currentFavicon = menu_image_path(is_string($siteAdminSettings['site_favicon']) ? $siteAdminSettings['site_favicon'] : null)) !== null): ?>
                        <span class="menu-image-preview"><img src="<?= e($currentFavicon) ?>" alt=""> Aktualna favicon</span>
                        <span><input type="checkbox" name="remove_favicon" value="1"> Usuń faviconę</span>
                    <?php endif; ?>
                </label>
                <h3 class="full">Media społecznościowe</h3>
                <?php foreach (social_platforms() as $platform => [$label, $icon, $domain]): ?>
                    <label class="field"><?= e($label) ?><input type="url" name="social_<?= e($platform) ?>" maxlength="500" placeholder="https://<?= e($domain) ?>/…" value="<?= e((string) ($siteAdminSettings['social_' . $platform] ?? '')) ?>"><small>Puste pole ukrywa odnośnik w stopce i na stronie Kontakt.</small></label>
                <?php endforeach; ?>
                <label class="field full"><span><input type="checkbox" name="christmas_mode_enabled" value="1" <?= ($siteAdminSettings['christmas_mode_enabled'] ?? '0') === '1' ? 'checked' : '' ?>> Ustaw świąteczny wygląd jako domyślny — każdy użytkownik może zmienić wygląd jednym przyciskiem, który przełącza tryb jasny, ciemny, świąteczny i Nuke. Dzwonki są dostępne po kliknięciu i nie włączają się samoczynnie.</span></label>
                <label class="field full"><span><input type="checkbox" name="site_maintenance" value="1" <?= $siteAdminSettings['site_maintenance'] === '1' ? 'checked' : '' ?>> Włącz tryb konserwacji — zwykli odwiedzający zobaczą stronę przerwy technicznej, administratorzy nadal będą mogli korzystać z witryny.</span></label>
                <div class="field full"><button type="submit">Zapisz ustawienia strony</button></div>
            </form>
        </section>
        <?php endif; ?>
        <?php if ($settingsSection === 'cookies'): ?>
        <section class="panel"><h2>Ustawienia ciasteczek i zgody</h2>
            <p>Ciasteczko sesyjne jest niezbędne do logowania, ochrony formularzy i działania panelu. Nie można go wyłączyć. Parametry zabezpieczeń sesji są ustawiane automatycznie przez serwer: HttpOnly, SameSite=Lax oraz Secure przy HTTPS.</p>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_cookie_settings">
                <label class="field">Baner wyboru zgody<select name="cookie_banner_enabled">
                    <option value="1" <?= ($siteAdminSettings['cookie_banner_enabled'] ?? '1') === '1' ? 'selected' : '' ?>>Włączony</option>
                    <option value="0" <?= ($siteAdminSettings['cookie_banner_enabled'] ?? '1') === '0' ? 'selected' : '' ?>>Wyłączony</option>
                </select><small>Gdy baner jest wyłączony, dobrowolne statystyki nie będą zbierane.</small></label>
                <label class="field">Opcjonalne statystyki odwiedzin<select name="cookie_analytics_enabled">
                    <option value="1" <?= ($siteAdminSettings['cookie_analytics_enabled'] ?? '1') === '1' ? 'selected' : '' ?>>Włączone — tylko po zgodzie odwiedzającego</option>
                    <option value="0" <?= ($siteAdminSettings['cookie_analytics_enabled'] ?? '1') === '0' ? 'selected' : '' ?>>Wyłączone</option>
                </select><small>Wyłączenie blokuje zapisywanie wizyt i sygnałów aktywności także w przeglądarkach, które wcześniej wyraziły zgodę.</small></label>
                <label class="field">Zapamiętaj wybór na (dni)<input type="number" name="cookie_consent_days" min="30" max="365" required value="<?= e((string) ($siteAdminSettings['cookie_consent_days'] ?? '180')) ?>"><small>Od 30 do 365 dni.</small></label>
                <div class="field full"><button type="submit">Zapisz ustawienia ciasteczek</button></div>
            </form>
        </section>
        <?php endif; ?>
        <?php if ($settingsSection === 'database'): ?>
        <section class="panel"><h2>Baza danych MySQL</h2>
            <p class="muted">Serwer bazy danych: <strong><?= e((string) app_config()['db_host']) ?>:<?= (int) app_config()['db_port'] ?></strong> · Baza: <strong><?= e((string) app_config()['db_name']) ?></strong> · Użytkownik: <strong><?= e((string) app_config()['db_user']) ?></strong>. Hasło nie jest wyświetlane. Dane połączenia zmienia się w zabezpieczonym pliku <code>config.php</code> lub ponownie wprowadza przez instalator.</p>
            <div class="actions">
                <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="test_database_connection"><button type="submit">Testuj połączenie</button></form>
                <form method="post" action="backup.php" onsubmit="return confirm('Utworzyć kopię SQL całej bazy? Plik zawiera dane użytkowników i należy go bezpiecznie przechowywać.')"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><button class="secondary" type="submit">Pobierz kopię bazy SQL</button></form>
            </div>
            <p class="note">Kopia obejmuje strukturę i dane wszystkich tabel MySQL. Zawiera informacje prywatne — pobieraj ją wyłącznie na zaufane urządzenie i usuń bezpiecznie po migracji. Wgraj plik do docelowej bazy przez narzędzie administracyjne MySQL.</p>
        </section>
        <?php endif; ?>
        <?php if ($settingsSection === 'licenses'): ?>
        <section class="panel"><h2>Aplikacja Pinger dla Windows</h2>
            <p><strong>Pinger Windows i Pinger WWW to dwa niezależne sposoby pomiaru.</strong> Aplikacja Windows musi być uruchomiona na sparowanym komputerze; wysyła heartbeat do API i zapisuje pomiary z oznaczeniem źródła „Pinger Windows”. Jej aktywność sprawdzaj w tabeli sparowanych komputerów, według czasu „Ostatnia aktywność” i statusu „Pinger działa”. Wyłączony cron WWW nie oznacza, że pinger Windows nie pracuje. Cron cPanel uruchamia wyłącznie osobny pinger PHP strony, zwykle raz na godzinę; włącz go jako alternatywę, jeśli nie używasz aplikacji Windows. Synchronizacja HubListGlobal ma osobny cron.</p>
            <p class="note">Pinger Windows: <strong><?= $windowsPingerEnabled ? 'WŁĄCZONY' : 'WYŁĄCZONY' ?></strong> · aktywne procesy: <strong><?= $activeWindowsPingerCount ?></strong> · pinger WWW: <strong><?= e($websiteCronStatus) ?></strong></p>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="enabled" value="<?= $windowsPingerEnabled ? '0' : '1' ?>">
                <button type="submit" name="action" value="toggle_windows_pinger"><?= $windowsPingerEnabled ? 'Wyłącz pinger Windows' : 'Włącz pinger Windows' ?></button>
            </form>
            <form method="post" onsubmit="return confirm('Wygenerować nowy kod parowania? Poprzedni kod zostanie unieważniony.');">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <button type="submit" name="action" value="create_remote_pinger_pairing">Wygeneruj kod parowania (15 minut)</button>
            </form>
            <?php if ($remotePingerPairingCode !== ''): ?>
                <label class="field" style="display:block;margin-top:14px">
                    Kod parowania — skopiuj go teraz i wpisz w aplikacji Windows:
                    <input type="text" readonly value="<?= e($remotePingerPairingCode) ?>" onclick="this.select()" style="font-family:monospace;letter-spacing:.04em">
                    <small>Jednorazowy kod wygaśnie po 15 minutach. Po odświeżeniu strony nie będzie już wyświetlany — w razie potrzeby wygeneruj nowy.</small>
                </label>
            <?php else: ?>
                <p class="muted">Po wygenerowaniu kod pojawi się tutaj. Każda instalacja dostaje osobny token; poniżej można unieważnić dostęp konkretnego komputera.</p>
            <?php endif; ?>
            <?php if ($remotePingerClients === []): ?><p class="empty">Nie sparowano jeszcze żadnej aplikacji.</p><?php else: ?>
                <p class="muted">Tokeny są przechowywane wyłącznie jako skróty. Identyfikator poniżej służy do rozpoznania połączenia, nie jest tokenem do logowania. Wymiana unieważnia stary token i wymaga ponownego wpisania jednorazowego kodu w aplikacji.</p>
                <div class="table-wrap"><table>
                    <thead><tr><th>Komputer</th><th>Token</th><th>Dodano</th><th>Ostatnia aktywność</th><th>IP ostatniego połączenia</th><th>Status / akcja</th></tr></thead>
                    <tbody><?php foreach ($remotePingerClients as $remoteClient): ?><tr>
                        <td><form method="post">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="client_id" value="<?= (int) $remoteClient['id'] ?>">
                            <input type="text" name="client_name" maxlength="100" required value="<?= e($remoteClient['client_name']) ?>" aria-label="Nazwa komputera">
                            <button class="secondary" type="submit" name="action" value="rename_remote_pinger_client">Zapisz nazwę</button>
                        </form></td>
                        <td><details><summary>Identyfikator</summary><code><?= e(substr($remoteClient['token_hash'], 0, 12)) ?>…</code></details></td>
                        <td><?= e(utc_datetime($remoteClient['created_at'])) ?></td>
                        <td><?= e(utc_datetime($remoteClient['last_seen_at'])) ?></td>
                        <td class="address"><?= e($remoteClient['last_ip'] ?: '—') ?></td>
                        <td><span class="ok">Klucz ważny</span> ·
                            <?php if ((int) $remoteClient['is_enabled'] === 1): ?><span class="ok">Aktywny</span><?php else: ?><span class="bad">Tymczasowo wyłączony</span><?php endif; ?> ·
                            <?php if ((int) $remoteClient['online'] === 1): ?><span class="ok">API online</span><?php else: ?><span class="bad">API offline</span><?php endif; ?> ·
                            <?php if ((int) $remoteClient['pinger_active'] === 1): ?><span class="ok">Pinger działa</span><?php else: ?><span class="bad">Pinger zatrzymany</span><?php endif; ?>
                            <form method="post">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="client_id" value="<?= (int) $remoteClient['id'] ?>">
                                <input type="hidden" name="enabled" value="<?= (int) $remoteClient['is_enabled'] === 1 ? '0' : '1' ?>">
                                <button class="secondary" type="submit" name="action" value="toggle_remote_pinger_client"><?= (int) $remoteClient['is_enabled'] === 1 ? 'Wyłącz tymczasowo' : 'Włącz ponownie' ?></button>
                            </form>
                            <form method="post" onsubmit="return confirm('Wymienić token? Stara aplikacja straci dostęp do czasu ponownego parowania.');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="client_id" value="<?= (int) $remoteClient['id'] ?>">
                                <button class="secondary" type="submit" name="action" value="replace_remote_pinger_client">Wymień token</button>
                            </form>
                            <form method="post" onsubmit="return confirm('Cofnąć dostęp tej aplikacji?');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="client_id" value="<?= (int) $remoteClient['id'] ?>">
                                <button class="secondary" type="submit" name="action" value="revoke_remote_pinger_client">Cofnij dostęp</button>
                            </form>
                        </td>
                    </tr><?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
        <section class="panel"><h2>Licencje demo Windows</h2>
            <p>Wygeneruj klucz zarządzania i wpisz go w zakładce „Użytkownicy i licencje demo” głównej aplikacji. Klucz służy wyłącznie do wydawania kodów, przeglądania aktywności i cofania dostępu. Nie udostępniaj go użytkownikom demo.</p>
            <form method="post" onsubmit="return confirm('Wygenerować nowy klucz? Poprzedni przestanie działać.');">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <button type="submit" name="action" value="rotate_demo_management">Wygeneruj nowy klucz zarządzania</button>
            </form>
            <?php if ($demoManagementKey !== ''): ?>
                <label class="field">Skopiuj klucz teraz; po odświeżeniu nie będzie już widoczny.
                    <input type="text" readonly value="<?= e($demoManagementKey) ?>" onclick="this.select()" autocomplete="off">
                </label>
            <?php endif; ?>
        </section>
        <section class="panel"><h2>Wydane kody aktywacyjne</h2>
            <p>Kody niewykorzystane są widoczne tylko do czasu ich użycia lub wygaśnięcia. Po aktywacji kod jest usuwany i nie można go ponownie wyświetlić.</p>
            <?php if ($demoInvites === []): ?><p class="empty">Brak wydanych kodów aktywacyjnych.</p><?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>ID</th><th>Kod aktywacyjny</th><th>Wydano</th><th>Kod ważny do</th><th>Licencja do</th><th>Status</th><th>Zarządzanie</th></tr></thead>
                    <tbody><?php foreach ($demoInvites as $demoInvite): ?>
                        <?php
                            $inviteExpired = strtotime((string) $demoInvite['expires_at'] . ' UTC') <= time()
                                || ($demoInvite['license_expires_at'] !== null
                                    && strtotime((string) $demoInvite['license_expires_at'] . ' UTC') <= time());
                        ?>
                        <tr>
                            <td><?= (int) $demoInvite['id'] ?></td>
                            <td><?php if (is_string($demoInvite['code'])): ?><code><?= e($demoInvite['code']) ?></code><?php else: ?>—<?php endif; ?></td>
                            <td><?= e(utc_datetime($demoInvite['created_at'])) ?></td>
                            <td><?= e(utc_datetime($demoInvite['expires_at'])) ?></td>
                            <td><?= $demoInvite['license_expires_at'] === null ? 'Bez limitu' : e(utc_datetime($demoInvite['license_expires_at'])) ?></td>
                            <td><?php if ($demoInvite['used_at'] !== null): ?><span class="muted">Wykorzystany</span><?php elseif ($inviteExpired): ?><span class="bad">Wygasły</span><?php else: ?><span class="ok">Czeka na aktywację</span><?php endif; ?></td>
                            <td>
                                <?php if ($demoInvite['used_at'] === null): ?>
                                    <form method="post" class="actions">
                                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="invite_id" value="<?= (int) $demoInvite['id'] ?>">
                                        <label class="field">Licencja do (UTC; puste = bez limitu)
                                            <input type="date" name="license_expires_on" value="<?= $demoInvite['license_expires_at'] === null ? '' : e(substr((string) $demoInvite['license_expires_at'], 0, 10)) ?>">
                                        </label>
                                        <button class="secondary" type="submit" name="action" value="set_demo_invite_expiry">Zapisz datę</button>
                                    </form>
                                <?php endif; ?>
                                <form method="post" onsubmit="return confirm('Usunąć ten kod aktywacyjny? Nie będzie można go już wykorzystać.');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="invite_id" value="<?= (int) $demoInvite['id'] ?>">
                                    <button class="secondary" type="submit" name="action" value="delete_demo_invite">Usuń kod</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
        <?php foreach ($demoInstallationGroups as $demoGroup): ?>
        <section class="panel"><h2>Aktywowane instalacje — <?= e($demoGroup['title']) ?></h2>
            <p>Aktywność jest określana na podstawie kontaktu z serwerem w ciągu ostatnich 5 minut. IP to adres widziany przez serwer Hublist.pl; token uwierzytelniający nie jest wyświetlany.</p>
            <?php if ($demoGroup['installations'] === []): ?><p class="empty"><?= e($demoGroup['empty']) ?></p><?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>Instalacja</th><th>Klucz instalacji</th><th>Aktywowano</th><th>Ostatni kontakt</th><th>Ostatni adres IP</th><th>Stan</th><th>WinVerliHub</th><th>Licencja do</th><th>Status</th><th>Zarządzanie</th></tr></thead>
                    <tbody><?php foreach ($demoGroup['installations'] as $demoInstallation): ?>
                        <?php $demoIsDcClient = ($demoInstallation['demo_type'] ?? 'hub') === 'dc_client'; ?>
                        <tr>
                            <td><?= e($demoInstallation['display_name']) ?></td>
                            <td><code><?= e($demoInstallation['license_key'] ?: '—') ?></code></td>
                            <td><?= e(utc_datetime($demoInstallation['created_at'])) ?></td>
                            <td><?= e(utc_datetime($demoInstallation['last_seen_at'])) ?></td>
                            <td class="address"><?= e($demoInstallation['last_ip'] ?: '—') ?></td>
                            <td><?= $demoIsDcClient
                                ? ((int) $demoInstallation['dc_client_running'] === 1 ? 'Połączony z hubem' : 'Brak połączenia z hubem')
                                : ((int) $demoInstallation['hub_running'] === 1 ? 'Hub uruchomiony' : 'Hub zatrzymany') ?></td>
                            <td>
                                <?php
                                    $winHubs = $demoIsDcClient || $demoInstallation['winverlihub_instances_json'] === null
                                        ? null : json_decode((string) $demoInstallation['winverlihub_instances_json'], true);
                                ?>
                                <?php if (!is_array($winHubs)): ?>Brak raportu<?php else: ?>
                                    <?= (int) count(array_filter($winHubs, static fn ($hub): bool => is_array($hub) && ($hub['running'] ?? false) === true)) ?> / <?= (int) count($winHubs) ?> uruchomionych
                                    <?php if ((int) $demoInstallation['online'] !== 1): ?><small>(ostatni raport; offline)</small><?php endif; ?>
                                    <?php foreach ($winHubs as $winHub): if (!is_array($winHub)) continue; ?>
                                        <br><?= e((string) ($winHub['name'] ?? 'WinVerliHub')) ?>:
                                        <?= !empty($winHub['running']) ? 'uruchomiony' : 'zatrzymany' ?>
                                        <?php if (!empty($winHub['running'])): ?>
                                            · nasłuch <?= e((string) ($winHub['ip'] ?? 'brak danych')) ?>:<?= e((string) ($winHub['port'] ?? '—')) ?>
                                            · użytkownicy z botami <?= e((string) ($winHub['users'] ?? 'brak danych')) ?>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>
                            <td><?= $demoInstallation['license_expires_at'] === null ? 'Bez limitu' : e(utc_datetime($demoInstallation['license_expires_at'])) ?></td>
                            <td><?php if ($demoInstallation['revoked_at'] !== null): ?><span class="bad">Cofnięty</span><?php elseif ($demoInstallation['license_expires_at'] !== null && strtotime((string) $demoInstallation['license_expires_at'] . ' UTC') <= time()): ?><span class="bad">Wygasły</span><?php elseif ((int) $demoInstallation['online'] === 1): ?><span class="ok">Online</span><?php else: ?><span class="muted">Offline</span><?php endif; ?></td>
                            <td>
                                <form method="post" class="actions">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="installation_id" value="<?= (int) $demoInstallation['id'] ?>">
                                    <label class="field">Licencja do (UTC; puste = bez limitu)
                                        <input type="date" name="license_expires_on" value="<?= $demoInstallation['license_expires_at'] === null ? '' : e(substr((string) $demoInstallation['license_expires_at'], 0, 10)) ?>">
                                    </label>
                                    <button class="secondary" type="submit" name="action" value="set_demo_installation_expiry">Zapisz datę</button>
                                </form>
                                <form method="post">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="installation_id" value="<?= (int) $demoInstallation['id'] ?>">
                                    <?php if ($demoInstallation['revoked_at'] !== null): ?>
                                        <button class="secondary" type="submit" name="action" value="restore_demo_installation">Przywróć dostęp</button>
                                    <?php else: ?>
                                        <button class="secondary" type="submit" name="action" value="revoke_demo_installation">Cofnij dostęp</button>
                                    <?php endif; ?>
                                </form>
                                <form method="post" onsubmit="return confirm('Usunąć instalację i jej klucz? Token tej instalacji natychmiast przestanie działać.');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="installation_id" value="<?= (int) $demoInstallation['id'] ?>">
                                    <button class="secondary" type="submit" name="action" value="delete_demo_installation">Usuń instalację i klucz</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($settingsSection === 'sources'): ?>
        <section class="panel"><h2>Źródła HubListGlobal</h2>
            <p>Dodaj publiczną listę hubów w formacie XML lub JSON albo skompresowany plik XML BZip2 (.bz2), aby uwzględniać zawarte w niej huby w osobnym katalogu globalnym. Adres musi być publiczny, korzystać z HTTPS i standardowego portu 443. Źródła nie dodają hubów do lokalnego katalogu, w którym wpisy zatwierdza administrator.</p>
            <?php
                $syncRequirements = [
                    'cURL' => function_exists('curl_multi_init'),
                    'DOM' => class_exists(DOMDocument::class),
                    'BZip2' => function_exists('bzopen') && function_exists('bzread'),
                ];
                $missingSyncRequirements = array_keys(array_filter($syncRequirements, static fn (bool $available): bool => !$available));
            ?>
            <p class="<?= $missingSyncRequirements === [] ? 'success' : 'error' ?>">
                PHP <?= e(PHP_VERSION) ?> (PHP-FPM): cURL <?= $syncRequirements['cURL'] ? 'OK' : 'BRAK' ?> ·
                DOM <?= $syncRequirements['DOM'] ? 'OK' : 'BRAK' ?> ·
                BZip2 <?= $syncRequirements['BZip2'] ? 'OK' : 'BRAK' ?>.
                <?php if ($missingSyncRequirements !== []): ?>
                    Włącz brakujące rozszerzenie<?= count($missingSyncRequirements) > 1 ? 'a' : '' ?> w konfiguracji PHP dla domeny w cPanelu i uruchom synchronizację ponownie.
                <?php endif; ?>
            </p>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_global_hub_feed_source">
                <label class="field">Nazwa źródła<input name="source_name" maxlength="100" minlength="2" required placeholder="np. Moja hublista"></label>
                <label class="field">Adres listy hubów (HTTPS)<input name="feed_url" type="url" maxlength="500" required placeholder="https://example.org/hublist.xml"></label>
                <label class="field">Format<select name="feed_format"><option value="xml">XML</option><option value="json">JSON</option><option value="bz2">XML BZip2 (.bz2)</option></select></label>
                <div class="field"><button type="submit">Dodaj źródło</button></div>
            </form>
            <div class="actions">
                <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><button type="submit" name="action" value="sync_global_hublist">Synchronizuj HubListGlobal teraz</button></form>
            </div>
            <p class="muted">Skonfigurowane źródła: <?= count($globalHubFeedSources) ?>. Nieudane pobranie listy lub brak wpisów nie usuwa wcześniej pobranych hubów.</p>
            <div class="table-wrap"><table><thead><tr><th>Źródło / adres</th><th>Format</th><th>Ostatnie sprawdzenie</th><th>Data wygenerowania listy</th><th>Status</th><th>Akcja</th></tr></thead><tbody>
                <?php foreach ($globalHubFeedSources as $feedSource): ?><tr>
                    <td><strong><?= e($feedSource['source_name']) ?></strong><small><a href="<?= e($feedSource['feed_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($feedSource['feed_url']) ?></a></small></td>
                    <td><?= strtoupper(e($feedSource['feed_format'])) ?></td>
                    <td><?= e(utc_datetime($feedSource['last_checked_at'])) ?></td>
                    <td><?= e(utc_datetime($feedSource['last_feed_generated_at'])) ?></td>
                    <td><?php
                        $generatedAt = $feedSource['last_feed_generated_at'] === null ? false : strtotime($feedSource['last_feed_generated_at'] . ' UTC');
                        $feedIsStale = $generatedAt !== false && $generatedAt < time() - 7 * 86400;
                        if ($feedSource['last_error']) {
                            echo '<span class="bad">Błąd</span><small>' . e($feedSource['last_error']) . '</small>';
                        } elseif ($feedIsStale) {
                            echo '<span class="wait">Dane starsze niż 7 dni</span>';
                        } else {
                            echo $feedSource['last_checked_at'] ? '<span class="ok">OK</span>' : 'Jeszcze nie sprawdzono';
                        }
                    ?></td>
                    <td><?php if (!(int) $feedSource['is_builtin']): ?>
                        <form method="post" onsubmit="return confirm('Usunąć to źródło z HubListGlobal?')">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="source_id" value="<?= (int) $feedSource['id'] ?>">
                            <button class="secondary" type="submit" name="action" value="delete_global_hub_feed_source">Usuń</button>
                        </form>
                    <?php else: ?>Wbudowane<?php endif; ?></td>
                </tr><?php endforeach; ?>
                <?php if ($globalHubFeedSources === []): ?><tr><td colspan="6" class="empty">Brak skonfigurowanych źródeł list hubów.</td></tr><?php endif; ?>
            </tbody></table></div>
        </section>
        <section class="panel"><h2>Ręczny import do lokalnej moderacji</h2>
            <p>Pobiera huby z aktywnych źródeł, łączy duplikaty z lokalnym katalogiem i dodaje nowe wpisy jako oczekujące na weryfikację. Ta operacja nie aktualizuje HubListGlobal.</p>
            <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="import_public_hubs"><button type="submit">Importuj publiczne huby</button></form>
        </section>
        <?php endif; ?>
        <?php if ($settingsSection === 'pinger'): ?>
        <section class="panel"><h2>Ustawienia pingera</h2>
            <p>Pinger łączy się jawnie jako widoczny użytkownik. Hasło jest wysyłane wyłącznie po żądaniu autoryzacji huba i przechowywane w bazie w postaci zaszyfrowanej. Pinger WWW i aplikacja Windows mają niezależne przełączniki; włącz WWW, gdy nie korzystasz z aplikacji Windows.</p>
            <section class="panel">
                <h3>Jednorazowy ping adresu</h3>
                <p>Wpisz jeden adres z protokołem i portem, np. <code>nmdcs://hub.example:411</code>. Test używa widocznego nicku pingera, ale nie wysyła zapisanego hasła. Nie zapisuje huba ani pomiaru w katalogu i nie zachowuje listy użytkowników. Host musi rozwiązywać się do publicznego adresu IP.</p>
                <form method="post" class="grid">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="manual_ping_address">
                    <label class="field full">Adres huba<input name="ping_address" maxlength="512" required value="nmdcs://russia.feardc.net:411" placeholder="nmdcs://hub.example:411"></label>
                    <div class="field"><button type="submit">Wykonaj jednorazowy ping</button></div>
                </form>
                <?php if (is_array($manualPingResult)): ?>
                    <h4>Wynik: <?= e((string) ($manualPingResult['address'] ?? '')) ?></h4>
                    <div class="table-wrap"><table><tbody>
                        <tr><th>Protokół</th><td><?= e((string) ($manualPingResult['protocol'] ?? '')) ?></td></tr>
                        <tr><th>Status</th><td><?= e(ping_status_text((string) ($manualPingResult['status'] ?? ''))) ?></td></tr>
                        <?php if (($manualPingResult['hub_name'] ?? '') !== ''): ?><tr><th>Nazwa huba</th><td><?= e((string) $manualPingResult['hub_name']) ?></td></tr><?php endif; ?>
                        <tr><th>Użytkownicy</th><td><?= ($manualPingResult['online_users'] ?? null) === null ? '—' : number_format((int) $manualPingResult['online_users'], 0, ',', ' ') ?></td></tr>
                        <tr><th>Udostępnione dane</th><td><?= e(pretty_bytes(($manualPingResult['shared_bytes'] ?? null) === null ? null : (int) $manualPingResult['shared_bytes'])) ?></td></tr>
                        <tr><th>Operatorzy online</th><td><?= ($manualPingResult['operators_online'] ?? null) === null ? '—' : number_format((int) $manualPingResult['operators_online'], 0, ',', ' ') ?></td></tr>
                        <tr><th>Czas odpowiedzi</th><td><?= ($manualPingResult['ping_ms'] ?? null) === null ? '—' : (int) $manualPingResult['ping_ms'] . ' ms' ?></td></tr>
                        <tr><th>Czas połączenia</th><td><?= ($manualPingResult['connect_ms'] ?? null) === null ? '—' : (int) $manualPingResult['connect_ms'] . ' ms' ?></td></tr>
                        <?php if (($manualPingResult['tls_cert_expires'] ?? null) !== null): ?><tr><th>Certyfikat TLS ważny do</th><td><?= e(utc_datetime((string) $manualPingResult['tls_cert_expires'])) ?></td></tr><?php endif; ?>
                        <?php if (($manualPingResult['error'] ?? '') !== ''): ?><tr><th>Informacja</th><td><?= e((string) $manualPingResult['error']) ?></td></tr><?php endif; ?>
                    </tbody></table></div>
                <?php endif; ?>
            </section>
            <div class="actions">
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="enabled" value="<?= $websitePingerEnabled ? '0' : '1' ?>">
                    <button type="submit" name="action" value="toggle_website_pinger"><?= $websitePingerEnabled ? 'Wyłącz pinger WWW' : 'Włącz pinger WWW' ?></button>
                </form>
                <strong>Pinger WWW: <?= $websitePingerEnabled ? 'WŁĄCZONY' : 'WYŁĄCZONY' ?></strong>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="enabled" value="<?= $websitePingerCronEnabled ? '0' : '1' ?>">
                    <button type="submit" name="action" value="toggle_website_pinger_cron" <?= $cpanelCronConfigured ? '' : 'disabled' ?>><?= $websitePingerCronEnabled ? 'Wyłącz cron pingera' : 'Włącz cron pingera' ?></button>
                </form>
                <strong>Cron cPanel: <?= $websitePingerCronEnabled ? 'WŁĄCZONY' : 'WYŁĄCZONY' ?></strong>
                <span class="note">Ten przełącznik dotyczy wyłącznie Pinger WWW uruchamianego przez cron cPanel (zwykle raz na godzinę). Do pomiarów przez WWW muszą być włączone oba przełączniki: Pinger WWW i cron. Nie wpływa to na sparowaną aplikację Pinger Windows, która działa niezależnie i zgłasza własny heartbeat. <?= $cpanelCronConfigured ? 'Połączenie API skonfigurowane.' : 'Najpierw skonfiguruj dostęp Cron API cPanel poniżej.' ?></span>
                <?php if ($activeWindowsPingerCount > 0): ?><span class="note">Aktywna aplikacja Windows: <?= $activeWindowsPingerCount ?>. Przełączniki nie wyłączają się wzajemnie.</span><?php endif; ?>
            </div>
            <section class="panel">
                <h3>Automatyczne zarządzanie cronem cPanel</h3>
                <p>Wymagany jest token API cPanel z dostępem do Cron. Panel dodaje lub usuwa wyłącznie swój oznaczony wpis, uruchamiany raz na godzinę. Nie przechowuje hasła cPanel; token zapisuje zaszyfrowany. Pozostaw token pusty, aby zachować aktualny. Zapis sprawdza połączenie z API, ale nie włącza ani nie wyłącza crona.</p>
                <form method="post" class="grid">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="save_cpanel_cron_settings">
                    <label class="field">Host cPanel (bez https:// i portu)<input name="cpanel_cron_host" maxlength="253" required placeholder="srv12.hostingrd.pl" value="<?= e($cpanelCronSettings['host']) ?>"></label>
                    <label class="field">Użytkownik cPanel<input name="cpanel_cron_username" maxlength="32" required value="<?= e($cpanelCronSettings['username']) ?>"></label>
                    <label class="field">Token API cPanel<input name="cpanel_cron_token" type="password" maxlength="150" autocomplete="new-password" placeholder="<?= $cpanelCronConfigured ? 'Zapisany — puste pole pozostawi bez zmian' : 'Wklej token API cPanel' ?>"></label>
                    <label class="field">Ścieżka do PHP CLI<input name="cpanel_cron_php" maxlength="180" required placeholder="/usr/local/bin/ea-php82" value="<?= e($cpanelCronSettings['php']) ?>"><small>Ustalona przez hosting w cPanel → Cron Jobs; zwykle /usr/local/bin/php lub /usr/local/bin/ea-php82.</small></label>
                    <div class="field"><button type="submit">Zapisz i sprawdź połączenie</button></div>
                </form>
            </section>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_settings">
                <label class="field">Nick pingera<input name="pinger_nick" maxlength="32" minlength="3" required value="<?= e($pingerSettings['pinger_nick']) ?>"></label>
                <label class="field">Opis pingera<input name="pinger_description" maxlength="80" value="<?= e($pingerSettings['pinger_description']) ?>"></label>
                <label class="field">Domyślne hasło logowania do huba<input name="pinger_password" type="password" maxlength="128" autocomplete="new-password" placeholder="<?= $pingerPasswordConfigured ? 'Zapisane — puste pole pozostawi bez zmian' : 'Opcjonalne — puste oznacza brak hasła' ?>"></label>
                <label class="field">Hasło domyślne
                    <span><input name="pinger_password_clear" type="checkbox" value="1"> Usuń zapisane hasło</span>
                </label>
                <label class="field">Wersja klienta DC<input name="pinger_version" maxlength="40" required value="<?= e($pingerSettings['pinger_version']) ?>"></label>
                <label class="field">E-mail pingera<input name="pinger_email" type="email" maxlength="254" value="<?= e($pingerSettings['pinger_email']) ?>"></label>
                <label class="field">Typ łącza<input name="pinger_connection" maxlength="32" value="<?= e($pingerSettings['pinger_connection']) ?>"></label>
                <label class="field">Odstęp między pingami tego samego huba (minuty)<input name="pinger_interval" type="number" min="<?= $websitePingerEnabled ? '60' : '5' ?>" max="<?= $websitePingerEnabled ? '60' : '10080' ?>" required value="<?= e($pingerSettings['pinger_interval']) ?>"><small>Przy aktywnym pingerze WWW ustawienie wynosi 60 minut, zgodnie z godzinnym harmonogramem cPanel.</small></label>
                <label class="field">Odstęp pomiarów oczekujących hubów (minuty)<input name="pinger_pending_interval" type="number" min="60" max="10080" required value="<?= e($pingerSettings['pinger_pending_interval']) ?>"><small>Pierwszy pomiar następuje od razu; domyślnie kolejny po 24 godzinach. Dotyczy crona WWW i Pingera Windows.</small></label>
                <label class="field">Minimalny czas obecności pingera na hubie (sekundy)<input name="pinger_presence_seconds" type="number" min="1" max="60" required value="<?= e($pingerSettings['pinger_presence_seconds']) ?>"><small>Po udanym zalogowaniu pingera jego nick pozostaje widoczny na liście użytkowników przez co najmniej ten czas. Ustawienie dotyczy pingera Windows i cronowego PHP.</small></label>
                <label class="field">Odstęp pomiarów HubListGlobal i polskich hubów (minuty)<input name="pinger_global_interval" type="number" min="5" max="10080" required value="<?= e($pingerSettings['pinger_global_interval']) ?>"></label>
                <label class="field">Minimalny czas przed ponownym wejściem na ten sam adres (sekundy)<input name="pinger_reconnect_seconds" type="number" min="10" max="600" required value="<?= e($pingerSettings['pinger_reconnect_seconds']) ?>"></label>
                <label class="field"><input type="hidden" name="local_hub_measurements_enabled" value="0"><span><input type="checkbox" name="local_hub_measurements_enabled" value="1" <?= $pingerSettings['local_hub_measurements_enabled'] === '1' ? 'checked' : '' ?>> Pomiary lokalnych hubów z indeksu włączone</span><small>Dotyczy automatycznych pomiarów crona PHP, zdalnego pingera Windows i kolejek pingów w zakładce Huby.</small></label>
                <label class="field"><input type="hidden" name="global_hub_measurements_enabled" value="0"><span><input type="checkbox" name="global_hub_measurements_enabled" value="1" <?= $pingerSettings['global_hub_measurements_enabled'] === '1' ? 'checked' : '' ?>> Pomiary HubListGlobal włączone</span><small>Dotyczy ręcznych pomiarów hubów z listy globalnej.</small></label>
                <label class="field"><input type="hidden" name="polish_hub_measurements_enabled" value="0"><span><input type="checkbox" name="polish_hub_measurements_enabled" value="1" <?= $pingerSettings['polish_hub_measurements_enabled'] === '1' ? 'checked' : '' ?>> Automatyczne i ręczne pomiary polskich hubów włączone</span><small>Wyłączenie zatrzymuje automatyczne pomiary polskich kandydatów oraz przycisk ich pomiaru zbiorczego.</small></label>
                <div class="field full"><strong>Link do statystyk</strong><small>Każdy ping NMDC automatycznie dołącza adres strony huba do prywatnego powiadomienia operatorów. Dla hubów z katalogu jest to ich strona szczegółów; dla list globalnych link prowadzi do wyszukania adresu na odpowiedniej liście.</small></div>
                <div class="field full">
                    <strong>Tag klienta NMDC</strong>
                    <small>Tag jest wysyłany w `$MyINFO`. Tryb A = aktywny, P = pasywny, 5 = SOCKS5. Liczbę hubów podaj jako trzy wartości, np. 1/0/0. ADC/ADCS używa własnego formatu identyfikacji.</small>
                </div>
                <label class="field">Nazwa klienta w tagu<input name="pinger_tag_client" maxlength="32" required value="<?= e($pingerSettings['pinger_tag_client']) ?>"></label>
                <label class="field">Wersja w tagu<input name="pinger_tag_version" maxlength="24" required value="<?= e($pingerSettings['pinger_tag_version']) ?>"></label>
                <label class="field">Tryb połączenia<select name="pinger_tag_mode">
                    <option value="A" <?= $pingerSettings['pinger_tag_mode'] === 'A' ? 'selected' : '' ?>>Aktywny (A)</option>
                    <option value="P" <?= $pingerSettings['pinger_tag_mode'] === 'P' ? 'selected' : '' ?>>Pasywny (P)</option>
                    <option value="5" <?= $pingerSettings['pinger_tag_mode'] === '5' ? 'selected' : '' ?>>SOCKS5 (5)</option>
                </select></label>
                <label class="field">Liczba hubów (A/P/O)<input name="pinger_tag_hubs" maxlength="11" pattern="[0-9]{1,3}/[0-9]{1,3}/[0-9]{1,3}" required value="<?= e($pingerSettings['pinger_tag_hubs']) ?>"></label>
                <label class="field">Sloty w tagu<input name="pinger_tag_slots" type="number" min="0" max="99" required value="<?= e($pingerSettings['pinger_tag_slots']) ?>"></label>
                <div class="field full"><p class="note">Aktualny tag: <code><?= e(sprintf('<%s V:%s,M:%s,H:%s,S:%s>', $pingerSettings['pinger_tag_client'], $pingerSettings['pinger_tag_version'], $pingerSettings['pinger_tag_mode'], $pingerSettings['pinger_tag_hubs'], $pingerSettings['pinger_tag_slots'])) ?></code></p></div>
                <div class="field"><button type="submit">Zapisz ustawienia</button></div>
            </form>
            <p class="note">Puste pola profilu w edycji huba oznaczają użycie ustawień domyślnych tej strony. Hasło logowania jest wysyłane tylko po żądaniu hubu. Typ łącza jest używany w opisie NMDC; ADC nie ma standardowego pola na ten parametr. Zmiany crona dotyczą tylko wpisu oznaczonego przez tę witrynę.</p>
        </section>
        <?php endif; ?>
        <?php if ($settingsSection === 'password'): ?>
        <section class="panel"><h2>Zmień hasło administratora</h2>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="change_password">
                <label class="field full">Bieżące hasło<input name="current_password" type="password" autocomplete="current-password" required></label>
                <label class="field">Nowe hasło<input name="new_password" type="password" minlength="14" maxlength="72" autocomplete="new-password" required></label>
                <label class="field">Powtórz nowe hasło<input name="confirm_password" type="password" minlength="14" maxlength="72" autocomplete="new-password" required></label>
                <div class="field full"><button type="submit">Zmień hasło</button></div>
            </form>
        </section>
    <?php endif; ?>
    <?php endif; ?>
</div></div>
</main>
<script>
(() => {
    const key = 'hublist_admin_navigation_scroll';
    const sidebar = document.querySelector('.admin-sidebar-nav');
    try {
        const saved = sessionStorage.getItem(key);
        sessionStorage.removeItem(key);
        if (saved !== null) {
            const state = JSON.parse(saved);
            if (state.url === location.pathname + location.search + location.hash && Number.isFinite(state.y) && state.y >= 0) {
                window.scrollTo(0, state.y);
            }
        }
    } catch (error) {
        console.warn('Nie można przywrócić pozycji menu administratora.', error);
    }
    sidebar.addEventListener('click', (event) => {
        const link = event.target.closest('a');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target || link.hasAttribute('download')) return;
        const destination = new URL(link.href, location.href);
        if (destination.origin !== location.origin || destination.pathname !== location.pathname) return;
        try {
            sessionStorage.setItem(key, JSON.stringify({
                url: destination.pathname + destination.search + destination.hash,
                y: window.scrollY
            }));
        } catch (error) {
            console.warn('Nie można zapamiętać pozycji menu administratora.', error);
        }
    });
})();
</script>
<?php page_end(); ?>

<?php
function render_hub_fields(?array $hub = null): void
{
    $hub ??= [];
    $customSoftwareIconPath = hub_software_image_path($hub['software_icon_path'] ?? null);
    $softwareIconPath = $customSoftwareIconPath
        ?? hub_software_icon_path((string) ($hub['software'] ?? $hub['hub_server_version'] ?? ''));
    ?>
    <label class="field">Nazwa huba<input name="name" maxlength="150" required value="<?= e($hub['name'] ?? '') ?>"></label>
    <label class="field">Protokół<select name="protocol"><?php foreach (HUB_PROTOCOLS as $protocol): ?><option value="<?= e($protocol) ?>" <?= ($hub['protocol'] ?? 'ADC') === $protocol ? 'selected' : '' ?>><?= e($protocol) ?></option><?php endforeach; ?></select></label>
    <label class="field">Adres IP / nazwa hosta<input name="host" maxlength="253" required value="<?= e($hub['host'] ?? '') ?>"></label>
    <label class="field">Port<input name="port" type="number" min="1" max="65535" value="<?= e(isset($hub['port']) ? (string) $hub['port'] : '') ?>"></label>
    <label class="field">Kraj ISO<input name="country" maxlength="2" pattern="[A-Za-z]{2}" value="<?= e($hub['country'] ?? '') ?>"></label>
    <label class="field">Oprogramowanie serwera<input name="software" maxlength="120" value="<?= e($hub['software'] ?? '') ?>"></label>
    <label class="field">Nick pingera dla tego huba<input name="pinger_nick" maxlength="32" pattern="[A-Za-z0-9_.\[\]-]{3,32}" value="<?= e($hub['pinger_nick'] ?? '') ?>"><small>Puste pole używa domyślnego nicku. Dozwolone są litery, cyfry, kropki, myślniki, podkreślenia i nawiasy kwadratowe, np. [Eur]Hublist-pinger.</small></label>
    <label class="field full">Dodatkowe protokoły / adresy (maks. 9)<textarea name="additional_endpoints" maxlength="3000" placeholder="ADC hub.example.org 1511&#10;ADCS secure.example.org 1512"><?= e($hub['additional_endpoints'] ?? '') ?></textarea><small>Każdy dodatkowy adres podaj w osobnym wierszu: protokół, nazwa hosta i port. Główny adres ustawiony wyżej jest dodawany automatycznie.</small></label>
    <label class="field full"><input type="checkbox" name="protocol_probe_enabled" value="1" <?= !empty($hub['protocol_probe_enabled']) ? 'checked' : '' ?>>
        Zezwolenie na okresowe sprawdzanie standardowych portów NMDC/DCHUB, NMDCS, ADC i ADCS.
        <small>Ograniczone próby połączeń z tym hubem: 411 (NMDC), 1411 (NMDCS), 1511 (ADC), 1512 (ADCS) oraz dodatkowe wpisane endpointy. Bez skanowania zakresów portów.</small>
    </label>
    <label class="field full">Opis<textarea name="description" maxlength="100000"><?= e($hub['description'] ?? '') ?></textarea></label>
    <label class="field full">Strona HTTPS<input name="website" type="url" maxlength="500" value="<?= e($hub['website'] ?? '') ?>"></label>
    <label class="field full">Ikona huba HTTPS<input name="icon_url" type="url" maxlength="500" placeholder="https://example.org/hub-icon.png" value="<?= e($hub['icon_url'] ?? '') ?>"><small>Przeglądarka odwiedzającego pobierze ikonę z tego adresu HTTPS.</small></label>
    <label class="field full">Ikona oprogramowania serwera (PNG, JPG, GIF lub WebP; maks. 2 MB)<input name="software_icon" type="file" accept="image/png,image/jpeg,image/gif,image/webp">
        <?php if ($softwareIconPath !== null): ?><span class="software-detail"><img class="software-icon" src="<?= e($softwareIconPath) ?>" alt="" aria-hidden="true"><span>Obecna ikona</span></span><?php endif; ?>
        <?php if ($customSoftwareIconPath !== null): ?><span><input type="checkbox" name="remove_software_icon" value="1"> Usuń własną ikonę i użyj ikony domyślnej</span><?php endif; ?>
    </label>
    <label class="field">Właściciel huba<input name="hub_owner" maxlength="150" value="<?= e($hub['hub_owner'] ?? '') ?>"></label>
    <label class="field">Kategoria<input name="hub_category" maxlength="5000" value="<?= e($hub['hub_category'] ?? '') ?>"></label>
    <label class="field full">Opis serwera (HubINFO)<textarea name="hub_server_description" maxlength="100000"><?= e($hub['hub_server_description'] ?? '') ?></textarea></label>
    <label class="field">Maks. użytkowników<input name="hub_max_users" type="number" min="0" max="2147483647" value="<?= e(isset($hub['hub_max_users']) ? (string) $hub['hub_max_users'] : '') ?>"></label>
    <label class="field">Minimalny rozmiar udostępnionych danych (bajty)<input name="hub_min_share" type="number" min="0" max="9223372036854775807" value="<?= e(isset($hub['hub_min_share']) ? (string) $hub['hub_min_share'] : '') ?>"></label>
    <label class="field">Minimalne sloty<input name="hub_min_slots" type="number" min="0" max="65535" value="<?= e(isset($hub['hub_min_slots']) ? (string) $hub['hub_min_slots'] : '') ?>"></label>
    <label class="field">Limit hubów<input name="hub_max_hubs" maxlength="11" pattern="[0-9/]{1,11}" value="<?= e($hub['hub_max_hubs'] ?? '') ?>"></label>
    <label class="field">Wersja serwera<input name="hub_server_version" maxlength="80" value="<?= e($hub['hub_server_version'] ?? '') ?>"></label>
    <label class="field">Kodowanie<input name="hub_encoding" maxlength="40" value="<?= e($hub['hub_encoding'] ?? '') ?>"></label>
    <label class="field full">Adres reklamowany przez hub<input name="hub_advertised_host" maxlength="253" value="<?= e($hub['hub_advertised_host'] ?? '') ?>"></label>
    <label class="field full"><span><input type="checkbox" name="hub_info_manual" value="1" <?= !empty($hub['hub_info_manual']) ? 'checked' : '' ?>> Zachowaj moje wartości HubINFO — pinger nie nadpisze ręcznie ustawionych danych serwera</span></label>
    <?php
}

function normalize_admin_hub_pinger_nick(string $value): ?string
{
    $nick = trim($value);
    if ($nick === '') {
        return null;
    }
    if (strlen($nick) > 32 || strlen($nick) < 3
        || preg_match('/^[A-Za-z0-9_.\[\]-]+$/D', $nick) !== 1) {
        throw new InvalidArgumentException('Nick pingera może zawierać 3–32 znaki: litery, cyfry, kropki, podkreślenia, myślniki i nawiasy kwadratowe.');
    }
    return $nick;
}

function normalize_admin_hub_info(array $input): array
{
    $textFields = [
        'server_description' => ['hub_server_description', 100000, 'Opis serwera'],
        'server_version' => ['hub_server_version', 80, 'Wersja serwera'],
        'owner' => ['hub_owner', 150, 'Właściciel huba'],
        'category' => ['hub_category', 5000, 'Kategoria huba'],
        'encoding' => ['hub_encoding', 40, 'Kodowanie'],
        'advertised_host' => ['hub_advertised_host', 253, 'Adres reklamowany przez hub'],
        'max_hubs' => ['hub_max_hubs', 11, 'Limit hubów'],
    ];
    $result = ['manual' => post_string($input, 'hub_info_manual') === '1' ? 1 : 0];
    foreach ($textFields as $key => [$field, $maximum, $label]) {
        $value = trim(post_string($input, $field));
        $length = utf8_length($value);
        if ($length === null || $length > $maximum) {
            throw new InvalidArgumentException($label . ' przekracza dopuszczalną długość.');
        }
        if ($key === 'max_hubs' && $value !== '' && !preg_match('/^\d{1,10}(?:\/\d{1,10}){0,2}$/', $value)) {
            throw new InvalidArgumentException('Limit hubów musi zawierać liczby rozdzielone ukośnikami.');
        }
        $result[$key] = $value !== '' ? $value : null;
    }
    $result['max_users'] = admin_optional_hub_integer($input, 'hub_max_users', 2147483647, 'Maksymalna liczba użytkowników');
    $result['min_share'] = admin_optional_hub_integer($input, 'hub_min_share', PHP_INT_MAX, 'Minimalny rozmiar udostępnionych danych');
    $result['min_slots'] = admin_optional_hub_integer($input, 'hub_min_slots', 65535, 'Minimalna liczba slotów');
    return $result;
}

function admin_optional_hub_integer(array $input, string $field, int $maximum, string $label): ?int
{
    $value = trim(post_string($input, $field));
    if ($value === '') {
        return null;
    }
    $parsed = filter_var($value, FILTER_VALIDATE_INT);
    if (!is_int($parsed) || $parsed < 0 || $parsed > $maximum) {
        throw new InvalidArgumentException($label . ' musi być liczbą całkowitą w dozwolonym zakresie.');
    }
    return $parsed;
}

function save_hub_endpoints(PDO $pdo, int $hubId, array $endpoints): void
{
    $pdo->prepare('DELETE FROM hub_endpoints WHERE hub_id=?')->execute([$hubId]);
    $insert = $pdo->prepare('INSERT INTO hub_endpoints (hub_id,protocol,host,port,sort_order) VALUES (?,?,?,?,?)');
    foreach ($endpoints as $order => $endpoint) {
        $insert->execute([$hubId, $endpoint['protocol'], $endpoint['host'], $endpoint['port'], $order]);
    }
}

function render_download_fields(?array $download = null): void
{
    $download ??= [];
    ?>
    <label class="field">Kategoria<select name="category"><?php foreach (download_categories() as $value => $label): ?><option value="<?= e($value) ?>" <?= ($download['category'] ?? 'client') === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
    <label class="field">Nazwa<input name="name" maxlength="150" required value="<?= e($download['name'] ?? '') ?>"></label>
    <label class="field">Wersja<input name="version" maxlength="80" value="<?= e($download['version'] ?? '') ?>"></label>
    <label class="field">System / platforma<input name="platform" maxlength="150" placeholder="Windows, Linux, macOS…" value="<?= e($download['platform'] ?? '') ?>"></label>
    <label class="field">Kolejność<input name="sort_order" type="number" value="<?= e(isset($download['sort_order']) ? (string) $download['sort_order'] : '0') ?>"></label>
    <label class="field full">Oficjalna strona / pobieranie (HTTPS, opcjonalnie jeśli jest plik)<input name="website" type="url" maxlength="500" value="<?= e($download['website'] ?? '') ?>"></label>
    <label class="field full">Opis<textarea name="description" maxlength="5000"><?= e($download['description'] ?? '') ?></textarea></label>
    <label class="field">Ikona programu (PNG/JPG/GIF/WebP, maks. 2 MB)<input name="catalog_icon" type="file" accept="image/png,image/jpeg,image/gif,image/webp">
        <?php if (($icon = catalog_image_path($download['icon_path'] ?? null)) !== null): ?><span class="menu-image-preview"><img src="<?= e($icon) ?>" alt=""> Obecna ikona</span><span><input type="checkbox" name="remove_icon" value="1"> Usuń ikonę</span><?php endif; ?>
    </label>
    <label class="field">Zrzut ekranu (PNG/JPG/GIF/WebP, maks. 2 MB)<input name="catalog_screenshot" type="file" accept="image/png,image/jpeg,image/gif,image/webp">
        <?php if (($screenshot = catalog_image_path($download['screenshot_path'] ?? null)) !== null): ?><span class="menu-image-preview"><img src="<?= e($screenshot) ?>" alt=""> Obecny zrzut ekranu</span><span><input type="checkbox" name="remove_screenshot" value="1"> Usuń zrzut ekranu</span><?php endif; ?>
    </label>
    <?php
}
?>
