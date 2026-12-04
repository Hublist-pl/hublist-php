<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Warsaw');

const HUB_PROTOCOLS = ['ADC', 'ADCS', 'DCHUB', 'NMDC', 'NMDCS'];

function site_cookie_consent_accepted(): bool
{
    return is_string($_COOKIE['hublist_cookie_consent'] ?? null)
        && hash_equals('analytics', $_COOKIE['hublist_cookie_consent']);
}

function enforce_site_cookie_access(): void
{
    if (PHP_SAPI === 'cli' || site_cookie_consent_accepted()) {
        return;
    }

    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $unrestrictedScripts = [
        'about.php',
        'article.php',
        'articles.php',
        'client_stats_api.php',
        'common.php',
        'demo_api.php',
        'download_demo_client.php',
        'feed.php',
        'global_hublist_sync.php',
        'health.php',
        'hub_account_api.php',
        'hub_account_pairing.php',
        'hosting.php',
        'member_avatar.php',
        'pinger.php',
        'pinger_api.php',
        'setup.php',
        'sitemap.php',
        'visitor_ping.php',
        'winverli_admin_api.php',
        'winverli_orders_api.php',
        'winverli_worker_pair_api.php',
    ];
    if (in_array($script, $unrestrictedScripts, true)) {
        return;
    }

    if ((site_settings()['cookie_banner_enabled'] ?? '1') !== '1') {
        return;
    }

    $continue = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if ($continue === '' || $continue[0] !== '/') {
        $continue = '/';
    }
    header('Location: /about.php?' . http_build_query(['continue' => $continue], '', '&', PHP_QUERY_RFC3986), true, 302);
    exit;
}

enforce_site_cookie_access();

function app_config(): array
{
    static $config;
    if ($config === null) {
        $path = __DIR__ . '/config.php';
        if (!is_file($path)) {
            http_response_code(503);
            exit('Hublist nie została skonfigurowana. Uruchom setup.php.');
        }
        $config = require $path;
    }
    return $config;
}

function app_secret(): string
{
    $config = app_config();
    $secret = $config['app_secret'] ?? null;
    if (is_string($secret) && strlen($secret) >= 64) {
        return $secret;
    }
    static $warned = false;
    if (!$warned) {
        error_log('Hublist config.php has no app_secret; using a legacy derived key. Add a random app_secret to config.php.');
        $warned = true;
    }
    return hash('sha256', "hublist-legacy\0" . (string) ($config['db_password'] ?? '') . "\0" . (string) ($config['db_name'] ?? ''));
}

function hub_account_sync_registration_public_key(): string
{
    $pairedKey = db()->query("SELECT public_key FROM hub_account_sync_pairings
        WHERE status='approved' ORDER BY approved_at DESC LIMIT 1")->fetchColumn();
    if (is_string($pairedKey) && trim($pairedKey) !== '') {
        return $pairedKey;
    }

    $configuredKey = app_config()['hub_account_sync_public_key'] ?? '';
    return is_string($configuredKey) ? $configuredKey : '';
}

function encrypt_hub_account_sync_registration(string $username, string $password): string
{
    $publicKeyPem = hub_account_sync_registration_public_key();
    if (trim($publicKeyPem) === '') {
        throw new InvalidArgumentException('Rejestracja jest chwilowo niedostępna. Administrator musi połączyć panel Direct Connect z Hublist.pl.');
    }
    $publicKey = openssl_pkey_get_public($publicKeyPem);
    if ($publicKey === false) {
        throw new InvalidArgumentException('Rejestracja jest chwilowo niedostępna. Klucz synchronizacji kont huba wymaga poprawienia przez administratora.');
    }
    $keyDetails = openssl_pkey_get_details($publicKey);
    if (!is_array($keyDetails) || ($keyDetails['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
        || (int) ($keyDetails['bits'] ?? 0) < 2048) {
        throw new InvalidArgumentException('Rejestracja jest chwilowo niedostępna. Klucz synchronizacji kont huba musi być kluczem RSA.');
    }

    $masterKey = random_bytes(64);
    $iv = random_bytes(16);
    $payload = json_encode(
        ['username' => $username, 'password' => $password],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    if (!is_string($payload)) {
        throw new RuntimeException('Nie udało się przygotować danych synchronizacji konta.');
    }
    $ciphertext = openssl_encrypt(
        $payload,
        'aes-256-cbc',
        substr($masterKey, 0, 32),
        OPENSSL_RAW_DATA,
        $iv
    );
    $wrappedKey = '';
    if (!is_string($ciphertext)
        || !openssl_public_encrypt($masterKey, $wrappedKey, $publicKey, OPENSSL_PKCS1_OAEP_PADDING)) {
        throw new RuntimeException('Nie udało się zaszyfrować danych synchronizacji konta.');
    }
    $mac = hash_hmac(
        'sha256',
        "hub-account-sync-v1\0" . $iv . $ciphertext,
        substr($masterKey, 32, 32),
        true
    );
    $envelope = json_encode([
        'version' => 1,
        'wrapped_key' => base64_encode($wrappedKey),
        'iv' => base64_encode($iv),
        'ciphertext' => base64_encode($ciphertext),
        'mac' => base64_encode($mac),
    ], JSON_UNESCAPED_SLASHES);
    if (!is_string($envelope)) {
        throw new RuntimeException('Nie udało się zapisać danych synchronizacji konta.');
    }
    return $envelope;
}

function encrypt_secret_value(string $value): string
{
    $key = hash('sha256', "hublist-secret-encryption-v1\0" . app_secret(), true);
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'hublist-secret-v1', 16);
    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new RuntimeException('Nie udało się zaszyfrować sekretu.');
    }
    return 'enc:v1:' . base64_encode($nonce . $tag . $ciphertext);
}

function decrypt_secret_value(string $value): string
{
    if (!str_starts_with($value, 'enc:v1:')) {
        return $value;
    }
    $payload = base64_decode(substr($value, 7), true);
    if (!is_string($payload) || strlen($payload) < 28) {
        throw new RuntimeException('Zapisany sekret ma nieprawidłowy format.');
    }
    $key = hash('sha256', "hublist-secret-encryption-v1\0" . app_secret(), true);
    $plaintext = openssl_decrypt(
        substr($payload, 28),
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        substr($payload, 0, 12),
        substr($payload, 12, 16),
        'hublist-secret-v1'
    );
    if (!is_string($plaintext)) {
        throw new RuntimeException('Nie udało się odszyfrować zapisanego sekretu.');
    }
    return $plaintext;
}

function protocol_badge_class(string $protocol): string
{
    return match (strtoupper(trim($protocol))) {
        'ADC' => 'protocol-adc',
        'ADCS' => 'protocol-adcs',
        'DCHUB' => 'protocol-dchub',
        'NMDCS' => 'protocol-nmdcs',
        default => 'protocol-nmdc',
    };
}

function protocol_badge(string $protocol, ?string $label = null): string
{
    $protocol = strtoupper(trim($protocol));
    $icon = in_array($protocol, ['ADCS', 'NMDCS'], true) ? '🔒' : '↔';
    return '<span class="protocol-icon ' . e(protocol_badge_class($protocol)) . '"><span aria-hidden="true">'
        . $icon . '</span>' . e($label ?? $protocol) . '</span>';
}

function create_database_connection(array $config): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $config['db_host'], (int) $config['db_port'], $config['db_name']);
    return new PDO($dsn, $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function run_database_upgrades(PDO $pdo): void
{
    upgrade_download_catalog($pdo);
    upgrade_demo_download_tracking($pdo);
    upgrade_download_assets($pdo);
    upgrade_hub_details($pdo);
    upgrade_visitor_tracking($pdo);
    upgrade_navigation_menu($pdo);
    upgrade_global_hublist($pdo);
    upgrade_application_error_logs($pdo);
    upgrade_ping_history_source($pdo);
    upgrade_ping_connect_time($pdo);
    upgrade_admin_quick_ping_events($pdo);
    upgrade_website_quick_ping_events($pdo);
    upgrade_remote_pinger($pdo);
    upgrade_hub_custom_info($pdo);
    upgrade_observed_hub_users($pdo);
    upgrade_admin_security($pdo);
    upgrade_admin_profile($pdo);
    upgrade_community_features($pdo);
    upgrade_site_content($pdo);
}

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        enforce_maintenance_mode($pdo);
        return $pdo;
    }
    $pdo = create_database_connection(app_config());
    run_database_upgrades($pdo);
    enforce_ip_ban($pdo);
    enforce_maintenance_mode($pdo);
    $GLOBALS['hublist_pdo'] = $pdo;
    install_application_error_handlers();
    return $pdo;
}

function upgrade_demo_download_tracking(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS demo_download_stats (
        download_key VARCHAR(64) NOT NULL PRIMARY KEY,
        request_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
        last_requested_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $stmt = $pdo->prepare("INSERT IGNORE INTO demo_download_stats (download_key) VALUES (?)");
    $stmt->execute(['panel-direct-connect-demo-windows']);
    $stmt->execute(['panel-direct-connect-client-demo-windows']);
}

function install_hublist_database(
    string $dbHost,
    string $dbPort,
    string $dbName,
    string $dbUser,
    string $dbPassword,
    string $admin,
    string $password,
    string $confirm
): void {
    if (is_file(__DIR__ . '/config.php')) {
        throw new RuntimeException('Znaleziono config.php. Usuń plik dopiero po sprawdzeniu konfiguracji bazy, aby ponowić instalację. Nie usuwaj bazy danych.');
    }
    try {
            if (!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/', $admin)) {
                throw new RuntimeException('Login administratora: 3–64 znaki (litery, cyfry, kropka, podkreślenie lub myślnik).');
            }
            if (strlen($password) < 14 || strlen($password) > 72) {
                throw new RuntimeException('Hasło administratora musi mieć od 14 do 72 bajtów.');
            }
            if (!hash_equals($password, $confirm)) {
                throw new RuntimeException('Wpisane hasła nie są takie same.');
            }
            if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $dbName)
                || !preg_match('/^[a-zA-Z0-9_.-]{1,128}$/', $dbUser)
                || !preg_match('/^[a-zA-Z0-9.-]{1,253}$/', $dbHost)) {
                throw new RuntimeException('Nieprawidłowa nazwa bazy, użytkownika lub serwera MySQL.');
            }
            $port = filter_var($dbPort, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 65535],
            ]);
            if ($port === false) {
                throw new RuntimeException('Port MySQL musi być liczbą od 1 do 65535.');
            }
            $missingExtensions = [];
            foreach (['pdo_mysql' => 'PDO MySQL', 'curl' => 'cURL', 'dom' => 'DOM', 'openssl' => 'OpenSSL', 'bz2' => 'BZip2', 'fileinfo' => 'Fileinfo'] as $extension => $label) {
                if (!extension_loaded($extension)) {
                    $missingExtensions[] = $label;
                }
            }
            if ($missingExtensions !== []) {
                throw new RuntimeException('Na hostingu brakuje rozszerzeń PHP: ' . implode(', ', $missingExtensions) . '.');
            }

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if ($passwordHash === false) {
                throw new RuntimeException('Nie udało się zabezpieczyć hasła administratora.');
            }

            $config = [
                'db_host' => $dbHost,
                'db_port' => $port,
                'db_name' => $dbName,
                'db_user' => $dbUser,
                'db_password' => $dbPassword,
                'app_secret' => bin2hex(random_bytes(32)),
                'hub_account_sync_public_key' => '',
            ];
            $configFile = "<?php\nreturn " . var_export($config, true) . ";\n";
            $configPath = __DIR__ . '/config.php';
            $configHandle = @fopen($configPath, 'x');
            if ($configHandle === false) {
                throw new RuntimeException('Nie można bezpiecznie utworzyć config.php. Sprawdź uprawnienia katalogu.');
            }
            $written = fwrite($configHandle, $configFile);
            fclose($configHandle);
            if ($written !== strlen($configFile)) {
                @unlink($configPath);
                throw new RuntimeException('Nie udało się zapisać pełnej konfiguracji aplikacji.');
            }
            @chmod($configPath, 0600);

            try {
                $pdo = create_database_connection($config);
                $statements = [
                    "CREATE TABLE IF NOT EXISTS admins (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        username VARCHAR(64) NOT NULL UNIQUE,
                        password_hash VARCHAR(255) NOT NULL,
                        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                    "CREATE TABLE IF NOT EXISTS hubs (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(150) NOT NULL,
                        protocol ENUM('ADC','ADCS','DCHUB','NMDC','NMDCS') NOT NULL,
                        host VARCHAR(253) NOT NULL,
                        port SMALLINT UNSIGNED NOT NULL,
                        local_only TINYINT(1) NOT NULL DEFAULT 0,
                        country CHAR(2) NULL,
                        country_source VARCHAR(12) NULL,
                        country_ip VARCHAR(45) NULL,
                        submission_source VARCHAR(24) NOT NULL DEFAULT 'unknown',
                        last_ping_source VARCHAR(24) NULL,
                        website_quick_ping_at DATETIME NULL,
                        protocol_probe_enabled TINYINT(1) NOT NULL DEFAULT 0,
                        hub_extra_port SMALLINT UNSIGNED NULL,
                        description MEDIUMTEXT NULL,
                        software VARCHAR(120) NULL,
                        software_icon_path VARCHAR(255) NULL,
                        website VARCHAR(500) NULL,
                        icon_url VARCHAR(500) NULL,
                        status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
                        pinger_status VARCHAR(32) NULL,
                        pinger_error VARCHAR(255) NULL,
                        ping_ms INT UNSIGNED NULL,
                        connect_ms INT UNSIGNED NULL,
                        last_ping_at DATETIME NULL,
                        tls_cert_valid TINYINT(1) NULL,
                        tls_cert_expires DATETIME NULL,
                        tls_cert_issuer VARCHAR(255) NULL,
                        tls_fingerprint CHAR(64) NULL,
                        tls_trusted_fingerprint CHAR(64) NULL,
                        hub_name VARCHAR(150) NULL,
                        hub_topic TEXT NULL,
                        online_users INT UNSIGNED NULL,
                        shared_bytes BIGINT UNSIGNED NULL,
                        operators_online INT UNSIGNED NULL,
                        owner_token_hash CHAR(64) NULL,
                        owner_ping_at DATETIME NULL,
                        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        verified_at DATETIME NULL,
                        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        INDEX idx_hubs_public (status, name),
                        INDEX idx_hubs_recent (created_at),
                        INDEX idx_hubs_endpoint (host, port, protocol)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                    "CREATE TABLE IF NOT EXISTS ping_history (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        hub_id BIGINT UNSIGNED NOT NULL,
                        source VARCHAR(16) NOT NULL DEFAULT 'unknown',
                        is_online TINYINT(1) NOT NULL,
                        ping_ms INT UNSIGNED NULL,
                        connect_ms INT UNSIGNED NULL,
                        tls_cert_valid TINYINT(1) NULL,
                        tls_cert_expires DATETIME NULL,
                        online_users INT UNSIGNED NULL,
                        shared_bytes BIGINT UNSIGNED NULL,
                        operators_online INT UNSIGNED NULL,
                        checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_ping_hub_time (hub_id, checked_at),
                        INDEX idx_ping_history_checked_at (checked_at),
                        CONSTRAINT fk_ping_hub FOREIGN KEY (hub_id) REFERENCES hubs(id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                    "CREATE TABLE IF NOT EXISTS hub_sources (
                        hub_id BIGINT UNSIGNED NOT NULL,
                        source_id VARCHAR(64) NOT NULL,
                        source_name VARCHAR(120) NOT NULL,
                        feed_url VARCHAR(500) NOT NULL,
                        imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (hub_id, source_id),
                        CONSTRAINT fk_hub_sources_hub FOREIGN KEY (hub_id) REFERENCES hubs(id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                    "CREATE TABLE IF NOT EXISTS downloads (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        category VARCHAR(24) NOT NULL DEFAULT 'client',
                        name VARCHAR(150) NOT NULL,
                        version VARCHAR(80) NULL,
                        description MEDIUMTEXT NULL,
                        website VARCHAR(500) NOT NULL,
                        platform VARCHAR(150) NULL,
                        sort_order INT NOT NULL DEFAULT 0,
                        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_downloads_order (category, sort_order, name)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                    "CREATE TABLE IF NOT EXISTS submissions (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        ip_hash CHAR(64) NOT NULL,
                        submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_submissions_ip_date (ip_hash, submitted_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                    "CREATE TABLE IF NOT EXISTS admin_login_attempts (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        ip_hash CHAR(64) NOT NULL,
                        attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_login_attempts_ip_date (ip_hash, attempted_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                    "CREATE TABLE IF NOT EXISTS app_settings (
                        setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
                        setting_value VARCHAR(255) NOT NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                ];
                foreach ($statements as $statement) {
                    $pdo->exec($statement);
                }
                run_database_upgrades($pdo);

                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare('INSERT INTO admins (username, password_hash) VALUES (?, ?)');
                    $stmt->execute([$admin, $passwordHash]);
                    $stmt = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES ('pinger_nick', ?)");
                    $stmt->execute(['Hublist-Pinger']);

                    $downloads = [
                        ['client', 'AirDC++', 'https://github.com/airdcpp/airdcpp-windows/releases', 'Oficjalne wydania klienta Direct Connect dla Windows.'],
                        ['client', 'DC++', 'https://dcpp.net/download', 'Klient Direct Connect dla Windows.'],
                        ['client', 'EiskaltDC++', 'https://github.com/eiskaltdcpp/eiskaltdcpp/releases', 'Klient Direct Connect dostępny na wielu platformach.'],
                        ['client', 'FlylinkDC++ (repozytorium społeczności)', 'https://github.com/pavel-pimenov/flylinkdc-r6xx', 'Społecznościowe repozytorium kodu klienta FlylinkDC++. Sprawdź instrukcje kompilacji i dostępność wydań.'],
                        ['client', 'Jucy', 'https://github.com/Quicksilver666/jucy', 'Klient Direct Connect oparty na Javie; repozytorium społecznościowe. Sprawdź zgodność i wydania.'],
                        ['client', 'ShakesPeer', 'https://github.com/rufuscoder/Shakespeer', 'Wieloplatformowy klient Direct Connect z repozytorium społecznościowym.'],
                        ['client', 'ncdc', 'https://dev.yorhel.nl/ncdc', 'Lekki klient Direct Connect z interfejsem tekstowym; obsługuje ADC i NMDC. Projekt jest utrzymywany pasywnie.'],
                        ['client', 'ApexDC++ (wersja archiwalna)', 'https://sourceforge.net/projects/apexdc/', 'Klasyczny klient Direct Connect. Projekt archiwalny; sprawdź zgodność i skanuj pobrane pliki.'],
                        ['client', 'TorrentDC++ (archiwalny)', 'https://sourceforge.net/projects/p2ptorrentdc/', 'Historyczny klient Windows obsługujący Direct Connect, ADC i BitTorrent. Przed użyciem sprawdź dostępność oraz bezpieczeństwo plików projektu.'],
                        ['client', 'FearDC', 'https://github.com/RoLex/feardc', 'Fork klienta DC++ z obsługą TLS dla NMDC; repozytorium zawiera kod i informacje o wydaniach.'],
                        ['client', 'StrongDC++ (projekt historyczny)', 'https://en.wikipedia.org/wiki/DC%2B%2B', 'Historyczny klient i baza dla wielu forków DC++. Link do przeglądu klientów; brak zweryfikowanego instalatora.'],
                        ['client', 'Open Direct Connect (klient historyczny)', 'https://en.wikipedia.org/wiki/Direct_Connect_(protocol)', 'Historyczny klient Direct Connect, niekompletny i nieutrzymywany. Link prowadzi do opisu protokołu; brak zweryfikowanego wydania do pobrania.'],
                        ['server', 'Verlihub', 'https://github.com/Verlihub/verlihub/releases', 'Serwer hubów Direct Connect NMDC dla systemu Linux.'],
                        ['server', 'ADCH++', 'https://sourceforge.net/projects/adchpp/files/', 'Archiwum wydań serwera hubów Direct Connect ADC.'],
                        ['server', 'µHub (uhub)', 'https://github.com/janvidar/uhub', 'Lekki serwer hubów ADC z otwartym kodem źródłowym.'],
                        ['server', 'Luadch', 'https://github.com/luadch/luadch', 'Serwer hubów ADC napisany w Lua.'],
                        ['server', 'Luadch-ng', 'https://github.com/luadch-ng/luadch-ng', 'Nowszy, rozwijany fork serwera Luadch dla ADC/ADCS.'],
                        ['server', 'go-dcpp', 'https://github.com/direct-connect/go-dcpp', 'Hybrydowy serwer Direct Connect napisany w Go.'],
                        ['server', 'YnHub (archiwalny)', 'https://portableapps.com/node/25130', 'Serwer hubów DC++ dla Windows; rozwój zakończono w 2008 r. Link do archiwalnego opisu, nie do instalatora.'],
                        ['server', 'ADCHub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum adchub-0.3-beta-release.rar, niezweryfikowane.'],
                        ['server', 'Admi Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum admihub-v0.028a.zip, niezweryfikowane.'],
                        ['server', 'Black DC (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum bdch-v0.20-alpha1-R0.rar, niezweryfikowane.'],
                        ['server', 'DC Galaxy Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum DC-Galaxy.pr-0.6.rar, niezweryfikowane.'],
                        ['server', 'DCH Pro (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum dchpro_0.0.0.4-alpha.rar, niezweryfikowane.'],
                        ['server', 'Dev Direct Connect (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum DDCH_svn292fixed_mod_by_sonickillu.rar, niezweryfikowane.'],
                        ['server', 'Digital Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum digitalhub-2.0.7.zip, niezweryfikowane.'],
                        ['server', 'Direct Connect Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum dchubsetup-20.zip, niezweryfikowane.'],
                        ['server', 'Dot Net Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum Dot-Net-Hub-1.0-beta.rar, niezweryfikowane.'],
                        ['server', 'Drakes DcPhantom (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum Phantom.Alpha.4.zip, niezweryfikowane.'],
                        ['server', 'DSHub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum DSHub-Windows-Installer-Theta-RC4.zip, niezweryfikowane.'],
                        ['server', 'HexHub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum HeXHub_EN_5.01hFirewall1.08.zip, niezweryfikowane.'],
                        ['server', 'LatHack (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum lathack_dc_hub_v0.5a.rar, niezweryfikowane.'],
                        ['server', 'NAAF DC Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum naaf0.7.25.tar.tar, niezweryfikowane.'],
                        ['server', 'Nitro (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum Nitro_Hub_build_0.8.rar, niezweryfikowane.'],
                        ['server', 'ODCH Console (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum ODCHSetup-0.4.2.zip, niezweryfikowane.'],
                        ['server', 'Open DC (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum opendchub-0.7.15.tar.gz, niezweryfikowane.'],
                        ['server', 'RDC (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum RDCSetup-2.4.1.zip, niezweryfikowane.'],
                        ['server', 'SBSoft EA Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum sbsoft-ea_hub.zip, niezweryfikowane.'],
                        ['server', 'SDCH (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum SDCH0342.rar, niezweryfikowane.'],
                        ['server', 'TamilHub Server (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum tamilhub_server_v1.0.rar, niezweryfikowane.'],
                        ['server', 'Underground DC Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum undergrounddc-hub.zip, niezweryfikowane.'],
                        ['server', 'V-HuB (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum v-hub_1.0.zip, niezweryfikowane.'],
                        ['server', 'X-Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum xHub_v0.2.5.6.tar.gz, niezweryfikowane.'],
                        ['server', 'XS Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum xshub-r5.5.zip, niezweryfikowane.'],
                        ['server', 'Yabba (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum yabba0.9.72.zip, niezweryfikowane.'],
                        ['server', 'Yadch (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum yadch0.95.zip, niezweryfikowane.'],
                        ['server', 'YHub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum yhub388t1_ita_by_PeppezZ.zip, niezweryfikowane.'],
                        ['server', 'Zefir HUBsoft++ (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum zhpp.0.4.siberia.rar, niezweryfikowane.'],
                        ['server', 'ZpoC Room Server (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum zpoc_room_server1.4.124.zip, niezweryfikowane.'],
                        ['server', 'Aquila DC (nazwa historyczna, niezweryfikowana)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Nazwa historyczna podana przez administratora; nie znaleziono potwierdzonego wpisu ani pliku na wskazanej liście.'],
                        ['server', 'Verigio — Virtual Network Hub (nazwa historyczna, niezweryfikowana)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Nazwa historyczna podana przez administratora; nie znaleziono potwierdzonego wpisu ani pliku na wskazanej liście.'],
                        ['server', 'Hub-Link (nazwa historyczna, niezweryfikowana)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Nazwa historyczna podana przez administratora; nie znaleziono potwierdzonego wpisu ani pliku na wskazanej liście.'],
                        ['other', 'Octopus DC-Linker (łączenie hubów)', 'https://github.com/burek/Octopus-DC-Linker', 'Narzędzie NMDC napisane w PHP do łączenia kilku hubów w jedną sieć; to linker, a nie samodzielny hubsoft.'],
                        ['server', 'PtokaX', 'http://www.ptokax.org/', 'Serwer hubów NMDC z obsługą Lua; oficjalna strona używa HTTP.'],
                    ];
                    $stmt = $pdo->prepare('INSERT INTO downloads (category, name, website, description) VALUES (?, ?, ?, ?)');
                    foreach ($downloads as $download) {
                        $stmt->execute($download);
                    }
                    $pdo->commit();
                } catch (Throwable $seedException) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $seedException;
                }

            } catch (Throwable $exception) {
                @unlink($configPath);
                throw $exception;
            }
    } catch (Throwable $exception) {
        throw $exception instanceof PDOException
            ? new RuntimeException('Nie udało się połączyć z MySQL albo utworzyć tabel. Sprawdź nazwę bazy, login, hasło i uprawnienia użytkownika.', 0, $exception)
            : $exception;
    }
}

function upgrade_application_error_logs(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS application_error_logs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        severity ENUM('error','warning','info') NOT NULL DEFAULT 'error',
        component VARCHAR(100) NOT NULL,
        message TEXT NOT NULL,
        file_name VARCHAR(255) NULL,
        line_number INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_application_error_logs_created (created_at,id),
        INDEX idx_application_error_logs_severity (severity,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

function log_application_event(
    PDO $pdo,
    string $severity,
    string $component,
    string $message,
    ?Throwable $exception = null,
    ?string $fileName = null,
    ?int $lineNumber = null
): void {
    if (!in_array($severity, ['error', 'warning', 'info'], true)) {
        throw new InvalidArgumentException('Nieprawidłowy poziom zdarzenia.');
    }
    $file = $exception !== null ? basename($exception->getFile())
        : ($fileName !== null ? basename($fileName) : null);
    $line = $exception !== null ? $exception->getLine() : $lineNumber;
    $statement = $pdo->prepare(
        'INSERT INTO application_error_logs (severity,component,message,file_name,line_number)
         VALUES (?,?,?,?,?)'
    );
    $statement->execute([
        $severity,
        substr($component, 0, 100),
        substr($message, 0, 4000),
        $file !== null ? substr($file, 0, 255) : null,
        $line,
    ]);
    $pdo->exec('DELETE FROM application_error_logs
        WHERE created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY
        OR id NOT IN (SELECT id FROM (
            SELECT id FROM application_error_logs ORDER BY id DESC LIMIT 1000
        ) retained_logs)');
}

function upgrade_ping_history_source(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    if (!$pdo->query("SHOW TABLES LIKE 'ping_history'")->fetchColumn()) {
        return;
    }
    if (!$pdo->query("SHOW COLUMNS FROM ping_history LIKE 'source'")->fetch()) {
        $pdo->exec("ALTER TABLE ping_history
            ADD source VARCHAR(16) NOT NULL DEFAULT 'unknown' AFTER hub_id");
    }
    $checked = true;
}

function upgrade_ping_connect_time(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    if ($pdo->query("SHOW TABLES LIKE 'hubs'")->fetchColumn()
        && !$pdo->query("SHOW COLUMNS FROM hubs LIKE 'connect_ms'")->fetch()) {
        $pdo->exec('ALTER TABLE hubs ADD connect_ms INT UNSIGNED NULL AFTER ping_ms');
    }
    if ($pdo->query("SHOW TABLES LIKE 'ping_history'")->fetchColumn()
        && !$pdo->query("SHOW COLUMNS FROM ping_history LIKE 'connect_ms'")->fetch()) {
        $pdo->exec('ALTER TABLE ping_history ADD connect_ms INT UNSIGNED NULL AFTER ping_ms');
    }
    $checked = true;
}

function upgrade_admin_quick_ping_events(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_quick_ping_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        hub_id BIGINT UNSIGNED NULL,
        protocol ENUM('ADC','ADCS','DCHUB','NMDC','NMDCS') NOT NULL,
        host VARCHAR(253) NOT NULL,
        port SMALLINT UNSIGNED NOT NULL,
        hub_name VARCHAR(150) NULL,
        ping_status VARCHAR(32) NOT NULL,
        ping_error VARCHAR(255) NULL,
        ping_ms INT UNSIGNED NULL,
        connect_ms INT UNSIGNED NULL,
        online_users BIGINT UNSIGNED NULL,
        shared_bytes BIGINT UNSIGNED NULL,
        operators_online INT UNSIGNED NULL,
        checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_admin_quick_ping_checked (checked_at,id),
        INDEX idx_admin_quick_ping_endpoint (host,port,checked_at,id),
        INDEX idx_admin_quick_ping_hub (hub_id,checked_at,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM admin_quick_ping_events LIKE 'hub_id'")->fetch()) {
        $pdo->exec('ALTER TABLE admin_quick_ping_events ADD hub_id BIGINT UNSIGNED NULL AFTER id');
    }
    if (!$pdo->query("SHOW INDEX FROM admin_quick_ping_events WHERE Key_name='idx_admin_quick_ping_hub'")->fetch()) {
        $pdo->exec('ALTER TABLE admin_quick_ping_events ADD INDEX idx_admin_quick_ping_hub (hub_id,checked_at,id)');
    }
    $checked = true;
}

function upgrade_website_quick_ping_events(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS website_quick_ping_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        hub_id BIGINT UNSIGNED NOT NULL,
        protocol ENUM('ADC','ADCS','DCHUB','NMDC','NMDCS') NOT NULL,
        host VARCHAR(253) NOT NULL,
        port SMALLINT UNSIGNED NOT NULL,
        hub_name VARCHAR(150) NULL,
        ping_status VARCHAR(32) NOT NULL,
        ping_error VARCHAR(255) NULL,
        ping_ms INT UNSIGNED NULL,
        connect_ms INT UNSIGNED NULL,
        online_users BIGINT UNSIGNED NULL,
        shared_bytes BIGINT UNSIGNED NULL,
        operators_online INT UNSIGNED NULL,
        checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_website_quick_ping_checked (checked_at,id),
        INDEX idx_website_quick_ping_endpoint (host,port,checked_at,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

function upgrade_remote_pinger(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    if (!$pdo->query("SHOW TABLES LIKE 'hubs'")->fetchColumn()) {
        // The core `hubs` table is created later during first-time setup;
        // the foreign keys below depend on it, so defer until a later
        // request once setup has finished creating the core schema.
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS remote_pinger_pairing (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        token_hash CHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS remote_pinger_clients (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        client_name VARCHAR(100) NOT NULL,
        token_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_seen_at DATETIME NULL,
        last_ip VARCHAR(45) NULL,
        revoked_at DATETIME NULL,
        is_enabled TINYINT(1) NOT NULL DEFAULT 1,
        INDEX idx_remote_pinger_clients_active (revoked_at,last_seen_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM remote_pinger_clients LIKE 'is_enabled'")->fetch()) {
        $pdo->exec('ALTER TABLE remote_pinger_clients ADD COLUMN is_enabled TINYINT(1) NOT NULL DEFAULT 1');
    }
    if (!$pdo->query("SHOW COLUMNS FROM remote_pinger_clients LIKE 'worker_running'")->fetch()) {
        $pdo->exec('ALTER TABLE remote_pinger_clients ADD COLUMN worker_running TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!$pdo->query("SHOW COLUMNS FROM remote_pinger_clients LIKE 'worker_seen_at'")->fetch()) {
        $pdo->exec('ALTER TABLE remote_pinger_clients ADD COLUMN worker_seen_at DATETIME NULL');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS remote_pinger_leases (
        hub_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        client_id BIGINT UNSIGNED NOT NULL,
        lease_until DATETIME NOT NULL,
        INDEX idx_remote_pinger_leases_expiry (lease_until),
        CONSTRAINT fk_remote_pinger_lease_hub FOREIGN KEY (hub_id)
            REFERENCES hubs(id) ON DELETE CASCADE,
        CONSTRAINT fk_remote_pinger_lease_client FOREIGN KEY (client_id)
            REFERENCES remote_pinger_clients(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS remote_pinger_exclusions (
        hub_id BIGINT UNSIGNED NOT NULL,
        client_id BIGINT UNSIGNED NOT NULL,
        excluded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (hub_id,client_id),
        INDEX idx_remote_pinger_exclusions_client (client_id,excluded_at),
        CONSTRAINT fk_remote_pinger_exclusion_hub FOREIGN KEY (hub_id)
            REFERENCES hubs(id) ON DELETE CASCADE,
        CONSTRAINT fk_remote_pinger_exclusion_client FOREIGN KEY (client_id)
            REFERENCES remote_pinger_clients(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS remote_pinger_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        hub_id BIGINT UNSIGNED NOT NULL,
        event_type VARCHAR(64) NOT NULL,
        message VARCHAR(1000) NOT NULL,
        occurred_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        INDEX idx_remote_pinger_events_hub_time (hub_id,occurred_at,id),
        INDEX idx_remote_pinger_events_expiry (occurred_at),
        CONSTRAINT fk_remote_pinger_event_hub FOREIGN KEY (hub_id)
            REFERENCES hubs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $eventTypeColumn = $pdo->query(
        "SHOW COLUMNS FROM remote_pinger_events LIKE 'event_type'"
    )->fetch(PDO::FETCH_ASSOC);
    $eventTypeLength = $eventTypeColumn !== false
        && preg_match('/^varchar\((\d+)\)/i', (string)$eventTypeColumn['Type'], $eventTypeMatch)
        ? (int)$eventTypeMatch[1] : 0;
    if ($eventTypeLength > 0 && $eventTypeLength < 64) {
        $pdo->exec('ALTER TABLE remote_pinger_events MODIFY event_type VARCHAR(64) NOT NULL');
    }
    $pdo->exec("DELETE FROM remote_pinger_events
        WHERE occurred_at < UTC_TIMESTAMP(3) - INTERVAL 7 DAY LIMIT 500");
    $pdo->exec("CREATE TABLE IF NOT EXISTS remote_pinger_hubs (
        hub_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        client_id BIGINT UNSIGNED NOT NULL,
        is_owned TINYINT(1) NOT NULL DEFAULT 1,
        pinger_nick VARCHAR(32) NULL,
        pinger_description VARCHAR(80) NULL,
        pinger_version VARCHAR(40) NULL,
        pinger_email VARCHAR(254) NULL,
        pinger_connection VARCHAR(32) NULL,
        pinger_tag_client VARCHAR(32) NULL,
        pinger_tag_version VARCHAR(24) NULL,
        pinger_tag_mode CHAR(1) NULL,
        pinger_tag_hubs VARCHAR(11) NULL,
        pinger_tag_slots VARCHAR(2) NULL,
        pinger_show_stats_link TINYINT(1) NULL,
        pinger_share_bytes BIGINT UNSIGNED NULL,
        pinger_password TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_remote_pinger_hubs_client (client_id,created_at),
        CONSTRAINT fk_remote_pinger_hub_hub FOREIGN KEY (hub_id)
            REFERENCES hubs(id) ON DELETE CASCADE,
        CONSTRAINT fk_remote_pinger_hub_client FOREIGN KEY (client_id)
            REFERENCES remote_pinger_clients(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $remoteHubColumns = [
        'is_owned' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'pinger_nick' => 'VARCHAR(32) NULL',
        'pinger_description' => 'VARCHAR(80) NULL',
        'pinger_version' => 'VARCHAR(40) NULL',
        'pinger_email' => 'VARCHAR(254) NULL',
        'pinger_connection' => 'VARCHAR(32) NULL',
        'pinger_tag_client' => 'VARCHAR(32) NULL',
        'pinger_tag_version' => 'VARCHAR(24) NULL',
        'pinger_tag_mode' => 'CHAR(1) NULL',
        'pinger_tag_hubs' => 'VARCHAR(11) NULL',
        'pinger_tag_slots' => 'VARCHAR(2) NULL',
        'pinger_show_stats_link' => 'TINYINT(1) NULL',
        'pinger_share_bytes' => 'BIGINT UNSIGNED NULL',
        'pinger_password' => 'TEXT NULL',
    ];
    foreach ($remoteHubColumns as $column => $definition) {
        if (!$pdo->query("SHOW COLUMNS FROM remote_pinger_hubs LIKE " . $pdo->quote($column))->fetch()) {
            $pdo->exec('ALTER TABLE remote_pinger_hubs ADD COLUMN `' . $column . '` ' . $definition);
        }
    }
    $primaryColumns = $pdo->query(
        "SELECT COLUMN_NAME FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='remote_pinger_hubs' AND INDEX_NAME='PRIMARY'
         ORDER BY SEQ_IN_INDEX"
    )->fetchAll(PDO::FETCH_COLUMN);
    if ($primaryColumns === ['hub_id']) {
        $pdo->exec('ALTER TABLE remote_pinger_hubs DROP PRIMARY KEY, ADD PRIMARY KEY (hub_id,client_id)');
    } elseif ($primaryColumns !== ['hub_id', 'client_id']) {
        throw new RuntimeException('Nieoczekiwany klucz główny tabeli remote_pinger_hubs.');
    }
    $checked = true;
}

function windows_pinger_enabled(PDO $pdo): bool
{
    $value = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='windows_pinger_enabled'")
        ->fetchColumn();
    return $value === false || (string) $value !== '0';
}

function website_pinger_enabled(PDO $pdo): bool
{
    $value = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='website_pinger_enabled'")
        ->fetchColumn();
    return $value !== false && (string) $value !== '0';
}

function upgrade_observed_hub_users(PDO $pdo): void
{
    static $checked = false;
    if ($checked || !$pdo->query("SHOW TABLES LIKE 'hubs'")->fetchColumn()) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS observed_hub_snapshots (
        endpoint_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
        observed_at DATETIME NOT NULL,
        observed_count SMALLINT UNSIGNED NOT NULL,
        online_users BIGINT UNSIGNED NULL,
        ip_stats_available TINYINT(1) NOT NULL DEFAULT 0,
        INDEX (observed_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS observed_hub_users (
        endpoint_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        nick VARBINARY(255) NOT NULL,
        share_bytes BIGINT UNSIGNED NULL,
        first_seen DATETIME NULL,
        client_name VARCHAR(80) NULL,
        client_version VARCHAR(40) NULL,
        is_operator TINYINT(1) NULL,
        PRIMARY KEY (endpoint_key,nick),
        INDEX idx_observed_hub_users_nick (nick),
        CONSTRAINT fk_observed_hub_snapshot FOREIGN KEY (endpoint_key)
            REFERENCES observed_hub_snapshots(endpoint_key) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS observed_hub_client_stats (
        endpoint_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        client_name VARCHAR(80) NOT NULL,
        client_version VARCHAR(40) NOT NULL DEFAULT '',
        user_count INT UNSIGNED NOT NULL,
        PRIMARY KEY (endpoint_key,client_name,client_version),
        INDEX idx_observed_hub_clients (client_name,client_version),
        CONSTRAINT fk_observed_hub_client_snapshot FOREIGN KEY (endpoint_key)
            REFERENCES observed_hub_snapshots(endpoint_key) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS observed_hub_ip_snapshot (
        endpoint_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        ip_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        user_count SMALLINT UNSIGNED NOT NULL,
        PRIMARY KEY (endpoint_key,ip_hash),
        CONSTRAINT fk_observed_hub_ip_snapshot FOREIGN KEY (endpoint_key)
            REFERENCES observed_hub_snapshots(endpoint_key) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS observed_hub_ip_history (
        endpoint_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        ip_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        last_seen DATETIME NOT NULL,
        PRIMARY KEY (endpoint_key,ip_hash),
        INDEX idx_observed_hub_ip_last_seen (last_seen)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM observed_hub_snapshots LIKE 'ip_stats_available'")->fetch()) {
        $pdo->exec('ALTER TABLE observed_hub_snapshots ADD ip_stats_available TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!$pdo->query("SHOW COLUMNS FROM observed_hub_users LIKE 'first_seen'")->fetch()) {
        $pdo->exec('ALTER TABLE observed_hub_users ADD first_seen DATETIME NULL');
        $pdo->exec('UPDATE observed_hub_users u JOIN observed_hub_snapshots s ON s.endpoint_key=u.endpoint_key
            SET u.first_seen=s.observed_at WHERE u.first_seen IS NULL');
    }
    if (!$pdo->query("SHOW COLUMNS FROM observed_hub_users LIKE 'client_name'")->fetch()) {
        $pdo->exec('ALTER TABLE observed_hub_users ADD client_name VARCHAR(80) NULL');
    }
    if (!$pdo->query("SHOW COLUMNS FROM observed_hub_users LIKE 'client_version'")->fetch()) {
        $pdo->exec('ALTER TABLE observed_hub_users ADD client_version VARCHAR(40) NULL');
    }
    if (!$pdo->query("SHOW COLUMNS FROM observed_hub_users LIKE 'is_operator'")->fetch()) {
        $pdo->exec('ALTER TABLE observed_hub_users ADD is_operator TINYINT(1) NULL');
    }
    if (!$pdo->query("SHOW INDEX FROM observed_hub_users WHERE Key_name='idx_observed_hub_users_nick'")->fetch()) {
        $pdo->exec('ALTER TABLE observed_hub_users ADD INDEX idx_observed_hub_users_nick (nick)');
    }
    $checked = true;
}

function upgrade_hub_custom_info(PDO $pdo): void
{
    static $checked = false;
    if ($checked || !$pdo->query("SHOW TABLES LIKE 'hubs'")->fetchColumn()) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS hub_info_rules (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        label VARCHAR(100) NOT NULL,
        protocol VARCHAR(4) NOT NULL,
        source_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_hub_info_rule_source (protocol,source_key),
        INDEX idx_hub_info_rules_order (enabled,sort_order,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hub_info_sources (
        hub_id BIGINT UNSIGNED NOT NULL,
        protocol VARCHAR(4) NOT NULL,
        source_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        value VARCHAR(500) NOT NULL,
        observed_at DATETIME NOT NULL,
        PRIMARY KEY (hub_id,source_key),
        INDEX idx_hub_info_sources_key (protocol,source_key,observed_at),
        CONSTRAINT fk_hub_info_sources_hub FOREIGN KEY (hub_id)
            REFERENCES hubs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

function save_hub_info_sources(PDO $pdo, int $hubId, string $protocol, array $sourceData): void
{
    $protocol = strtoupper($protocol);
    if (!in_array($protocol, ['NMDC', 'NMDCS', 'ADC', 'ADCS', 'DCHUB'], true)) {
        throw new InvalidArgumentException('Nieobsługiwany protokół danych dodatkowych huba.');
    }
    $sourceProtocol = in_array($protocol, ['ADC', 'ADCS'], true) ? 'ADC' : 'NMDC';
    $pdo->prepare('DELETE FROM hub_info_sources WHERE hub_id=?')->execute([$hubId]);
    $save = $pdo->prepare('INSERT INTO hub_info_sources (hub_id,protocol,source_key,value,observed_at)
        VALUES (?,?,?,?,UTC_TIMESTAMP())');
    foreach ($sourceData as $sourceKey => $sourceValue) {
        if (!is_string($sourceKey) || !is_string($sourceValue)) {
            throw new InvalidArgumentException('Nieprawidłowy format odczytanych danych huba.');
        }
        $validSourceKey = ($sourceProtocol === 'NMDC'
                && preg_match('/^hubinfo\.(?:[0-9]|[12][0-9]|3[01])$/', $sourceKey))
            || ($sourceProtocol === 'ADC' && preg_match('/^iinf\.[A-Z]{2}$/', $sourceKey));
        if (!$validSourceKey) {
            throw new InvalidArgumentException('Nieprawidłowy klucz źródłowy informacji huba.');
        }
        $value = trim($sourceValue);
        $valueLength = utf8_length($value);
        if ($value === '' || strlen($value) > 2000 || $valueLength === null || $valueLength > 500
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            continue;
        }
        $save->execute([$hubId, $sourceProtocol, $sourceKey, $value]);
    }
}

function save_observed_hub_users(PDO $pdo, array $hub, string $status, ?array $observed, ?int $onlineUsers): void
{
    $endpoint = observed_hub_endpoint_key($hub);
    if ($status !== 'online') {
        $pdo->prepare('DELETE FROM observed_hub_snapshots WHERE endpoint_key=?')->execute([$endpoint]);
        $pdo->prepare('DELETE FROM observed_hub_users WHERE endpoint_key=?')->execute([$endpoint]);
        return;
    }
    if ($observed === null) {
        return;
    }
    if (count($observed) > 50000) {
        $observed = array_slice($observed, 0, 50000, true);
    }

    $previous = $pdo->prepare('SELECT nick,first_seen FROM observed_hub_users WHERE endpoint_key=?');
    $previous->execute([$endpoint]);
    $firstSeen = $previous->fetchAll(PDO::FETCH_KEY_PAIR);
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO observed_hub_snapshots (endpoint_key,observed_at,observed_count,online_users)
        VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=VALUES(observed_at),
        observed_count=VALUES(observed_count),online_users=VALUES(online_users)')
        ->execute([$endpoint, $now, count($observed), $onlineUsers]);
    $pdo->prepare('DELETE FROM observed_hub_users WHERE endpoint_key=?')->execute([$endpoint]);
    $placeholders = [];
    $params = [];
    foreach ($observed as $nick => $details) {
        $share = $details;
        $clientName = null;
        $clientVersion = null;
        $isOperator = null;
        if (is_array($details)) {
            $share = $details['share_bytes'] ?? null;
            $isOperator = is_bool($details['is_operator'] ?? null)
                ? ($details['is_operator'] ? 1 : 0) : null;
            if (is_string($details['client_name'] ?? null)) {
                $identity = dc_client_identity(
                    $details['client_name'],
                    is_string($details['client_version'] ?? null) ? $details['client_version'] : ''
                );
                $clientName = $identity['client'] ?? null;
                $clientVersion = $identity['version'] ?? null;
            }
        }
        if ($share !== null && (!is_int($share) || $share < 0)) {
            throw new InvalidArgumentException('Nieprawidłowa wielkość share użytkownika.');
        }
        $placeholders[] = '(?,?,?,?,?,?,?)';
        array_push($params, $endpoint, $nick, $share, $firstSeen[$nick] ?? $now, $clientName, $clientVersion, $isOperator);
        if (count($placeholders) === 250) {
            $pdo->prepare('INSERT INTO observed_hub_users (endpoint_key,nick,share_bytes,first_seen,client_name,client_version,is_operator) VALUES '
                . implode(',', $placeholders))->execute($params);
            $placeholders = [];
            $params = [];
        }
    }
    if ($placeholders !== []) {
        $pdo->prepare('INSERT INTO observed_hub_users (endpoint_key,nick,share_bytes,first_seen,client_name,client_version,is_operator) VALUES '
            . implode(',', $placeholders))->execute($params);
    }
    $pdo->exec('DELETE FROM observed_hub_snapshots WHERE observed_at < UTC_TIMESTAMP() - INTERVAL 24 HOUR LIMIT 100');
}

function observed_hub_endpoint_key(array $hub): string
{
    return hash('sha256', strtoupper(trim((string) $hub['protocol'])) . "\0"
        . strtolower(rtrim(trim((string) $hub['host']), '.')) . "\0" . (int) $hub['port']);
}

function observed_hub_known_shares(PDO $pdo, array $hubs): array
{
    $keys = array_values(array_unique(array_map('observed_hub_endpoint_key', $hubs)));
    if ($keys === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $pdo->prepare("SELECT s.endpoint_key,s.observed_at,s.observed_count,
            COUNT(u.share_bytes) AS known_count,SUM(u.share_bytes) AS known_bytes
        FROM observed_hub_snapshots s
        LEFT JOIN observed_hub_users u ON u.endpoint_key=s.endpoint_key
        WHERE s.endpoint_key IN ($placeholders) AND s.observed_at>=?
        GROUP BY s.endpoint_key,s.observed_at,s.observed_count");
    $stmt->execute(array_merge($keys, [gmdate('Y-m-d H:i:s', time() - 86400)]));
    $summaries = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ((int) $row['known_count'] > 0) {
            $summaries[$row['endpoint_key']] = $row;
        }
    }
    return $summaries;
}

function observed_hub_known_share_text(array $summary): string
{
    $bytes = filter_var((string) $summary['known_bytes'], FILTER_VALIDATE_INT);
    return $bytes === false ? 'ponad ' . pretty_bytes(PHP_INT_MAX) : pretty_bytes($bytes);
}

function save_observed_hub_ip_stats(PDO $pdo, array $hub, string $status, ?array $observedIps): void
{
    $endpoint = observed_hub_endpoint_key($hub);
    $pdo->exec('DELETE FROM observed_hub_ip_history
        WHERE last_seen < UTC_TIMESTAMP() - INTERVAL 360 DAY');
    if ($status !== 'online') {
        $pdo->prepare('DELETE FROM observed_hub_snapshots WHERE endpoint_key=?')->execute([$endpoint]);
        $pdo->prepare('DELETE FROM observed_hub_ip_snapshot WHERE endpoint_key=?')->execute([$endpoint]);
        return;
    }
    if ($observedIps === null) {
        $pdo->prepare('DELETE FROM observed_hub_ip_snapshot WHERE endpoint_key=?')->execute([$endpoint]);
        $pdo->prepare('UPDATE observed_hub_snapshots SET ip_stats_available=0 WHERE endpoint_key=?')
            ->execute([$endpoint]);
        return;
    }
    if (count($observedIps) > 50000) {
        $observedIps = array_slice($observedIps, 0, 50000);
    }

    $counts = [];
    foreach ($observedIps as $ip) {
        if (!is_string($ip)) {
            throw new InvalidArgumentException('Nieprawidłowy adres IP przekazany przez pinger.');
        }
        $normalizedIp = normalize_ip_address($ip);
        if ($normalizedIp === null) {
            throw new InvalidArgumentException('Nieprawidłowy adres IP przekazany przez pinger.');
        }
        if (filter_var($normalizedIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            continue;
        }
        $ipHash = hash_hmac('sha256', "hub-user-ip-v1\0" . $endpoint . "\0" . $normalizedIp, app_secret());
        $counts[$ipHash] = min(50000, ($counts[$ipHash] ?? 0) + 1);
    }

    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO observed_hub_snapshots
        (endpoint_key,observed_at,observed_count,online_users,ip_stats_available)
        VALUES (?,?,0,NULL,1)
        ON DUPLICATE KEY UPDATE observed_at=VALUES(observed_at),ip_stats_available=1')
        ->execute([$endpoint, $now]);
    $pdo->prepare('DELETE FROM observed_hub_ip_snapshot WHERE endpoint_key=?')->execute([$endpoint]);
    $snapshotInsert = $pdo->prepare('INSERT INTO observed_hub_ip_snapshot
        (endpoint_key,ip_hash,user_count) VALUES (?,?,?)');
    $historyInsert = $pdo->prepare('INSERT INTO observed_hub_ip_history
        (endpoint_key,ip_hash,last_seen) VALUES (?,?,?)
        ON DUPLICATE KEY UPDATE last_seen=VALUES(last_seen)');
    foreach ($counts as $ipHash => $userCount) {
        $snapshotInsert->execute([$endpoint, $ipHash, $userCount]);
        $historyInsert->execute([$endpoint, $ipHash, $now]);
    }
}

function delete_orphaned_observed_hub_ip_history(PDO $pdo, array $endpointKeys): void
{
    $endpointKeys = array_values(array_unique(array_filter($endpointKeys, 'is_string')));
    if ($endpointKeys === []) {
        return;
    }

    $remainingEndpoints = $pdo->query(
        'SELECT protocol,host,port FROM hubs
         UNION SELECT e.protocol,e.host,e.port FROM hub_endpoints e
             JOIN hubs h ON h.id=e.hub_id
         UNION SELECT protocol,host,port FROM global_hubs'
    )->fetchAll();
    $remaining = [];
    foreach ($remainingEndpoints as $hub) {
        $remaining[observed_hub_endpoint_key($hub)] = true;
    }
    $delete = $pdo->prepare('DELETE FROM observed_hub_ip_history WHERE endpoint_key=?');
    foreach ($endpointKeys as $endpointKey) {
        if (!isset($remaining[$endpointKey])) {
            $delete->execute([$endpointKey]);
        }
    }
}

function dc_client_identity(string $clientName, ?string $clientVersion = null): ?array
{
    $clientName = trim(preg_replace('/[\x00-\x1F\x7F<>]/u', '', $clientName) ?? '');
    $clientName = preg_replace('/\s+/u', ' ', $clientName) ?? '';
    $clientVersion = trim(preg_replace('/[\x00-\x1F\x7F<>]/u', '', (string) $clientVersion) ?? '');
    if ($clientName === '' || strlen($clientName) > 80 || utf8_length($clientName) === null
        || strlen($clientVersion) > 40 || utf8_length($clientVersion) === null) {
        return null;
    }

    $aliases = [
        '++' => 'DC++',
        'dc++' => 'DC++',
        'strongdc++' => 'StrongDC++',
        'apexdc++' => 'ApexDC++',
        'airdc++' => 'AirDC++',
        'airdc++w' => 'AirDC++',
        'flylinkdc++' => 'FlylinkDC++',
        'eiskaltdc++' => 'EiskaltDC++',
        'linuxdc++' => 'LinuxDC++',
        'bcdc++' => 'BCDC++',
        'rsx++' => 'RSX++',
        'strgdc++' => 'StrongDC++',
        'revconnect' => 'RevConnect',
        'valknut' => 'Valknut',
    ];
    $canonicalName = $aliases[strtolower($clientName)] ?? $clientName;
    return ['client' => $canonicalName, 'version' => $clientVersion];
}

function dc_client_tag_identity(string $description): ?array
{
    if (preg_match('/<([^<>]{1,256})>/', $description, $matches) !== 1
        || preg_match('/(?:^|[\s,])V:([^,\s]+)/i', $matches[1], $versionMatch) !== 1) {
        return null;
    }
    $tag = trim($matches[1]);
    $parts = preg_split('/[\s,]+/', $tag, 2);
    if (!is_array($parts) || !isset($parts[0])) {
        return null;
    }
    return dc_client_identity($parts[0], $versionMatch[1]);
}

function dc_client_monogram(string $clientName): string
{
    $monograms = [
        'DC++' => 'DC++',
        'StrongDC++' => 'S++',
        'ApexDC++' => 'A++',
        'AirDC++' => 'Air',
        'FlylinkDC++' => 'Fly',
        'EiskaltDC++' => 'E++',
        'LinuxDC++' => 'L++',
        'BCDC++' => 'B++',
        'RSX++' => 'RSX',
        'RevConnect' => 'Rev',
        'Valknut' => 'Val',
    ];
    if (isset($monograms[$clientName])) {
        return $monograms[$clientName];
    }
    $initials = preg_replace('/[^\p{L}\p{N}]+/u', '', $clientName) ?? '';
    preg_match('/^.{1,3}/u', $initials, $match);
    return strtoupper($match[0] ?? '') ?: 'DC';
}

function dc_client_icon_markup(string $clientName, int $size = 34): string
{
    $iconFiles = [
        'dc++' => 'dcplusplus.png',
        'strongdc++' => 'strongdc.gif',
        'strgdc++' => 'strongdc.gif',
        'strongdc++ (projekt historyczny)' => 'strongdc.gif',
        'apexdc++' => 'apexdc.gif',
        'apexdc++ (wersja archiwalna)' => 'apexdc.gif',
        'airdc++' => 'airdc.png',
        'airdc++w' => 'airdc.png',
        'flylinkdc++' => 'flylinkdc.gif',
        'flylinkdc++ (repozytorium społeczności)' => 'flylinkdc.gif',
        'eiskaltdc++' => 'eiskaltdcpp.gif',
        'jucy' => 'jucy.gif',
        'mcdc++' => 'mcdcpp.gif',
        'mcdcpp' => 'mcdcpp.gif',
        'ldc++' => 'ldcpp.gif',
        "opera's dc++ (odc)" => 'odc.gif',
        'shareaza' => 'shareaza.gif',
        'czdc' => 'czdc.gif',
    ];
    $colors = [
        'dc++' => '#2563eb',
        'strongdc++' => '#7c3aed',
        'apexdc++' => '#0891b2',
        'airdc++' => '#e11d48',
        'flylinkdc++' => '#059669',
        'eiskaltdc++' => '#4f46e5',
        'shareaza' => '#d97706',
        'czdc' => '#0f766e',
    ];
    $canonicalName = dc_client_identity($clientName)['client'] ?? trim($clientName);
    $color = $colors[strtolower($canonicalName)] ?? '#355070';
    $monogram = e(dc_client_monogram($canonicalName));
    $size = $size === 48 ? 48 : 34;
    $iconFile = $iconFiles[strtolower(trim($clientName))]
        ?? $iconFiles[strtolower($canonicalName)]
        ?? null;
    if ($iconFile !== null) {
        $iconClass = $size === 48 ? 'dc-client-icon' : 'software-icon dc-client-icon';
        return '<img class="' . $iconClass . '" src="assets/dc-client-icons/' . e($iconFile)
            . '" width="' . $size . '" height="' . $size . '" style="width:' . $size . 'px;height:' . $size
            . 'px;object-fit:contain" alt="" aria-hidden="true">';
    }
    return '<svg class="dc-client-icon" viewBox="0 0 48 48" width="' . $size . '" height="' . $size . '" style="width:' . $size . 'px;height:' . $size . 'px" aria-hidden="true" focusable="false">'
        . '<rect width="48" height="48" rx="10" fill="' . e($color) . '"/>'
        . '<path d="M0 34 34 0h14v14L14 48H0z" fill="#fff" opacity=".12"/>'
        . '<text x="24" y="29" text-anchor="middle" fill="#fff" font-family="Arial,sans-serif" font-size="12" font-weight="700">'
        . $monogram . '</text></svg>';
}

function upgrade_softpedia_dc_client_catalog(PDO $pdo): void
{
    $marker = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='catalog_softpedia_dc_clients_v1'")->fetchColumn();
    if ($marker !== false) {
        return;
    }

    $items = [
        ['McDC++', 'https://www.softpedia.com/get/Internet/File-Sharing/McDCplusplus.shtml', 'Klient Direct Connect. Softpedia podaje wersję 0.38 z 2011 r.; wydanie archiwalne, sprawdź pliki przed instalacją.', 'Windows, archiwalny'],
        ['LDC++', 'https://www.softpedia.com/get/Internet/File-Sharing/LDC-plus-plus.shtml', 'Klient Direct Connect. Softpedia podaje wersję 1.00 2a z 2014 r.; wydanie archiwalne, sprawdź pliki przed instalacją.', 'Windows, archiwalny'],
        ["Opera's DC++ (oDC)", 'https://www.softpedia.com/get/Internet/File-Sharing/Operas-DC-oDC.shtml', 'Klient Direct Connect znany jako oDC. Softpedia podaje wersję 5.31 z 2014 r.; wydanie archiwalne, sprawdź pliki przed instalacją.', 'Windows, archiwalny'],
    ];
    $find = $pdo->prepare("SELECT id FROM downloads WHERE category='client' AND name=? LIMIT 1");
    $insert = $pdo->prepare("INSERT INTO downloads (category,name,website,description,platform) VALUES ('client',?,?,?,?)");
    foreach ($items as [$name, $website, $description, $platform]) {
        $find->execute([$name]);
        if ($find->fetchColumn() === false) {
            $insert->execute([$name, $website, $description, $platform]);
        }
    }
    $pdo->exec("INSERT IGNORE INTO app_settings (setting_key,setting_value) VALUES ('catalog_softpedia_dc_clients_v1','1')");
}

function dc_client_download_url(string $clientName): ?string
{
    $downloadPages = [
        'dc++' => 'https://sourceforge.net/projects/dcplusplus/files/',
        'strongdc++' => 'https://sourceforge.net/projects/strongdc/files/StrongDC%2B%2B/',
        'strgdc++' => 'https://sourceforge.net/projects/strongdc/files/StrongDC%2B%2B/',
        'apexdc++' => 'https://sourceforge.net/projects/apexdc/files/',
        'airdc++' => 'https://github.com/airdcpp/airdcpp-windows/releases',
        'airdc++w' => 'https://github.com/airdcpp/airdcpp-windows/releases',
        'eiskaltdc++' => 'https://github.com/eiskaltdcpp/eiskaltdcpp/releases',
        'flylinkdc++' => 'https://sourceforge.net/projects/flyllnkdc/files/',
        'shareaza' => 'https://sourceforge.net/projects/shareaza/',
        'czdc' => 'https://www.softpedia.com/get/Internet/File-Sharing/CZDC.shtml',
    ];
    return $downloadPages[strtolower(trim($clientName))]
        ?? 'https://www.softpedia.com/dyn-search.php?search_term=dc%2B%2B';
}

function save_observed_hub_client_stats(PDO $pdo, array $hub, string $status, ?array $clientStats): void
{
    $endpoint = hash('sha256', strtoupper(trim((string) $hub['protocol'])) . "\0"
        . strtolower(rtrim(trim((string) $hub['host']), '.')) . "\0" . (int) $hub['port']);
    if ($status !== 'online') {
        $pdo->prepare('DELETE FROM observed_hub_client_stats WHERE endpoint_key=?')->execute([$endpoint]);
        return;
    }
    if ($clientStats === null) {
        return;
    }
    $aggregated = [];
    foreach ($clientStats as $entry) {
        if (!is_array($entry) || !is_string($entry['client'] ?? null)
            || !is_string($entry['version'] ?? null) || !is_int($entry['count'] ?? null)
            || $entry['count'] < 1 || $entry['count'] > 50000) {
            throw new InvalidArgumentException('Nieprawidłowy format statystyk klientów DC.');
        }
        $identity = dc_client_identity($entry['client'], $entry['version']);
        if ($identity === null) {
            continue;
        }
        $key = $identity['client'] . "\0" . $identity['version'];
        $aggregated[$key] ??= ['client' => $identity['client'], 'version' => $identity['version'], 'count' => 0];
        $aggregated[$key]['count'] = min(50000, $aggregated[$key]['count'] + $entry['count']);
    }
    $pdo->prepare('DELETE FROM observed_hub_client_stats WHERE endpoint_key=?')->execute([$endpoint]);
    $insert = $pdo->prepare('INSERT INTO observed_hub_client_stats
        (endpoint_key,client_name,client_version,user_count) VALUES (?,?,?,?)');
    foreach ($aggregated as $entry) {
        $insert->execute([$endpoint, $entry['client'], $entry['version'], $entry['count']]);
    }
}

function pinger_measurement_values(
    string $status,
    ?int $onlineUsers,
    ?int $sharedBytes,
    ?int $operatorsOnline
): array {
    if ($status !== 'online') {
        return ['online_users' => null, 'shared_bytes' => null, 'operators_online' => null];
    }

    return [
        'online_users' => $onlineUsers,
        'shared_bytes' => $sharedBytes,
        'operators_online' => $operatorsOnline,
    ];
}

function prune_hub_metric_history(PDO $pdo): void
{
    do {
        $updated = $pdo->exec("UPDATE ping_history SET online_users=NULL,shared_bytes=NULL
            WHERE checked_at<UTC_TIMESTAMP()-INTERVAL 7 DAY
                AND (online_users IS NOT NULL OR shared_bytes IS NOT NULL)
            LIMIT 10000");
        if ($updated === false) {
            throw new RuntimeException('Nie udało się usunąć starszych danych użytkowników i share z historii pingera.');
        }
    } while ($updated === 10000);
}

function upgrade_demo(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS demo_management (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        token_hash CHAR(64) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS demo_invites (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        code_hash CHAR(64) NOT NULL UNIQUE,
        code_encrypted TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        license_expires_at DATETIME NULL,
        used_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM demo_invites LIKE 'code_encrypted'")->fetch()) {
        $pdo->exec('ALTER TABLE demo_invites ADD COLUMN code_encrypted TEXT NULL');
    }
    if (!$pdo->query("SHOW COLUMNS FROM demo_invites LIKE 'license_expires_at'")->fetch()) {
        $pdo->exec('ALTER TABLE demo_invites ADD COLUMN license_expires_at DATETIME NULL');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS demo_installations (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        display_name VARCHAR(100) NOT NULL,
        demo_type VARCHAR(20) NOT NULL DEFAULT 'hub',
        token_hash CHAR(64) NOT NULL UNIQUE,
        license_key CHAR(32) NULL UNIQUE,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_seen_at DATETIME NULL,
        last_ip VARCHAR(45) NULL,
        revoked_at DATETIME NULL,
        license_expires_at DATETIME NULL,
        network_ports_json TEXT NULL,
        winverlihub_instances_json MEDIUMTEXT NULL,
        hub_running TINYINT(1) NOT NULL DEFAULT 0,
        dc_client_running TINYINT(1) NOT NULL DEFAULT 0,
        INDEX idx_demo_installations_activity (revoked_at,last_seen_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM demo_installations LIKE 'demo_type'")->fetch()) {
        $pdo->exec("ALTER TABLE demo_installations ADD COLUMN demo_type VARCHAR(20) NOT NULL DEFAULT 'hub'");
    }
    if (!$pdo->query("SHOW COLUMNS FROM demo_installations LIKE 'license_expires_at'")->fetch()) {
        $pdo->exec('ALTER TABLE demo_installations ADD COLUMN license_expires_at DATETIME NULL');
    }
    if (!$pdo->query("SHOW COLUMNS FROM demo_installations LIKE 'license_key'")->fetch()) {
        $pdo->exec('ALTER TABLE demo_installations ADD COLUMN license_key CHAR(32) NULL UNIQUE');
    }
    if (!$pdo->query("SHOW COLUMNS FROM demo_installations LIKE 'network_ports_json'")->fetch()) {
        $pdo->exec('ALTER TABLE demo_installations ADD COLUMN network_ports_json TEXT NULL');
    }
    if (!$pdo->query("SHOW COLUMNS FROM demo_installations LIKE 'winverlihub_instances_json'")->fetch()) {
        $pdo->exec('ALTER TABLE demo_installations ADD COLUMN winverlihub_instances_json MEDIUMTEXT NULL');
    }
    if (!$pdo->query("SHOW COLUMNS FROM demo_installations LIKE 'hub_running'")->fetch()) {
        $pdo->exec('ALTER TABLE demo_installations ADD COLUMN hub_running TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!$pdo->query("SHOW COLUMNS FROM demo_installations LIKE 'dc_client_running'")->fetch()) {
        $pdo->exec('ALTER TABLE demo_installations ADD COLUMN dc_client_running TINYINT(1) NOT NULL DEFAULT 0');
    }
    $checked = true;
}

function install_application_error_handlers(): void
{
    static $installed = false;
    if ($installed) {
        return;
    }
    $installed = true;
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if ((error_reporting() & $severity) === 0) {
            return false;
        }
        $pdo = $GLOBALS['hublist_pdo'] ?? null;
        if ($pdo instanceof PDO) {
            try {
                log_application_event($pdo, 'warning', 'php_runtime', $message, null, $file, $line);
            } catch (Throwable $exception) {
                error_log('Hublist could not save a PHP warning: ' . $exception->getMessage());
            }
        }
        return false;
    }, E_ERROR | E_WARNING | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_USER_WARNING | E_RECOVERABLE_ERROR);
    register_shutdown_function(static function (): void {
        $lastError = error_get_last();
        if (!is_array($lastError)
            || !in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
            return;
        }
        $pdo = $GLOBALS['hublist_pdo'] ?? null;
        if ($pdo instanceof PDO) {
            try {
                log_application_event(
                    $pdo,
                    'error',
                    'php_fatal',
                    (string) $lastError['message'],
                    null,
                    (string) $lastError['file'],
                    (int) $lastError['line']
                );
                return;
            } catch (Throwable $exception) {
                error_log('Hublist could not save a fatal PHP error: ' . $exception->getMessage());
            }
        }
        error_log('Hublist PHP fatal error: ' . (string) $lastError['message']);
    });
}

function public_sync_error_code(?string $message): string
{
    $message = strtolower((string) $message);
    if (str_contains($message, 'włączonego rozszerzenia php curl')) {
        return 'curl_missing';
    }
    if (str_contains($message, 'włączonego rozszerzenia php dom')) {
        return 'dom_missing';
    }
    if (str_contains($message, 'bzip2') || str_contains($message, 'bz2')) {
        return 'bzip2_error';
    }
    if (preg_match('/\bhttp\s+(\d{3})\b/', $message, $match)) {
        return 'http_' . $match[1];
    }
    if (str_contains($message, 'dns') || str_contains($message, 'rozwiązać')) {
        return 'dns_error';
    }
    if (str_contains($message, 'xml')) {
        return 'invalid_xml';
    }
    if (str_contains($message, 'poprawnych wpisów') || str_contains($message, 'pust')) {
        return 'empty_feed';
    }
    if (str_contains($message, 'timeout') || str_contains($message, 'timed out')) {
        return 'timeout';
    }
    if (str_contains($message, 'connection') || str_contains($message, 'połączen')) {
        return 'connection_error';
    }
    return 'source_error';
}

function upgrade_site_content(PDO $pdo): void
{
    static $checked = false;
    if ($checked || !$pdo->query("SHOW TABLES LIKE 'app_settings'")->fetchColumn()) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS article_categories (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        slug VARCHAR(90) NOT NULL UNIQUE,
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS site_articles (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        category_id BIGINT UNSIGNED NULL,
        title VARCHAR(180) NOT NULL,
        slug VARCHAR(190) NOT NULL UNIQUE,
        summary VARCHAR(500) NULL,
        body MEDIUMTEXT NOT NULL,
        status ENUM('draft','published') NOT NULL DEFAULT 'draft',
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_site_articles_listing (status,category_id,sort_order,updated_at),
        CONSTRAINT fk_site_articles_category FOREIGN KEY (category_id)
            REFERENCES article_categories(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS site_pages (
        page_key VARCHAR(40) NOT NULL PRIMARY KEY,
        title VARCHAR(180) NOT NULL,
        summary VARCHAR(500) NOT NULL,
        body_html MEDIUMTEXT NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO article_categories (name,slug,sort_order)
        VALUES ('Ogólne','ogolne',0) ON DUPLICATE KEY UPDATE name=VALUES(name)");

    $sitePages = site_page_defaults();
    foreach ($sitePages as $pageKey => $page) {
        $stmt = $pdo->prepare('INSERT IGNORE INTO site_pages (page_key,title,summary,body_html) VALUES (?,?,?,?)');
        $stmt->execute([$pageKey, $page['title'], $page['summary'], $page['body_html']]);
        if ($page['fallback_html'] !== $page['body_html']) {
            $replaceFallback = $pdo->prepare('UPDATE site_pages SET title=?,summary=?,body_html=?
                WHERE page_key=? AND body_html=?');
            $replaceFallback->execute([
                $page['title'],
                $page['summary'],
                $page['body_html'],
                $pageKey,
                $page['fallback_html'] ?? '',
            ]);
        }
    }
    $getPrivacyPageVersion = $pdo->prepare(
        'SELECT setting_value FROM app_settings WHERE setting_key=?'
    );
    $getPrivacyPageVersion->execute(['site_privacy_page_version']);
    if ($getPrivacyPageVersion->fetchColumn() !== '2'
        && is_file(__DIR__ . '/content-pages/privacy.html')) {
        $privacyPage = $sitePages['privacy'];
        $updatePrivacyPage = $pdo->prepare(
            'UPDATE site_pages SET title=?,summary=?,body_html=? WHERE page_key=?'
        );
        $updatePrivacyPage->execute([
            $privacyPage['title'],
            $privacyPage['summary'],
            $privacyPage['body_html'],
            'privacy',
        ]);
        $markPrivacyPageVersion = $pdo->prepare(
            'INSERT INTO app_settings (setting_key,setting_value) VALUES (?,?)
             ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)'
        );
        $markPrivacyPageVersion->execute(['site_privacy_page_version', '2']);
    }
    $previousAboutBody = <<<'HTML'
<section class="hero">
        <h1>O serwisie Hublist.pl</h1>
        <p>Polska hublista Direct Connect — niezależny katalog publicznych hubów i źródło listy hubów w formacie XML dla klientów DC.</p>
    </section>
    <section class="panel">
        <h2>Co to jest hublista?</h2>
        <p>Hublista to katalog adresów serwerów hubów Direct Connect. Klient DC może pobrać XML tej strony i wyświetlić wpisy w swojej zakładce listy hubów. Lista pokazuje wyłącznie wpisy zatwierdzone przez administratora.</p>
        <p>Hublista nie jest sama w sobie siecią P2P, klientem ani serwerem huba. Nie przechowuje plików użytkowników i nie pośredniczy w ich pobieraniu.</p>
    </section>
    <section class="panel">
        <h2>Po co powstał serwis?</h2>
        <p>Celem jest zebranie w jednym miejscu informacji o hubach Direct Connect, umożliwienie ich zgłaszania i ręcznej weryfikacji, obserwowanie dostępności oraz udostępnienie ustandaryzowanego feedu XML. Dodatkowy katalog wskazuje klientów, oprogramowanie serwerowe, skrypty i narzędzia.</p>
        <p>Pinger sprawdza zatwierdzone huby jako widoczny użytkownik. Wyniki i statystyki zależą od odpowiedzi danego serwera. Informacja o dostępności huba nie gwarantuje, że spełni on konkretne wymagania użytkownika.</p>
    </section>
    <section class="panel">
        <h2>Dodawanie i używanie listy</h2>
        <ol>
            <li>Wybierz klienta DC w <a href="download.php?category=client">Pobieralni</a> i zainstaluj go ze strony projektu.</li>
            <li>Otwórz ustawienia list hubów w kliencie i dodaj adres listy hubów w formacie XML: <a href="hublist.xml">hublist.xml</a>. Wiele klientów potrafi również pobierać skompresowaną listę hubów: <a href="hublist.xml.bz2">hublist.xml.bz2</a>.</li>
            <li>Wybierz hub i połącz się jego adresem. Przestrzegaj zasad danego huba.</li>
        </ol>
        <p>Administratorzy hubów mogą zgłosić wpis przez <a href="add_hub.php">osobną stronę zgłoszenia huba</a>. Zgłoszenie będzie widoczne publicznie dopiero po moderacji.</p>
    </section>
HTML;
    $about = $sitePages['about'];
    $previousAboutHtml = sanitize_site_html($previousAboutBody);
    $upgradeAbout = $pdo->prepare('UPDATE site_pages SET title=?,summary=?,body_html=?
        WHERE page_key=? AND body_html=?');
    $upgradeAbout->execute([
        $about['title'],
        $about['summary'],
        $about['body_html'],
        'about',
        $previousAboutHtml,
    ]);

    $categoryIds = [];
    foreach ([
        'FAQ' => ['faq', 10],
        'Pierwsze kroki' => ['pierwsze-kroki', 20],
        'Demo i licencje' => ['demo-i-licencje', 30],
        'Moduły programu' => ['moduly-programu', 40],
        'Direct Connect' => ['direct-connect', 50],
        'Błędy' => ['bledy', 60],
    ] as $categoryName => [$categorySlug, $categoryOrder]) {
        $categoryStmt = $pdo->prepare('INSERT INTO article_categories (name,slug,sort_order)
            VALUES (?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name)');
        $categoryStmt->execute([$categoryName, $categorySlug, $categoryOrder]);
        $findCategory = $pdo->prepare('SELECT id FROM article_categories WHERE slug=?');
        $findCategory->execute([$categorySlug]);
        $categoryIds[$categoryName] = (int) $findCategory->fetchColumn();
    }

    require_once __DIR__ . '/panel_guides.php';
    $guideCategoryIds = [
        'Pierwsze kroki' => $categoryIds['Pierwsze kroki'],
        'Demo i licencje' => $categoryIds['Demo i licencje'],
        'Moduły programu' => $categoryIds['Moduły programu'],
        'Błędy' => $categoryIds['Błędy'],
    ];
    $guides = panel_guides();
    $seedArticle = $pdo->prepare("INSERT IGNORE INTO site_articles
        (category_id,title,slug,summary,body,status,sort_order) VALUES (?,?,?,?,?,'published',?)");
    foreach ($guides as $guideSlug => $guide) {
        $categoryId = $guideCategoryIds[$guide['group']] ?? $categoryIds['Ogólne'];
        $seedArticle->execute([
            $categoryId,
            $guide['title'],
            $guideSlug,
            $guide['summary'],
            $guide['body'],
            100,
        ]);
    }

    $errorsGuide = $guides['panel-program-bledy'];
    $getErrorsArticleVersion = $pdo->prepare(
        'SELECT setting_value FROM app_settings WHERE setting_key=?'
    );
    $getErrorsArticleVersion->execute(['site_errors_article_version']);
    $errorsArticleVersion = $getErrorsArticleVersion->fetchColumn();
    if ($errorsArticleVersion !== '5') {
        $updateErrorsArticle = $pdo->prepare('UPDATE site_articles
            SET category_id=?,title=?,summary=?,body=?,status=?
            WHERE slug=?');
        $updateErrorsArticle->execute([
            $categoryIds['Błędy'],
            $errorsGuide['title'],
            $errorsGuide['summary'],
            $errorsGuide['body'],
            'published',
            'panel-program-bledy',
        ]);
        $markErrorsArticleVersion = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value)
            VALUES (?,?)
            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        $markErrorsArticleVersion->execute(['site_errors_article_version', '5']);
    }

    $getNewsBotDocsVersion = $pdo->prepare(
        'SELECT setting_value FROM app_settings WHERE setting_key=?'
    );
    $getNewsBotDocsVersion->execute(['site_news_bot_docs_version']);
    if ($getNewsBotDocsVersion->fetchColumn() !== '1') {
        $updateNewsBotArticle = $pdo->prepare('UPDATE site_articles
            SET category_id=?,title=?,summary=?,body=?,status=?
            WHERE slug=?');
        foreach (['panel-dchub', 'panel-program-historia', 'panel-bledy-dchub'] as $slug) {
            if (!isset($guides[$slug])) {
                continue;
            }
            $guide = $guides[$slug];
            $categoryId = $guideCategoryIds[$guide['group']] ?? $categoryIds['Ogólne'];
            $updateNewsBotArticle->execute([
                $categoryId,
                $guide['title'],
                $guide['summary'],
                $guide['body'],
                'published',
                $slug,
            ]);
        }
        $markNewsBotDocsVersion = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value)
            VALUES (?,?)
            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        $markNewsBotDocsVersion->execute(['site_news_bot_docs_version', '1']);
    }

    $getDcHubListDocsVersion = $pdo->prepare(
        'SELECT setting_value FROM app_settings WHERE setting_key=?'
    );
    $getDcHubListDocsVersion->execute(['site_dchublist_docs_version']);
    if ($getDcHubListDocsVersion->fetchColumn() !== '6') {
        $updateDcHubListArticle = $pdo->prepare('UPDATE site_articles
            SET category_id=?,title=?,summary=?,body=?,status=?
            WHERE slug=?');
        foreach ([
            'panel-pinger',
            'panel-dchub',
            'panel-komendy-huba',
            'panel-program-historia',
            'panel-program-technologie',
            'panel-program-status',
            'panel-bledy-dchub',
            'panel-demo',
            'panel-kontrola-demo',
        ] as $slug) {
            if (!isset($guides[$slug])) {
                continue;
            }
            $guide = $guides[$slug];
            $categoryId = $guideCategoryIds[$guide['group']] ?? $categoryIds['Ogólne'];
            $updateDcHubListArticle->execute([
                $categoryId,
                $guide['title'],
                $guide['summary'],
                $guide['body'],
                'published',
                $slug,
            ]);
        }
        $markDcHubListDocsVersion = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value)
            VALUES (?,?)
            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        $markDcHubListDocsVersion->execute(['site_dchublist_docs_version', '6']);
    }

    $getWinVerliDocsVersion = $pdo->prepare(
        'SELECT setting_value FROM app_settings WHERE setting_key=?'
    );
    $getWinVerliDocsVersion->execute(['site_winverli_history_docs_version']);
    if ($getWinVerliDocsVersion->fetchColumn() !== '2') {
        $updateWinVerliArticle = $pdo->prepare('UPDATE site_articles
            SET title=?,summary=?,body=?
            WHERE slug=?');
        foreach (['panel-program-historia', 'panel-program-status', 'panel-program-bledy'] as $slug) {
            $guide = $guides[$slug];
            $updateWinVerliArticle->execute([
                $guide['title'],
                $guide['summary'],
                $guide['body'],
                $slug,
            ]);
        }
        $markWinVerliDocsVersion = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value)
            VALUES (?,?)
            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        $markWinVerliDocsVersion->execute(['site_winverli_history_docs_version', '2']);
    }

    foreach (faq_article_defaults() as $faqIndex => $faqArticle) {
        $seedArticle->execute([
            $categoryIds['FAQ'],
            $faqArticle['title'],
            'faq-' . ($faqIndex + 1),
            $faqArticle['summary'],
            $faqArticle['body'],
            $faqIndex + 1,
        ]);
    }

    $directConnectArticles = [
        [
            'title' => 'Czym jest Direct Connect?',
            'slug' => 'czym-jest-direct-connect',
            'summary' => 'Podstawy sieci DC: huby, klienci i bezpośrednia wymiana danych między użytkownikami.',
            'body' => <<<'ARTICLE'
## Sieć oparta na hubach
Direct Connect (DC) to protokół komunikacji używany w sieciach wymiany plików typu peer-to-peer. Użytkownik łączy się z hubem za pomocą programu-klienta. Hub pokazuje, kto jest aktualnie połączony, pomaga odnaleźć udostępnione zasoby i umożliwia rozmowę, ale transfer pliku odbywa się bezpośrednio między klientami.

## Jak wygląda korzystanie z DC?
- Wybierasz hub i łączysz się z nim klientem DC.
- Klient przedstawia udostępnione zasoby, a hub udostępnia listę użytkowników.
- Wyszukujesz zasób; klient odnajduje użytkownika, który go udostępnia.
- Po zestawieniu połączenia dane przesyłane są między klientami, z uwzględnieniem dostępnych slotów i ustawień sieci.

Hub nie jest więc tym samym co serwer przechowujący wszystkie udostępnione pliki. Jego rola polega przede wszystkim na koordynacji i komunikacji uczestników.

## Różne huby, różne społeczności
Każdy hub może mieć własny temat, zasady, moderatorów i wymagania dotyczące użytkowników. Nick używany w DC nie jest globalnym identyfikatorem: jego znaczenie zależy od konkretnego huba. Przed połączeniem sprawdź opis oraz regulamin wybranej społeczności.

## Źródło
Opracowanie własne na podstawie hasła [Direct Connect (protocol) w Wikipedii](https://en.wikipedia.org/wiki/Direct_Connect_(protocol)).
ARTICLE,
        ],
        [
            'title' => 'Jak działa hub i wyszukiwanie w Direct Connect?',
            'slug' => 'jak-dziala-hub-direct-connect',
            'summary' => 'Poznaj rolę huba, wyszukiwania i bezpośrednich połączeń między klientami DC.',
            'body' => <<<'ARTICLE'
## Hub koordynuje, klienci wymieniają dane
Hub jest centralnym punktem spotkania użytkowników danego segmentu sieci DC. Po połączeniu klienta hub przekazuje informacje potrzebne do rozmowy i odnalezienia innych uczestników. Nie oznacza to, że pliki muszą przechodzić przez hub — ich transfer jest realizowany przez połączenie między klientami.

## Od wyszukania do transferu
Klient wysyła zapytanie o zasób, a sieć zwraca pasujące wyniki. Następnie klient próbuje połączyć się z użytkownikiem, który udostępnia wybrany plik. Możliwość pobierania zależy między innymi od dostępności drugiego klienta, ustawień połączenia i wolnych slotów, czyli limitu równoczesnych transferów ustawionego przez użytkownika.

## Tryb aktywny i pasywny
W tradycyjnym modelu DC klienci mogą działać w trybie aktywnym albo pasywnym. Klient aktywny może przyjmować połączenia od innych użytkowników. Klient pasywny sam nie przyjmuje takich połączeń i jego możliwości zależą od tego, czy druga strona może połączyć się aktywnie. Szczegóły wyszukiwania i zgodność zależą od używanego klienta oraz wersji protokołu.

Jeśli połączenia nie działają, sprawdź tryb klienta, zaporę systemową, router i dokumentację danego programu. Samo połączenie z hubem nie gwarantuje, że będą możliwe wszystkie połączenia bezpośrednie.

## Źródło
Opracowanie własne na podstawie hasła [Direct Connect (protocol) w Wikipedii](https://en.wikipedia.org/wiki/Direct_Connect_(protocol)).
ARTICLE,
        ],
        [
            'title' => 'NMDC i ADC — dwa protokoły Direct Connect',
            'slug' => 'nmdc-i-adc',
            'summary' => 'Krótko o klasycznym protokole NMDC i nowszym Advanced Direct Connect (ADC).',
            'body' => <<<'ARTICLE'
## NMDC
NMDC, nazywany też NeoModus Direct Connect, to klasyczny wariant protokołu Direct Connect. Oryginalna implementacja używała komunikatów tekstowych; sposób obsługi kodowania znaków i rozszerzeń może różnić się między klientami oraz hubami.

## ADC
Advanced Direct Connect (ADC) jest nowszym protokołem z rodziny Direct Connect i bywa opisywany jako następca klasycznego DC. Wybór protokołu musi być zgodny po obu stronach połączenia — klient powinien obsługiwać protokół używany przez dany hub.

## Co sprawdzić przed połączeniem?
- Odczytaj adres huba i informację, czy obsługuje NMDC, ADC lub ich warianty szyfrowane.
- Sprawdź zgodność klienta z wybranym protokołem oraz wymaganiami huba.
- Nie zakładaj, że samo oznaczenie DC lub ADC gwarantuje szyfrowanie; sprawdź ustawienia i dokumentację klienta oraz huba.

## Źródło
Opracowanie własne na podstawie hasła [Direct Connect (protocol) w Wikipedii](https://en.wikipedia.org/wiki/Direct_Connect_(protocol)).
ARTICLE,
        ],
    ];
    foreach ($directConnectArticles as $articleIndex => $article) {
        $seedArticle->execute([
            $categoryIds['Direct Connect'],
            $article['title'],
            $article['slug'],
            $article['summary'],
            $article['body'],
            $articleIndex + 1,
        ]);
    }
    $checked = true;
}

function site_page_defaults(?string $contentDirectory = null): array
{
    $contentDirectory ??= __DIR__ . DIRECTORY_SEPARATOR . 'content-pages';
    $missingFiles = [];
    $aboutFallback = <<<'HTML'
<section class="hero"><h1>O serwisie Hublist.pl</h1><p>Hublist.pl to polski katalog Direct Connect rozwijany razem z pingerem, klientem DC i narzędziami Windows. Ta strona opisuje funkcje serwisu, wykorzystane technologie, postęp prac oraz testy wymagające jeszcze weryfikacji.</p></section>
<section class="panel"><h2>Serwis i programy</h2><p>Katalog przyjmuje zgłoszenia hubów i publikuje zatwierdzone wpisy jako XML oraz BZip2. Pinger WWW i sparowana aplikacja Windows mierzą huby w protokołach NMDC, NMDCS, ADC i ADCS. Program Windows zawiera również klienta DC oraz hub oparty na PtokaX. Hublist.pl nie przechowuje plików użytkowników ani nie pośredniczy w transferach peer-to-peer.</p></section>
<section class="panel"><h2>Technologie</h2><p>Serwis korzysta z PHP 8.1+, MySQL/MariaDB i PDO. Aplikacja Windows jest napisana w C# WinForms; wykorzystuje PtokaX, Lua, CPython oraz dodatkowe biblioteki opisane w paczkach projektu. Wymagania i licencje zależą od konkretnego komponentu.</p></section>
<section class="panel"><h2>Postęp i dalsze testy</h2><p>Prace obejmują m.in. obsługę czterech protokołów DC, harmonogram pingera, TLS, interfejs wielohubowego klienta oraz kolejkę transferów. Testy automatyczne i symulowane nie zastępują prób z rzeczywistymi hubami, klientami i połączeniami z Internetu. Pozostają do sprawdzenia transfer P2P z rzeczywistym plikiem, router/NAT, wiele równoczesnych hubów, aktualizacja paczek oraz pełna walidacja PHP na środowisku serwera.</p><p><a href="article.php?slug=panel-program-historia">Historia prac</a> · <a href="article.php?slug=panel-program-technologie">Technologie</a> · <a href="article.php?slug=panel-program-status">Status i dalsze prace</a></p></section>
HTML;
    $pageDefinitions = [
        'about' => [
            'title' => 'O serwisie Hublist.pl',
            'summary' => 'Hublist.pl to polski katalog Direct Connect rozwijany razem z pingerem, klientem DC i narzędziami Panel Direct Connect.',
            'file' => 'about.html',
            'fallback' => $aboutFallback,
        ],
        'privacy' => [
            'title' => 'Informacja o prywatności',
            'summary' => 'Informacje o danych przetwarzanych przez Hublist.pl i sposobach kontaktu z administratorem.',
            'file' => 'privacy.html',
            'fallback' => '<section class="hero"><h1>Informacja o prywatności</h1><p>Informacje o danych przetwarzanych przez Hublist.pl i sposobach kontaktu z administratorem.</p></section><section class="panel"><h2>Kontakt</h2><p>W sprawach prywatności i danych skontaktuj się z administratorem: <a href="mailto:info@hublist.pl">info@hublist.pl</a>.</p><p>Szczegółowa treść informacji o prywatności będzie dostępna po przywróceniu plików treści serwisu.</p></section>',
        ],
        'rules' => [
            'title' => 'Regulamin serwisu Hublist.pl',
            'summary' => 'Zasady korzystania z katalogu, zgłoszeń i publikowanych odnośników.',
            'file' => 'rules.html',
            'fallback' => '<section class="hero"><h1>Regulamin serwisu Hublist.pl</h1><p>Zasady korzystania z katalogu, zgłoszeń i publikowanych odnośników.</p></section><section class="panel"><h2>Zasady korzystania</h2><p>Korzystaj z katalogu zgodnie z prawem i zasadami poszczególnych hubów. Nie zgłaszaj cudzych prywatnych adresów ani treści, do których nie masz prawa.</p><p><a href="privacy.php">Informacja o prywatności</a></p></section>',
        ],
        'cookies' => [
            'title' => 'Polityka ciasteczek',
            'summary' => 'Informacje o ciasteczkach, pamięci przeglądarki i statystykach używanych przez serwis.',
            'file' => 'cookies.html',
            'fallback' => '<section class="hero"><h1>Polityka ciasteczek</h1><p>Informacje o ciasteczkach, pamięci przeglądarki i statystykach używanych przez serwis.</p></section><section class="panel"><h2>Niezbędne ciasteczko sesyjne</h2><p>Ciasteczko sesyjne jest używane do logowania i zabezpieczenia formularzy. Opcjonalne statystyki odwiedzin są zapisywane tylko zgodnie z wyborem użytkownika.</p></section>',
        ],
        'faq' => [
            'title' => 'Najczęstsze pytania',
            'summary' => 'Podstawy sieci Direct Connect, hubów, udostępniania plików i listy hubów w formacie XML.',
            'file' => 'faq.html',
            'fallback' => '<section class="hero"><h1>Najczęstsze pytania</h1><p>Podstawy sieci Direct Connect, hubów, udostępniania plików i listy hubów w formacie XML.</p></section>',
        ],
    ];
    $pages = [];
    foreach ($pageDefinitions as $pageKey => $definition) {
        $path = $contentDirectory . DIRECTORY_SEPARATOR . $definition['file'];
        $body = is_file($path) ? file_get_contents($path) : false;
        $usingFallback = $body === false;
        if ($usingFallback) {
            $body = $definition['fallback'];
            $missingFiles[] = $definition['file'];
        }
        $fallbackBody = $definition['fallback'];
        if ($pageKey === 'faq') {
            $body = preg_match('/<section class="hero">.*?<\/section>/s', $body, $heroMatch)
                ? $heroMatch[0]
                : '';
            $fallbackBody = preg_match('/<section class="hero">.*?<\/section>/s', $fallbackBody, $fallbackHeroMatch)
                ? $fallbackHeroMatch[0]
                : '';
        }
        $fallbackHtml = sanitize_site_html($fallbackBody);
        $pages[$pageKey] = [
            'title' => $definition['title'],
            'summary' => $definition['summary'],
            'body_html' => sanitize_site_html($body),
            'fallback_html' => $fallbackHtml,
        ];
    }
    if ($missingFiles !== []) {
        error_log('Hublist CMS content files are missing; built-in fallback pages are active: ' . implode(', ', $missingFiles));
    }
    return $pages;
}

function faq_article_defaults(?string $contentDirectory = null): array
{
    $contentDirectory ??= __DIR__ . DIRECTORY_SEPARATOR . 'content-pages';
    $path = $contentDirectory . DIRECTORY_SEPARATOR . 'faq.html';
    if (!is_file($path)) {
        return [];
    }
    $html = file_get_contents($path);
    if ($html === false) {
        throw new RuntimeException('Nie można odczytać źródłowej treści FAQ.');
    }
    if (!class_exists(DOMDocument::class)) {
        throw new RuntimeException('Rozszerzenie PHP DOM jest wymagane do importowania artykułów FAQ.');
    }
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML('<?xml encoding="UTF-8"><div id="faq-import">' . $html . '</div>');
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        throw new RuntimeException('Nie udało się przetworzyć źródłowej treści FAQ.');
    }
    $xpath = new DOMXPath($document);
    $sections = $xpath->query('//*[@id="faq-import"]//section[contains(concat(" ", normalize-space(@class), " "), " panel ")]');
    $articles = [];
    if ($sections === false) {
        return $articles;
    }
    foreach ($sections as $section) {
        if (!$section instanceof DOMElement) {
            continue;
        }
        $heading = $xpath->query('./h2', $section)?->item(0);
        if (!$heading instanceof DOMElement) {
            continue;
        }
        $paragraphs = [];
        foreach ($section->childNodes as $child) {
            if (!$child instanceof DOMElement || strtolower($child->tagName) === 'h2') {
                continue;
            }
            if (in_array(strtolower($child->tagName), ['ul', 'ol'], true)) {
                foreach ($child->getElementsByTagName('li') as $item) {
                    $text = trim(preg_replace('/\s+/u', ' ', faq_node_markdown($item)) ?? '');
                    if ($text !== '') {
                        $paragraphs[] = '- ' . $text;
                    }
                }
            } else {
                $text = trim(preg_replace('/\s+/u', ' ', faq_node_markdown($child)) ?? '');
                if ($text !== '') {
                    $paragraphs[] = $text;
                }
            }
        }
        $body = implode("\n\n", $paragraphs);
        if ($body === '') {
            continue;
        }
        $articles[] = [
            'title' => trim($heading->textContent),
            'summary' => substr($paragraphs[0], 0, 500),
            'body' => $body,
        ];
    }
    return $articles;
}

function faq_node_markdown(DOMNode $node): string
{
    if ($node instanceof DOMText) {
        return $node->textContent;
    }
    if ($node instanceof DOMElement && strtolower($node->tagName) === 'a') {
        $href = trim($node->getAttribute('href'));
        $label = '';
        foreach ($node->childNodes as $child) {
            $label .= faq_node_markdown($child);
        }
        return valid_article_href($href) ? '[' . $label . '](' . $href . ')' : $label;
    }
    $text = '';
    foreach ($node->childNodes as $child) {
        $text .= faq_node_markdown($child);
    }
    return $text;
}

function sanitize_site_html(string $html): string
{
    if (!class_exists(DOMDocument::class)) {
        throw new RuntimeException('Rozszerzenie PHP DOM jest wymagane do obsługi edytowalnych stron.');
    }
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML('<?xml encoding="UTF-8"><div id="cms-root">' . $html . '</div>');
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        throw new InvalidArgumentException('Nie udało się przetworzyć kodu HTML strony.');
    }
    $root = $document->getElementById('cms-root');
    if (!$root instanceof DOMElement) {
        throw new InvalidArgumentException('Nie udało się odczytać elementu treści strony.');
    }
    $allowedTags = ['section', 'div', 'p', 'a', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'br', 'code', 'blockquote', 'button', 'span'];
    $removeTags = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'textarea', 'select', 'video', 'audio'];
    $cleanNode = static function (DOMNode $node) use (&$cleanNode, $allowedTags, $removeTags, $document): void {
        for ($child = $node->firstChild; $child !== null;) {
            $next = $child->nextSibling;
            if ($child instanceof DOMComment) {
                $node->removeChild($child);
            } elseif ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, $removeTags, true)) {
                    $node->removeChild($child);
                } elseif (!in_array($tag, $allowedTags, true)) {
                    while ($child->firstChild !== null) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                } else {
                    foreach (iterator_to_array($child->attributes) as $attribute) {
                        $name = strtolower($attribute->name);
                        $value = trim($attribute->value);
                        $keep = false;
                        if ($name === 'href' && $tag === 'a'
                            && !preg_match('/[\x00-\x20]/', $value)
                            && !preg_match('/^(?:javascript|data|vbscript):/i', $value)) {
                            $keep = true;
                        } elseif ($name === 'id' && preg_match('/^[A-Za-z][A-Za-z0-9_:.-]{0,80}$/', $value)) {
                            $keep = true;
                        } elseif ($name === 'class' && preg_match('/^[A-Za-z0-9 _-]{1,200}$/', $value)) {
                            $keep = true;
                        } elseif ($name === 'type' && $tag === 'button' && $value === 'button') {
                            $keep = true;
                        } elseif ($name === 'aria-label' && strlen($value) <= 120) {
                            $keep = true;
                        }
                        if (!$keep) {
                            $child->removeAttributeNode($attribute);
                        }
                    }
                    $cleanNode($child);
                }
            } elseif (!$child instanceof DOMText) {
                $node->removeChild($child);
            }
            $child = $next;
        }
    };
    $cleanNode($root);
    $result = '';
    foreach ($root->childNodes as $child) {
        $result .= $document->saveHTML($child);
    }
    return $result;
}

function site_page_content(string $pageKey): array
{
    $stmt = db()->prepare('SELECT page_key,title,summary,body_html,updated_at FROM site_pages WHERE page_key=? LIMIT 1');
    $stmt->execute([$pageKey]);
    $page = $stmt->fetch();
    if (!is_array($page)) {
        throw new RuntimeException('Nie znaleziono treści strony: ' . $pageKey);
    }
    $body = (string) $page['body_html'];
    if ($pageKey === 'cookies') {
        $settings = site_settings();
        $days = filter_var($settings['cookie_consent_days'] ?? '180', FILTER_VALIDATE_INT);
        if ($days === false || $days < 30 || $days > 365) {
            $days = 180;
        }
        $analyticsEnabled = ($settings['cookie_banner_enabled'] ?? '1') === '1'
            && ($settings['cookie_analytics_enabled'] ?? '1') === '1';
        $status = $analyticsEnabled
            ? 'Statystyki są zapisywane wyłącznie po wybraniu „Akceptuję statystyki”.'
            : 'Opcjonalne statystyki odwiedzin są obecnie wyłączone i nie są zapisywane.';
        $details = $analyticsEnabled
            ? 'W tym celu serwis przetwarza adres IP, identyfikator sesji przeglądarki, nagłówek przeglądarki (User-Agent) i odwiedzane strony. Szczegółowa historia odsłon jest usuwana po 365 dniach, a nieaktywne sesje po 30 dniach. Administrator widzi IP i odwiedzane strony; login jest zapisywany i widoczny wyłącznie w panelu administracyjnym. Goście są prezentowani anonimowo. Unikatowe wejścia są szacowane po IP, więc osoby korzystające ze wspólnego łącza mogą być liczone łącznie. W stopce widoczne są tylko statystyki zbiorcze. Po wybraniu „Tylko niezbędne” nowe wizyty nie są zapisywane; wcześniej zapisane dane pozostają do upływu okresu retencji.'
            : '';
        $body = str_replace(
            ['{{COOKIE_CONSENT_DAYS}}', '{{ANALYTICS_STATUS}}', '{{ANALYTICS_DETAILS}}'],
            [(string) $days, $status, $details],
            $body
        );
    }
    $page['body_html'] = sync_site_page_intro(
        sanitize_site_html($body),
        (string) $page['title'],
        (string) $page['summary']
    );
    return $page;
}

function sync_site_page_intro(string $html, string $title, string $summary): string
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML('<?xml encoding="UTF-8"><div id="cms-page">' . $html . '</div>');
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        throw new RuntimeException('Nie udało się odczytać wstępu strony.');
    }
    $root = $document->getElementById('cms-page');
    if (!$root instanceof DOMElement) {
        throw new RuntimeException('Nie udało się odczytać elementu wstępu strony.');
    }
    $xpath = new DOMXPath($document);
    $hero = $xpath->query('.//section[contains(concat(" ", normalize-space(@class), " "), " hero ")]', $root)?->item(0);
    if ($hero instanceof DOMElement) {
        $heading = $xpath->query('.//h1', $hero)?->item(0);
        if ($heading instanceof DOMElement) {
            $heading->textContent = $title;
        }
        $description = $xpath->query('.//p', $hero)?->item(0);
        if ($description instanceof DOMElement) {
            $description->textContent = $summary;
        }
    }
    $result = '';
    foreach ($root->childNodes as $child) {
        $result .= $document->saveHTML($child);
    }
    return $result;
}

function valid_article_slug(string $slug): bool
{
    return (bool) preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug);
}

function valid_article_href(string $href): bool
{
    if ($href === '' || preg_match('/[\x00-\x20]/', $href)
        || preg_match('/^(?:javascript|data|vbscript):/i', $href)) {
        return false;
    }
    $scheme = parse_url($href, PHP_URL_SCHEME);
    return $scheme === null || in_array(strtolower((string) $scheme), ['http', 'https', 'mailto'], true);
}

function valid_article_image_src(string $src): bool
{
    return (bool) preg_match(
        '/^content-pages\/images\/dchublist\/[a-z0-9-]+\.(?:png|jpe?g|webp)$/i',
        $src
    );
}

function render_article_inline(string $text): string
{
    $pattern = '/\[([^\]\r\n]+)\]\(([^)\s]+)\)/u';
    $rendered = preg_replace_callback($pattern, static function (array $match): string {
        if (!valid_article_href($match[2])) {
            return e($match[0]);
        }
        return '<a href="' . e($match[2]) . '">' . e($match[1]) . '</a>';
    }, $text);
    return $rendered === null ? e($text) : $rendered;
}

function render_article_body(string $body): string
{
    $lines = preg_split('/\r\n|\r|\n/', $body);
    if (!is_array($lines)) {
        return nl2br(e($body));
    }
    $output = [];
    $paragraph = [];
    $listItems = [];
    $flushParagraph = static function () use (&$paragraph, &$output): void {
        if ($paragraph !== []) {
            $output[] = '<p>' . render_article_inline(implode(' ', $paragraph)) . '</p>';
            $paragraph = [];
        }
    };
    $flushList = static function () use (&$listItems, &$output): void {
        if ($listItems !== []) {
            $items = array_map(static fn(string $item): string => '<li>' . render_article_inline($item) . '</li>', $listItems);
            $output[] = '<ul>' . implode('', $items) . '</ul>';
            $listItems = [];
        }
    };
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            $flushParagraph();
            $flushList();
        } elseif (preg_match('/^##\s+(.+)$/u', $line, $match)) {
            $flushParagraph();
            $flushList();
            $output[] = '<h2>' . e($match[1]) . '</h2>';
        } elseif (preg_match('/^###\s+(.+)$/u', $line, $match)) {
            $flushParagraph();
            $flushList();
            $output[] = '<h3>' . e($match[1]) . '</h3>';
        } elseif (preg_match('/^!\[([^\]\r\n]*)\]\(([^)\s]+)\)$/u', $line, $match)) {
            $flushParagraph();
            $flushList();
            if (valid_article_image_src($match[2])) {
                $output[] = '<p><img src="' . e($match[2]) . '" alt="' . e($match[1])
                    . '" loading="lazy" decoding="async" style="max-width:100%;height:auto"></p>';
            } else {
                $output[] = '<p>' . e($line) . '</p>';
            }
        } elseif (preg_match('/^(?:-|\*)\s+(.+)$/u', $line, $match)) {
            $flushParagraph();
            $listItems[] = $match[1];
        } else {
            $flushList();
            $paragraph[] = $line;
        }
    }
    $flushParagraph();
    $flushList();
    return implode("\n", $output);
}

function site_settings(?PDO $pdo = null): array
{
    static $settings = null;
    if ($settings !== null) {
        return $settings;
    }
    $pdo ??= db();
    $settings = [
        'site_name' => 'Hublist.pl',
        'site_base_url' => 'https://hublist.pl',
        'home_notice_title' => '',
        'home_notice_message' => '',
        'site_description' => 'Polska hublista Direct Connect — katalog hubów, statusy, feed XML i społeczność DC.',
        'site_keywords' => 'Direct Connect, hublista, huby DC, ADC, NMDC',
        'site_meta_robots' => 'index,follow',
        'site_favicon' => null,
        'site_logo_enabled' => '0',
        'site_maintenance' => '0',
        'global_hublist_enabled' => '1',
        'polish_hubs_enabled' => '1',
        'christmas_mode_enabled' => '0',
        'social_github' => 'https://github.com/Hublist-pl',
        'social_facebook' => '',
        'social_instagram' => '',
        'social_youtube' => '',
        'social_linkedin' => '',
        'social_twitch' => '',
        'cookie_banner_enabled' => '1',
        'cookie_analytics_enabled' => '1',
        'cookie_consent_days' => '180',
    ];
    if (!$pdo->query("SHOW TABLES LIKE 'app_settings'")->fetchColumn()) {
        return $settings;
    }
    $stored = $pdo->query("SELECT setting_key,setting_value FROM app_settings WHERE setting_key IN
        ('site_name','site_base_url','home_notice_title','home_notice_message','site_description','site_keywords','site_meta_robots','site_favicon','site_logo_enabled','site_maintenance',
         'global_hublist_enabled','polish_hubs_enabled','christmas_mode_enabled',
         'social_github','social_facebook','social_instagram','social_youtube','social_linkedin','social_twitch',
         'cookie_banner_enabled','cookie_analytics_enabled','cookie_consent_days')")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($stored as $key => $value) {
        if (array_key_exists($key, $settings)) {
            $settings[$key] = $value;
        }
    }
    return $settings;
}

function site_base_url(?PDO $pdo = null): string
{
    $settings = site_settings($pdo);
    $url = trim((string) ($settings['site_base_url'] ?? ''));
    if ($url === '') {
        return 'https://hublist.pl';
    }
    return rtrim($url, '/');
}

function public_global_catalog_enabled(bool $polishOnly = false, ?PDO $pdo = null): bool
{
    $settings = site_settings($pdo);
    $key = $polishOnly ? 'polish_hubs_enabled' : 'global_hublist_enabled';
    return ($settings[$key] ?? '1') === '1';
}

function enforce_public_global_catalog(bool $polishOnly, ?PDO $pdo = null): void
{
    if (public_global_catalog_enabled($polishOnly, $pdo)) {
        return;
    }

    http_response_code(404);
    page_start('Nie znaleziono strony');
    echo '<main><section class="panel"><h1>Ta lista jest tymczasowo wyłączona</h1>'
        . '<p>Wybrany katalog nie jest obecnie dostępny.</p><a href="index.php">Wróć na stronę główną</a></section></main>';
    page_end();
    exit;
}

function has_site_admin_session(PDO $pdo): bool
{
    start_app_session();
    if (active_admin_impersonation() !== null) {
        return false;
    }
    $now = time();
    $lastActivity = filter_var($_SESSION['admin_last_activity'] ?? null, FILTER_VALIDATE_INT);
    if (isset($_SESSION['admin_id'], $_SESSION['admin_name'])
        && $lastActivity !== false && $lastActivity !== null
        && $lastActivity <= $now && $now - $lastActivity <= 1800) {
        $admin = $pdo->prepare('SELECT id FROM admins WHERE id=?');
        $admin->execute([(int) $_SESSION['admin_id']]);
        if ($admin->fetchColumn()) {
            $_SESSION['admin_last_activity'] = $now;
            return true;
        }
    }
    $memberId = filter_var($_SESSION['member_id'] ?? null, FILTER_VALIDATE_INT);
    $memberActivity = filter_var($_SESSION['member_last_activity'] ?? null, FILTER_VALIDATE_INT);
    if ($memberId === false || $memberId === null || $memberId < 1
        || $memberActivity === false || $memberActivity === null
        || $memberActivity > $now || $now - $memberActivity > 1800) {
        return false;
    }
    $member = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='approved'");
    $member->execute([$memberId]);
    if (!$member->fetchColumn()) {
        return false;
    }
    $_SESSION['member_last_activity'] = $now;
    $_SESSION['admin_last_activity'] = $now;
    return true;
}

function enforce_maintenance_mode(PDO $pdo): void
{
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($script, ['admin.php', 'backup.php', 'setup.php', 'pinger.php', 'pinger_api.php', 'health.php'], true)) {
        return;
    }
    $settings = site_settings($pdo);
    if (($settings['site_maintenance'] ?? '0') !== '1' || has_site_admin_session($pdo)) {
        return;
    }
    http_response_code(503);
    header('Retry-After: 3600');
    header('Content-Type: text/html; charset=UTF-8');
    security_headers();
    $siteName = e((string) $settings['site_name']);
    $description = e((string) $settings['site_description']);
    exit('<!doctype html><html lang="pl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Przerwa techniczna — ' . $siteName . '</title><body style="font:16px/1.6 system-ui,sans-serif;max-width:680px;margin:12vh auto;padding:24px;color:#162338">'
        . '<h1>Trwa przerwa techniczna</h1><p>' . $description . '</p><p>Witryna jest tymczasowo niedostępna z powodu prac. Spróbuj ponownie później.</p></body></html>');
}

function upgrade_community_features(PDO $pdo): void
{
    static $checked = false;
    if ($checked || !$pdo->query("SHOW TABLES LIKE 'hubs'")->fetchColumn()
        || !$pdo->query("SHOW TABLES LIKE 'downloads'")->fetchColumn()) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(254) NULL UNIQUE,
        username VARCHAR(32) NOT NULL,
        display_name VARCHAR(60) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        status ENUM('pending','approved','suspended') NOT NULL DEFAULT 'pending',
        role ENUM('user','admin') NOT NULL DEFAULT 'user',
        avatar_path VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        approved_at DATETIME NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_users_username (username),
        INDEX idx_users_status_created (status,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $emailColumn = $pdo->query("SHOW COLUMNS FROM users LIKE 'email'")->fetch();
    if (is_array($emailColumn) && strtoupper((string) ($emailColumn['Null'] ?? '')) !== 'YES') {
        $pdo->exec('ALTER TABLE users MODIFY email VARCHAR(254) NULL');
    }
    if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'username'")->fetch()) {
        $pdo->exec('ALTER TABLE users ADD username VARCHAR(32) NULL AFTER email');
    }
    if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch()) {
        $pdo->exec("ALTER TABLE users ADD role ENUM('user','admin') NOT NULL DEFAULT 'user' AFTER status");
    }
    $legacyUsers = $pdo->query('SELECT id FROM users WHERE username IS NULL ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    if ($legacyUsers !== []) {
        $backfillUsername = $pdo->prepare('UPDATE users SET username=? WHERE id=? AND username IS NULL');
        foreach ($legacyUsers as $legacyUserId) {
            $backfillUsername->execute(['member' . (string) $legacyUserId, (int) $legacyUserId]);
        }
    }
    if (!$pdo->query("SHOW INDEX FROM users WHERE Key_name='uq_users_username'")->fetch()) {
        $pdo->exec('ALTER TABLE users ADD UNIQUE KEY uq_users_username (username)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_login_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ip_hash CHAR(64) NOT NULL,
        attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_login_ip_time (ip_hash,attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_registration_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ip_hash CHAR(64) NOT NULL,
        attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_registration_ip_time (ip_hash,attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hub_account_sync_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        encrypted_payload MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        delivered_at DATETIME NULL,
        INDEX idx_hub_account_sync_pending (delivered_at,id),
        CONSTRAINT fk_hub_account_sync_user FOREIGN KEY (user_id)
            REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hub_account_sync_pairings (
        id CHAR(32) NOT NULL PRIMARY KEY,
        public_key MEDIUMTEXT NOT NULL,
        approval_code_hash CHAR(64) NOT NULL,
        poll_secret_hash CHAR(64) NOT NULL,
        source_ip_hash CHAR(64) NOT NULL,
        status ENUM('pending','approved','rejected','revoked') NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        approved_at DATETIME NULL,
        INDEX idx_hub_account_pairing_pending (status,expires_at),
        INDEX idx_hub_account_pairing_ip_time (source_ip_hash,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hub_reviews (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        hub_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        rating TINYINT UNSIGNED NOT NULL,
        comment TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_hub_reviews_user (hub_id,user_id),
        INDEX idx_hub_reviews_popular (hub_id,rating),
        INDEX idx_hub_reviews_user (user_id,updated_at),
        CONSTRAINT fk_hub_reviews_hub FOREIGN KEY (hub_id) REFERENCES hubs(id) ON DELETE CASCADE,
        CONSTRAINT fk_hub_reviews_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW INDEX FROM hub_reviews WHERE Key_name='idx_hub_reviews_user'")->fetch()) {
        $pdo->exec('CREATE INDEX idx_hub_reviews_user ON hub_reviews (user_id,updated_at)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS member_public_profiles (
        user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        public_bio TEXT NULL,
        public_email TINYINT(1) NOT NULL DEFAULT 0,
        public_avatar TINYINT(1) NOT NULL DEFAULT 0,
        contact_label VARCHAR(60) NULL,
        contact_url VARCHAR(500) NULL,
        contact_public TINYINT(1) NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_member_public_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM member_public_profiles LIKE 'public_avatar'")->fetch()) {
        $pdo->exec('ALTER TABLE member_public_profiles ADD public_avatar TINYINT(1) NOT NULL DEFAULT 0');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS member_public_contacts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        label VARCHAR(60) NOT NULL,
        url VARCHAR(500) NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        is_public TINYINT(1) NOT NULL DEFAULT 0,
        INDEX idx_member_public_contacts (user_id,is_public,sort_order,id),
        CONSTRAINT fk_member_public_contacts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $hubOwnerColumn = $pdo->query("SHOW COLUMNS FROM hubs LIKE 'owner_user_id'")->fetch();
    if (!$hubOwnerColumn) {
        $pdo->exec('ALTER TABLE hubs ADD owner_user_id BIGINT UNSIGNED NULL, ADD INDEX idx_hubs_owner_user (owner_user_id)');
    }
    $downloadUserColumn = $pdo->query("SHOW COLUMNS FROM downloads LIKE 'submitter_user_id'")->fetch();
    if (!$downloadUserColumn) {
        $pdo->exec('ALTER TABLE downloads ADD submitter_user_id BIGINT UNSIGNED NULL, ADD INDEX idx_download_submitter_user (submitter_user_id)');
    }
    $checked = true;
}

function upgrade_download_assets(PDO $pdo): void
{
    static $checked = false;
    if ($checked || !$pdo->query("SHOW TABLES LIKE 'downloads'")->fetchColumn()) {
        return;
    }
    $columns = [
        'icon_path' => 'ALTER TABLE downloads ADD icon_path VARCHAR(255) NULL',
        'screenshot_path' => 'ALTER TABLE downloads ADD screenshot_path VARCHAR(255) NULL',
        'file_key' => 'ALTER TABLE downloads ADD file_key CHAR(32) NULL',
        'original_filename' => 'ALTER TABLE downloads ADD original_filename VARCHAR(255) NULL',
        'file_size' => 'ALTER TABLE downloads ADD file_size BIGINT UNSIGNED NULL',
        'file_sha256' => 'ALTER TABLE downloads ADD file_sha256 CHAR(64) NULL',
        'moderation_status' => "ALTER TABLE downloads ADD moderation_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'approved'",
        'submitter_name' => 'ALTER TABLE downloads ADD submitter_name VARCHAR(100) NULL',
        'submitter_email' => 'ALTER TABLE downloads ADD submitter_email VARCHAR(254) NULL',
        'submitter_ip_hash' => 'ALTER TABLE downloads ADD submitter_ip_hash CHAR(64) NULL',
    ];
    foreach ($columns as $name => $sql) {
        if (!$pdo->query('SHOW COLUMNS FROM downloads LIKE ' . $pdo->quote($name))->fetch()) {
            $pdo->exec($sql);
        }
    }
    if (!$pdo->query("SHOW INDEX FROM downloads WHERE Key_name='idx_download_submission_rate'")->fetch()) {
        $pdo->exec('CREATE INDEX idx_download_submission_rate ON downloads (submitter_ip_hash,created_at)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS download_submission_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ip_hash CHAR(64) NOT NULL,
        submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_download_attempt_ip_time (ip_hash,submitted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

function upgrade_admin_profile(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    if (!$pdo->query("SHOW TABLES LIKE 'admins'")->fetchColumn()) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_profiles (
        admin_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        private_name VARCHAR(150) NULL,
        private_email VARCHAR(254) NULL,
        private_phone VARCHAR(40) NULL,
        public_name VARCHAR(100) NULL,
        public_bio TEXT NULL,
        public_email VARCHAR(254) NULL,
        public_gadu_gadu VARCHAR(20) NULL,
        show_email TINYINT(1) NOT NULL DEFAULT 0,
        show_gadu_gadu TINYINT(1) NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_admin_profiles_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_contact_links (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        admin_id BIGINT UNSIGNED NOT NULL,
        label VARCHAR(60) NOT NULL,
        url VARCHAR(500) NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        is_public TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_admin_contact_links (admin_id,is_public,sort_order,id),
        CONSTRAINT fk_admin_contact_links_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

function public_admin_contact(PDO $pdo): ?array
{
    $profile = $pdo->query('SELECT public_name,public_bio,public_email,public_gadu_gadu,show_email,show_gadu_gadu
        FROM admin_profiles WHERE admin_id=(SELECT id FROM admins ORDER BY id LIMIT 1) LIMIT 1')->fetch();
    $profile = array_merge([
        'public_name' => '',
        'public_bio' => null,
        'public_email' => null,
        'public_gadu_gadu' => null,
        'show_email' => 0,
        'show_gadu_gadu' => 0,
    ], is_array($profile) ? $profile : []);
    $links = $pdo->query('SELECT label,url FROM admin_contact_links
        WHERE admin_id=(SELECT id FROM admins ORDER BY id LIMIT 1) AND is_public=1 ORDER BY sort_order,id')->fetchAll();
    $seenUrls = [];
    foreach ($links as $link) {
        $urlKey = strtolower(rtrim((string) $link['url'], '/'));
        if ($urlKey !== '') {
            $seenUrls[$urlKey] = true;
        }
    }
    $settings = site_settings($pdo);
    foreach (social_platforms() as $platform => [$label, $icon, $domain]) {
        $url = trim((string) ($settings['social_' . $platform] ?? ''));
        if ($url === '' || !valid_social_profile_url($url, $domain)) {
            continue;
        }
        $urlKey = strtolower(rtrim($url, '/'));
        if (!isset($seenUrls[$urlKey])) {
            $links[] = ['label' => $label, 'url' => $url];
            $seenUrls[$urlKey] = true;
        }
    }
    if (trim((string) $profile['public_name']) === '') {
        if ($links === []) {
            return null;
        }
        $profile['public_name'] = trim((string) $settings['site_name']) ?: 'Hublist.pl';
    }
    $profile['links'] = $links;
    return $profile;
}

function upgrade_admin_security(PDO $pdo): void
{
    static $auditTableReady = false;
    static $adminColumnsReady = false;
    if (!$auditTableReady) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_audit_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            admin_id BIGINT UNSIGNED NULL,
            admin_name VARCHAR(64) NOT NULL,
            action VARCHAR(64) NOT NULL,
            object_type VARCHAR(32) NULL,
            object_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_admin_audit_date (created_at,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $auditTableReady = true;
    }
    if ($adminColumnsReady) {
        return;
    }
    if (!$pdo->query("SHOW TABLES LIKE 'admins'")->fetchColumn()) {
        return;
    }
    foreach ([
        'last_login_ip' => "ALTER TABLE admins ADD last_login_ip VARCHAR(45) NULL",
        'last_login_at' => 'ALTER TABLE admins ADD last_login_at DATETIME NULL',
    ] as $column => $sql) {
        if (!$pdo->query("SHOW COLUMNS FROM admins LIKE " . $pdo->quote($column))->fetch()) {
            $pdo->exec($sql);
        }
    }
    $adminColumnsReady = true;
}

function record_admin_audit(PDO $pdo, string $action, ?string $objectType = null, ?int $objectId = null): void
{
    $adminId = filter_var($_SESSION['admin_id'] ?? null, FILTER_VALIDATE_INT);
    $adminName = is_string($_SESSION['admin_name'] ?? null) ? $_SESSION['admin_name'] : 'unknown';
    $stmt = $pdo->prepare('INSERT INTO admin_audit_log (admin_id,admin_name,action,object_type,object_id) VALUES (?,?,?,?,?)');
    $stmt->execute([$adminId === false ? null : $adminId, $adminName, $action, $objectType, $objectId]);
}

function upgrade_navigation_menu(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS navigation_items (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        item_key VARCHAR(40) NULL UNIQUE,
        label VARCHAR(60) NOT NULL,
        url VARCHAR(500) NOT NULL,
        icon_path VARCHAR(255) NULL,
        menu_group VARCHAR(20) NOT NULL DEFAULT 'secondary',
        item_type VARCHAR(12) NOT NULL DEFAULT 'link',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        is_builtin TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_navigation_visible (is_active,sort_order,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM navigation_items LIKE 'icon_path'")->fetch()) {
        $pdo->exec('ALTER TABLE navigation_items ADD icon_path VARCHAR(255) NULL AFTER url');
    }
    if (!$pdo->query("SHOW COLUMNS FROM navigation_items LIKE 'menu_group'")->fetch()) {
        $pdo->exec("ALTER TABLE navigation_items ADD menu_group VARCHAR(20) NOT NULL DEFAULT 'secondary' AFTER icon_path");
        $pdo->exec("UPDATE navigation_items SET menu_group=CASE item_key
            WHEN 'home' THEN 'main' WHEN 'search' THEN 'main' WHEN 'global_hublist' THEN 'main'
            WHEN 'polish_hubs' THEN 'main' WHEN 'download' THEN 'main' WHEN 'stats' THEN 'main'
            ELSE 'secondary' END WHERE is_builtin=1");
    }
    if (!$pdo->query("SHOW COLUMNS FROM navigation_items LIKE 'item_type'")->fetch()) {
        $pdo->exec("ALTER TABLE navigation_items ADD item_type VARCHAR(12) NOT NULL DEFAULT 'link' AFTER menu_group");
    }
    $items = [
        ['home', 'Hublista', 'index.php', 10, 'main', 'link'],
        ['search', 'Wyszukiwarka', 'search.php', 15, 'main', 'link'],
        ['global_hublist', 'HubListGlobal', 'global_hublist.php', 18, 'main', 'link'],
        ['polish_hubs', 'Polskie huby', 'global_hublist.php?polish=1', 19, 'main', 'link'],
        ['stats', 'Statystyki', 'stats.php', 20, 'main', 'link'],
        ['add_hub', 'Dodaj hub', 'add_hub.php', 30, 'secondary', 'link'],
        ['hosting', 'Hosting', 'hosting.php', 39, 'main', 'link'],
        ['download', 'Pobieralnia', 'download.php', 40, 'main', 'link'],
        ['feed', 'Lista hubów XML', 'feed.php?format=xml', 50, 'secondary', 'link'],
        ['about', 'O nas', 'about.php', 60, 'secondary', 'link'],
        ['faq', 'Najczęstsze pytania', 'faq.php', 70, 'secondary', 'link'],
        ['rules', 'Regulamin', 'rules.php', 80, 'secondary', 'link'],
        ['contact', 'Kontakt', 'contact.php', 85, 'secondary', 'link'],
        ['admin', 'Administracja', 'admin.php', 90, 'secondary', 'link'],
        ['articles', 'Artykuły', 'articles.php', 95, 'secondary', 'link'],
        ['promo_hub_connect', 'Połącz z hubem', 'dchub://hub.hublist.pl', 10, 'connect', 'link'],
        ['promo_hub_address', 'dchub://hub.hublist.pl', 'dchub://hub.hublist.pl', 20, 'connect', 'copy'],
        ['promo_reg_address', 'Reg.hublist.pl:2501', 'Reg.hublist.pl:2501', 30, 'connect', 'copy'],
        ['promo_add_hub', 'Zgłoś hub', 'add_hub.php', 40, 'connect', 'link'],
    ];
    $insert = $pdo->prepare('INSERT IGNORE INTO navigation_items
        (item_key,label,url,sort_order,menu_group,item_type,is_active,is_builtin) VALUES (?,?,?,?,?,?,1,1)');
    foreach ($items as [$key, $label, $url, $order, $group, $type]) {
        $insert->execute([$key, $label, $url, $order, $group, $type]);
    }
}

function upgrade_global_hublist(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS global_hub_feed_sources (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        source_key VARCHAR(40) NOT NULL UNIQUE,
        source_name VARCHAR(100) NOT NULL,
        feed_url VARCHAR(500) NOT NULL,
        feed_format ENUM('xml','json','bz2') NOT NULL,
        is_builtin TINYINT(1) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        last_checked_at DATETIME NULL,
        last_feed_generated_at DATETIME NULL,
        last_error VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_global_feed_sources_active (is_active,source_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $builtInSources = [
        ['te-home', 'Team Elite', 'https://www.te-home.net/?do=hublist&get=hublist.xml.bz2', 'bz2'],
        ['dchublist-org', 'dchublist.org', 'https://dchublist.org/hublist.xml.bz2', 'bz2'],
        ['pwiam', 'Public DC Hublist (PWiAM)', 'https://hublist.pwiam.com/hublist.xml.bz2', 'bz2'],
        ['dchublist-biz', 'dchublist.biz', 'https://dchublist.biz/?do=hublist&get=hublist.xml.bz2', 'bz2'],
        ['dchublists-com', 'dchublists.com', 'https://dchublists.com/?do=hublist&get=hublist.xml.bz2', 'bz2'],
        ['hublist-pl', 'Hublist.pl', site_base_url() . '/hublist.xml.bz2', 'bz2'],
        ['dcnf', 'DCNF Hublist', 'https://dcnf.github.io/Hublist/hublist.xml.bz2', 'bz2'],
        ['adchub-com', 'FulDC++ Hublist (adchub.com)', 'https://adchub.com/hublist.xml', 'xml'],
    ];
    $formatColumn = $pdo->query("SHOW COLUMNS FROM global_hub_feed_sources LIKE 'feed_format'")->fetch();
    if (is_array($formatColumn) && !str_contains((string) ($formatColumn['Type'] ?? ''), "'bz2'")) {
        $pdo->exec("ALTER TABLE global_hub_feed_sources MODIFY feed_format ENUM('xml','json','bz2') NOT NULL");
    }
    $seedSource = $pdo->prepare(
        'INSERT IGNORE INTO global_hub_feed_sources (source_key,source_name,feed_url,feed_format,is_builtin)
         VALUES (?,?,?,?,1)'
    );
    foreach ($builtInSources as $source) {
        $seedSource->execute($source);
    }
    $updateBuiltInSource = $pdo->prepare(
        'UPDATE global_hub_feed_sources SET source_name=?,feed_url=?,feed_format=?
         WHERE source_key=? AND is_builtin=1'
    );
    foreach ($builtInSources as $source) {
        $updateBuiltInSource->execute([$source[1], $source[2], $source[3], $source[0]]);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS global_hubs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        protocol VARCHAR(8) NOT NULL,
        host VARCHAR(253) NOT NULL,
        port SMALLINT UNSIGNED NOT NULL,
        name VARCHAR(150) NOT NULL,
        country VARCHAR(80) NULL,
        description TEXT NULL,
        software VARCHAR(120) NULL,
        remote_status VARCHAR(40) NULL,
        online_users BIGINT UNSIGNED NULL,
        shared_bytes BIGINT UNSIGNED NULL,
        encoding VARCHAR(40) NULL,
        website VARCHAR(500) NULL,
        contact_email VARCHAR(254) NULL,
        asn VARCHAR(160) NULL,
        operators INT UNSIGNED NULL,
        bots INT UNSIGNED NULL,
        infected INT UNSIGNED NULL,
        reliability DECIMAL(6,2) NULL,
        rating VARCHAR(40) NULL,
        minshare_bytes BIGINT UNSIGNED NULL,
        minslots INT UNSIGNED NULL,
        maxhubs INT UNSIGNED NULL,
        maxusers INT UNSIGNED NULL,
        failover_host VARCHAR(253) NULL,
        failover_port SMALLINT UNSIGNED NULL,
        pinger_status VARCHAR(24) NULL,
        pinger_error VARCHAR(1024) NULL,
        ping_ms INT UNSIGNED NULL,
        last_ping_at DATETIME NULL,
        measured_online_users BIGINT UNSIGNED NULL,
        measured_shared_bytes BIGINT UNSIGNED NULL,
        measured_country VARCHAR(2) NULL,
        last_seen_at DATETIME NOT NULL,
        UNIQUE KEY uq_global_hub_address (protocol,host,port),
        INDEX idx_global_hubs_name (name),
        INDEX idx_global_hubs_country (country),
        INDEX idx_global_hubs_last_seen (last_seen_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS global_hub_sources (
        global_hub_id BIGINT UNSIGNED NOT NULL,
        source_id VARCHAR(40) NOT NULL,
        source_name VARCHAR(100) NOT NULL,
        feed_url VARCHAR(500) NOT NULL,
        connection_url VARCHAR(1000) NOT NULL,
        feed_generated_at DATETIME NULL,
        last_seen_at DATETIME NOT NULL,
        PRIMARY KEY (global_hub_id,source_id),
        INDEX idx_global_hub_sources_source (source_id),
        CONSTRAINT fk_global_hub_sources_hub FOREIGN KEY (global_hub_id)
            REFERENCES global_hubs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS global_hub_admin_exclusions (
        protocol VARCHAR(8) NOT NULL,
        host VARCHAR(253) NOT NULL,
        port SMALLINT UNSIGNED NOT NULL,
        excluded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (protocol,host,port)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM global_hub_sources LIKE 'connection_url'")->fetch()) {
        $pdo->exec('ALTER TABLE global_hub_sources ADD connection_url VARCHAR(1000) NOT NULL DEFAULT \'\' AFTER feed_url');
    }
    if (!$pdo->query("SHOW COLUMNS FROM global_hub_sources LIKE 'feed_generated_at'")->fetch()) {
        $pdo->exec('ALTER TABLE global_hub_sources ADD feed_generated_at DATETIME NULL AFTER connection_url');
    }
    $globalHubColumns = [
        'pinger_status' => 'VARCHAR(24) NULL',
        'pinger_error' => 'VARCHAR(1024) NULL',
        'ping_ms' => 'INT UNSIGNED NULL',
        'last_ping_at' => 'DATETIME NULL',
        'measured_online_users' => 'BIGINT UNSIGNED NULL',
        'measured_shared_bytes' => 'BIGINT UNSIGNED NULL',
        'measured_country' => 'VARCHAR(2) NULL',
        'encoding' => 'VARCHAR(40) NULL',
        'website' => 'VARCHAR(500) NULL',
        'contact_email' => 'VARCHAR(254) NULL',
        'asn' => 'VARCHAR(160) NULL',
        'operators' => 'INT UNSIGNED NULL',
        'bots' => 'INT UNSIGNED NULL',
        'infected' => 'INT UNSIGNED NULL',
        'reliability' => 'DECIMAL(6,2) NULL',
        'rating' => 'VARCHAR(40) NULL',
        'minshare_bytes' => 'BIGINT UNSIGNED NULL',
        'minslots' => 'INT UNSIGNED NULL',
        'maxhubs' => 'INT UNSIGNED NULL',
        'maxusers' => 'INT UNSIGNED NULL',
        'failover_host' => 'VARCHAR(253) NULL',
        'failover_port' => 'SMALLINT UNSIGNED NULL',
    ];
    foreach ($globalHubColumns as $column => $definition) {
        if (!$pdo->query("SHOW COLUMNS FROM global_hubs LIKE " . $pdo->quote($column))->fetch()) {
            $pdo->exec('ALTER TABLE global_hubs ADD ' . $column . ' ' . $definition);
        }
    }
    if (!$pdo->query("SHOW COLUMNS FROM global_hub_feed_sources LIKE 'last_feed_generated_at'")->fetch()) {
        $pdo->exec('ALTER TABLE global_hub_feed_sources ADD last_feed_generated_at DATETIME NULL AFTER last_checked_at');
    }
}

function navigation_items(bool $activeOnly = true): array
{
    $pdo = db();
    $conditions = $activeOnly ? ['is_active=1'] : [];
    if ($activeOnly) {
        $settings = site_settings($pdo);
        if (($settings['global_hublist_enabled'] ?? '1') !== '1') {
            $conditions[] = "item_key<>'global_hublist'";
        }
        if (($settings['polish_hubs_enabled'] ?? '1') !== '1') {
            $conditions[] = "item_key<>'polish_hubs'";
        }
    }
    $where = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';
    return $pdo->query('SELECT id,item_key,label,url,icon_path,menu_group,item_type,sort_order,is_active,is_builtin FROM navigation_items'
        . $where . ' ORDER BY sort_order,id')->fetchAll();
}

function save_menu_image_upload(string $field): ?string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || !isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ((int) $file['error'] !== UPLOAD_ERR_OK || !isset($file['tmp_name'], $file['size'])
        || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Nie udało się odebrać obrazka. Wybierz plik ponownie.');
    }
    if ((int) $file['size'] < 1 || (int) $file['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Obrazek musi mieć maksymalnie 2 MB.');
    }
    $imageInfo = @getimagesize($file['tmp_name']);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    if (!is_array($imageInfo) || !isset($extensions[$mime])
        || $imageInfo[0] < 1 || $imageInfo[1] < 1 || $imageInfo[0] > 2000 || $imageInfo[1] > 2000) {
        throw new InvalidArgumentException('Wybierz obraz PNG, JPG, GIF lub WebP o wymiarach do 2000 × 2000 pikseli.');
    }
    $directory = __DIR__ . '/uploads/menu';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie można utworzyć katalogu na obrazki menu.');
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
        throw new RuntimeException('Nie można zapisać obrazka menu.');
    }
    return 'uploads/menu/' . $filename;
}

function save_catalog_image_upload(string $field): ?string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || !isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ((int) $file['error'] !== UPLOAD_ERR_OK || !isset($file['tmp_name'], $file['size'])
        || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Nie udało się odebrać obrazka. Wybierz plik ponownie.');
    }
    if ((int) $file['size'] < 1 || (int) $file['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Obrazek musi mieć maksymalnie 2 MB.');
    }
    $imageInfo = @getimagesize($file['tmp_name']);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    if (!is_array($imageInfo) || !isset($extensions[$mime])
        || $imageInfo[0] < 1 || $imageInfo[1] < 1 || $imageInfo[0] > 2000 || $imageInfo[1] > 2000) {
        throw new InvalidArgumentException('Wybierz obraz PNG, JPG, GIF lub WebP o wymiarach do 2000 × 2000 pikseli.');
    }
    $directory = __DIR__ . '/uploads/catalog';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie można utworzyć katalogu na obrazki pobieralni.');
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
        throw new RuntimeException('Nie można zapisać obrazka pobieralni.');
    }
    return 'uploads/catalog/' . $filename;
}

function catalog_image_path(?string $path): ?string
{
    return is_string($path) && preg_match('#^uploads/catalog/[a-f0-9]{32}\.(?:jpg|png|gif|webp)$#', $path)
        ? $path
        : null;
}

function delete_catalog_image(?string $path): void
{
    $path = catalog_image_path($path);
    if ($path !== null) {
        $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        if (is_file($file) && !unlink($file)) {
            error_log('Hublist could not remove catalog image: ' . $path);
        }
    }
}

function download_storage_directory(): string
{
    $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . basename(__DIR__) . '-private-downloads';
    if (is_link($directory)) {
        throw new RuntimeException('Katalog prywatnych plików pobieralni nie może być dowiązaniem symbolicznym.');
    }
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie można utworzyć prywatnego katalogu plików poza publicznym katalogiem strony.');
    }
    $realDirectory = realpath($directory);
    if ($realDirectory === false || dirname($realDirectory) !== realpath(dirname(__DIR__))) {
        throw new RuntimeException('Nieprawidłowa lokalizacja prywatnego katalogu pobieralni.');
    }
    return $realDirectory;
}

function save_hub_software_icon_upload(string $field): ?string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || !isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ((int) $file['error'] !== UPLOAD_ERR_OK || !isset($file['tmp_name'], $file['size'])
        || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Nie udało się odebrać ikony. Wybierz plik ponownie.');
    }
    if ((int) $file['size'] < 1 || (int) $file['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Ikona musi mieć maksymalnie 2 MB.');
    }
    $imageInfo = @getimagesize($file['tmp_name']);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    if (!is_array($imageInfo) || !isset($extensions[$mime])
        || $imageInfo[0] < 1 || $imageInfo[1] < 1 || $imageInfo[0] > 1000 || $imageInfo[1] > 1000) {
        throw new InvalidArgumentException('Wybierz obraz PNG, JPG, GIF lub WebP o wymiarach do 1000 × 1000 pikseli.');
    }
    $directory = __DIR__ . '/uploads/hub-software';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie można utworzyć katalogu na ikony oprogramowania hubów.');
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
        throw new RuntimeException('Nie można zapisać ikony oprogramowania huba.');
    }
    return 'uploads/hub-software/' . $filename;
}

function hub_software_image_path(?string $path): ?string
{
    return is_string($path) && preg_match('#^uploads/hub-software/[a-f0-9]{32}\.(?:jpg|png|gif|webp)$#', $path)
        ? $path
        : null;
}

function delete_hub_software_icon(?string $path): void
{
    $path = hub_software_image_path($path);
    if ($path !== null) {
        $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        if (is_file($file) && !unlink($file)) {
            error_log('Hublist could not remove hub software icon: ' . $path);
        }
    }
}

function delete_hub_ping_review_events(PDO $pdo, int $hubId): void
{
    $endpoints = $pdo->prepare(
        'SELECT host,port FROM hubs WHERE id=?
         UNION
         SELECT endpoint.host,endpoint.port FROM hub_endpoints endpoint
         WHERE endpoint.hub_id=?'
    );
    $endpoints->execute([$hubId, $hubId]);
    $hubEndpoints = $endpoints->fetchAll();
    $deleteWebsiteEvents = $pdo->prepare('DELETE FROM website_quick_ping_events WHERE hub_id=?');
    $deleteWebsiteEvents->execute([$hubId]);
    $deleteAdminEventsByHub = $pdo->prepare('DELETE FROM admin_quick_ping_events WHERE hub_id=?');
    $deleteAdminEventsByHub->execute([$hubId]);

    $deleteLegacyAdminEvents = $pdo->prepare(
        'DELETE FROM admin_quick_ping_events
         WHERE LOWER(TRIM(TRAILING \'.\' FROM TRIM(host)))
             =LOWER(TRIM(TRAILING \'.\' FROM TRIM(?)))
           AND port=?'
    );
    foreach ($hubEndpoints as $endpoint) {
        $deleteLegacyAdminEvents->execute([(string) $endpoint['host'], (int) $endpoint['port']]);
    }
}

function upload_catalog_file(string $field): ?array
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || !isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ((int) $file['error'] !== UPLOAD_ERR_OK || !isset($file['tmp_name'], $file['size'], $file['name'])
        || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Nie udało się odebrać pliku. Sprawdź limity uploadu PHP i spróbuj ponownie.');
    }
    $size = (int) $file['size'];
    if ($size < 1 || $size > 100 * 1024 * 1024) {
        throw new InvalidArgumentException('Plik musi mieć maksymalnie 100 MB.');
    }
    $originalName = basename(str_replace('\\', '/', (string) $file['name']));
    if ($originalName === '' || strlen($originalName) > 255 || preg_match('/[\x00-\x1F\x7F]/', $originalName)) {
        throw new InvalidArgumentException('Nieprawidłowa nazwa pliku.');
    }
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($extension, ['zip', '7z', 'exe', 'msi', 'dmg', 'appimage'], true)) {
        throw new InvalidArgumentException('Dozwolone formaty plików: ZIP, 7z, EXE, MSI, DMG i AppImage.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowedMimes = [
        'application/zip', 'application/x-zip', 'application/x-zip-compressed',
        'application/x-7z-compressed', 'application/vnd.microsoft.portable-executable',
        'application/x-dosexec', 'application/x-msi', 'application/x-ole-storage',
        'application/x-apple-diskimage', 'application/octet-stream',
    ];
    if (!is_string($mime) || !in_array($mime, $allowedMimes, true)) {
        throw new InvalidArgumentException('Typ pliku nie odpowiada dozwolonemu formatowi instalatora lub archiwum.');
    }
    $directory = download_storage_directory();
    $key = bin2hex(random_bytes(16));
    $storedPath = $directory . DIRECTORY_SEPARATOR . $key . '.blob';
    if (!move_uploaded_file($file['tmp_name'], $storedPath)) {
        throw new RuntimeException('Nie można bezpiecznie zapisać przesłanego pliku.');
    }
    $hash = hash_file('sha256', $storedPath);
    if (!is_string($hash)) {
        @unlink($storedPath);
        throw new RuntimeException('Nie można obliczyć sumy kontrolnej pliku.');
    }
    return ['key' => $key, 'name' => $originalName, 'size' => $size, 'sha256' => $hash];
}

function delete_catalog_file(?string $key): void
{
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/', $key)) {
        return;
    }
    $path = download_storage_directory() . DIRECTORY_SEPARATOR . $key . '.blob';
    if (is_file($path) && !is_link($path) && !unlink($path)) {
        error_log('Hublist could not remove private catalog file: ' . $key);
    }
}

function member_avatar_storage_directory(): string
{
    $parent = realpath(dirname(__DIR__));
    $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($parent === false || $documentRoot === false) {
        throw new RuntimeException('Nie można ustalić prywatnej lokalizacji awatarów poza katalogiem strony.');
    }
    $parentKey = rtrim(str_replace('\\', '/', $parent), '/');
    $rootKey = rtrim(str_replace('\\', '/', $documentRoot), '/');
    if (PHP_OS_FAMILY === 'Windows') {
        $parentKey = strtolower($parentKey);
        $rootKey = strtolower($rootKey);
    }
    if ($parentKey === $rootKey || str_starts_with($parentKey . '/', $rootKey . '/')) {
        throw new RuntimeException('Nie można zapisać awatarów w katalogu dostępnym publicznie.');
    }
    $directory = $parent . DIRECTORY_SEPARATOR . basename(__DIR__) . '-private-avatars';
    if (is_link($directory)) {
        throw new RuntimeException('Katalog prywatnych awatarów nie może być dowiązaniem symbolicznym.');
    }
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Nie można utworzyć prywatnego katalogu awatarów poza katalogiem strony.');
    }
    $realDirectory = realpath($directory);
    if ($realDirectory === false || dirname($realDirectory) !== realpath(dirname(__DIR__))) {
        throw new RuntimeException('Nieprawidłowa lokalizacja prywatnego katalogu awatarów.');
    }
    return $realDirectory;
}

function save_member_avatar_upload(string $field): ?string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || !isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ((int) $file['error'] !== UPLOAD_ERR_OK || !isset($file['tmp_name'], $file['size'])
        || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Nie udało się odebrać awatara. Wybierz obraz ponownie.');
    }
    if ((int) $file['size'] < 1 || (int) $file['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Awatar może mieć maksymalnie 2 MB.');
    }
    $imageInfo = @getimagesize($file['tmp_name']);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    if (!is_array($imageInfo) || !isset($extensions[$mime])
        || $imageInfo[0] < 1 || $imageInfo[1] < 1 || $imageInfo[0] > 1000 || $imageInfo[1] > 1000) {
        throw new InvalidArgumentException('Wybierz obraz PNG, JPG, GIF lub WebP o wymiarach do 1000 × 1000 pikseli.');
    }
    $directory = member_avatar_storage_directory();
    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($file['tmp_name'], $directory . DIRECTORY_SEPARATOR . $filename)) {
        throw new RuntimeException('Nie można zapisać awatara.');
    }
    return 'uploads/avatars/' . $filename;
}

function member_avatar_path(?string $path): ?string
{
    return is_string($path) && preg_match('#^uploads/avatars/[a-f0-9]{32}\.(?:jpg|png|gif|webp)$#', $path)
        ? $path
        : null;
}

function member_avatar_file(?string $path): ?string
{
    $path = member_avatar_path($path);
    if ($path === null) {
        return null;
    }
    $privateDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . basename(__DIR__) . '-private-avatars';
    $legacyDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'avatars';
    foreach ([$privateDirectory, $legacyDirectory] as $directory) {
        if (is_link($directory) || !is_dir($directory)) {
            continue;
        }
        $file = $directory . DIRECTORY_SEPARATOR . basename($path);
        if (is_file($file) && !is_link($file)) {
            return $file;
        }
    }
    return null;
}

function delete_member_avatar(?string $path): void
{
    $path = member_avatar_path($path);
    if ($path !== null) {
        $filename = basename($path);
        $privateDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . basename(__DIR__) . '-private-avatars';
        foreach ([$privateDirectory, __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'avatars'] as $directory) {
            if (is_link($directory)) {
                error_log('Hublist could not remove member avatar from a symbolic-link directory: ' . $path);
                continue;
            }
            $file = $directory . DIRECTORY_SEPARATOR . $filename;
            if (is_file($file) && !is_link($file) && !unlink($file)) {
                error_log('Hublist could not remove member avatar: ' . $path);
            }
        }
    }
}

function current_member(): ?array
{
    start_app_session();
    $id = filter_var($_SESSION['member_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        return null;
    }
    $lastActivity = filter_var($_SESSION['member_last_activity'] ?? null, FILTER_VALIDATE_INT);
    if ($lastActivity === false || $lastActivity === null || $lastActivity > time() || time() - $lastActivity > 1800) {
        unset($_SESSION['member_id'], $_SESSION['member_last_activity']);
        $_SESSION['member_flash'] = 'Sesja wygasła. Zaloguj się ponownie.';
        session_regenerate_id(true);
        return null;
    }
    $stmt = db()->prepare('SELECT id,email,username,display_name,status,role,avatar_path FROM users WHERE id=? LIMIT 1');
    $stmt->execute([$id]);
    $member = $stmt->fetch();
    if (!is_array($member)) {
        unset($_SESSION['member_id'], $_SESSION['member_last_activity']);
        session_regenerate_id(true);
        return null;
    }
    $_SESSION['member_last_activity'] = time();
    $impersonationTargetId = is_array($_SESSION['admin_impersonation'] ?? null)
        ? filter_var($_SESSION['admin_impersonation']['target_id'] ?? null, FILTER_VALIDATE_INT)
        : false;
    if ($impersonationTargetId === $id) {
        $_SESSION['admin_impersonation']['last_activity'] = time();
    }
    return $member;
}

function valid_member_username(string $username): bool
{
    return (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{2,31}$/', $username);
}

function require_approved_member(): array
{
    $member = current_member();
    if ($member === null) {
        redirect('login.php');
    }
    if ($member['status'] !== 'approved') {
        redirect('account.php');
    }
    return $member;
}

function member_status_label(string $status): string
{
    return match ($status) {
        'approved' => 'Zatwierdzone konto',
        'suspended' => 'Konto zawieszone',
        default => 'Oczekuje na zatwierdzenie',
    };
}

function delete_menu_image(?string $path): void
{
    if ($path !== null && preg_match('#^uploads/menu/[a-f0-9]{32}\.(?:jpg|png|gif|webp)$#', $path)) {
        $file = __DIR__ . '/' . $path;
        if (is_file($file) && !unlink($file)) {
            error_log('Hublist could not remove menu image: ' . $path);
        }
    }
}

function menu_image_path(?string $path): ?string
{
    return is_string($path) && preg_match('#^uploads/menu/[a-f0-9]{32}\.(?:jpg|png|gif|webp)$#', $path)
        ? $path
        : null;
}

function hub_software_icon_path(string $softwareName): ?string
{
    $softwareName = trim($softwareName);
    $softwareName = preg_replace('/\s*\(archiwalny\)$/iu', '', $softwareName) ?? $softwareName;
    $softwareName = preg_replace('/\s*\(uhub\)$/iu', '', $softwareName) ?? $softwareName;
    if (preg_match('/^ptokax(?:$|[\s\/_-]v?\d)/i', $softwareName) === 1) {
        return 'assets/software-icons/ptokax.ico';
    }
    if (preg_match('/^luadch(?:$|[\s\/_-]v?\d)/i', $softwareName) === 1) {
        return 'assets/software-icons/luadch.ico';
    }
    $icons = [
        '/^verlihub(?:$|[\s\/_-]v?\d)/iu' => 'verlihub.svg',
        '/^(?:µhub|uhub|adc-hub)(?:$|[\s\/_-]v?\d)/iu' => 'uhub.svg',
        '/^adch(?:\+\+|pp)(?:$|[\s\/_-]v?\d)/i' => 'adchpp.svg',
        '/^adchub(?:$|[\s\/_-]v?\d)/i' => 'adchub.svg',
        '/^admi[\s_-]*hub(?:$|[\s\/_-]v?\d)/i' => 'admihub.svg',
        '/^black[\s_-]*dc(?:$|[\s\/_-]v?\d)/i' => 'blackdc.svg',
        '/^dc[\s_-]*galaxy(?:[\s_-]*hub)?(?:$|[\s\/_-]v?\d)/i' => 'dcgalaxy.svg',
        '/^dch[\s_-]*pro(?:$|[\s\/_-]v?\d)/i' => 'dchpro.svg',
        '/^dev[\s_-]*(?:direct[\s_-]*connect|dc[\s_-]*hub)(?:$|[\s\/_-]v?\d)/i' => 'devdchub.svg',
        '/^digital[\s_-]*hub(?:$|[\s\/_-]v?\d)/i' => 'digitalhub.svg',
        '/^direct[\s_-]*connect[\s_-]*hub(?:$|[\s\/_-]v?\d)/i' => 'directconnecthub.svg',
        '/^dot[\s_-]*net[\s_-]*hub(?:$|[\s\/_-]v?\d)/i' => 'dotnethub.svg',
        '/^drakes[\s_-]*dcphantom(?:$|[\s\/_-]v?\d)/i' => 'dcphantom.svg',
        '/^dshub(?:$|[\s\/_-]v?\d)/i' => 'dshub.svg',
        '/^ynhub(?:$|[\s\/_-]v?\d)/i' => 'ynhub.svg',
        '/^yhub(?:$|[\s\/_-]v?\d)/i' => 'yhub.svg',
        '/^x[\s_-]?hub(?:$|[\s\/_-]v?\d)/i' => 'xhub.svg',
        '/^hexhub(?:$|[\s\/_-]v?\d)/i' => 'hexhub.svg',
        '/^lathack(?:$|[\s\/_-]v?\d)/i' => 'lathack.svg',
        '/^naaf(?:[\s_-]*dc)?[\s_-]*hub(?:$|[\s\/_-]v?\d)/i' => 'naafhub.svg',
        '/^nitro(?:[\s_-]*hub)?(?:$|[\s\/_-]v?\d)/i' => 'nitrohub.svg',
        '/^odch(?:[\s_-]*console)?(?:$|[\s\/_-]v?\d)/i' => 'odch.svg',
        '/^(?:open[\s_-]?dc(?:[\s_-]?hub)?|opendchub)(?:$|[\s\/_-]v?\d)/i' => 'opendchub.svg',
        '/^rdc(?:$|[\s\/_-]v?\d)/i' => 'rdc.svg',
        '/^sbsoft(?:[\s_-]*ea)?[\s_-]*hub(?:$|[\s\/_-]v?\d)/i' => 'sbsoft.svg',
        '/^sdch(?:$|[\s\/_-]v?\d)/i' => 'sdch.svg',
        '/^tamilhub(?:[\s_-]*server)?(?:$|[\s\/_-]v?\d)/i' => 'tamilhub.svg',
        '/^underground[\s_-]*dc[\s_-]*hub(?:$|[\s\/_-]v?\d)/i' => 'undergrounddc.svg',
        '/^v[\s_-]*hub(?:$|[\s\/_-]v?\d)/i' => 'vhub.svg',
        '/^xs[\s_-]*hub(?:$|[\s\/_-]v?\d)/i' => 'xshub.svg',
        '/^yabba(?:$|[\s\/_-]v?\d)/i' => 'yabba.svg',
        '/^yadch(?:$|[\s\/_-]v?\d)/i' => 'yadch.svg',
        '/^zpoc[\s_-]*room[\s_-]*server(?:$|[\s\/_-]v?\d)/i' => 'zpoc.svg',
        '/^zefir(?:[\'’]s)?[\s_-]*hubsoft(?:\+\+)?(?:$|[\s\/_-]v?\.?\d)/iu' => 'zefirhub.svg',
        '/^go[\s_-]?dcpp(?:$|[\s\/_-]v?\d)/i' => 'godcpp.svg',
        '/^py[\s_-]?dchub(?:$|[\s\/_-]v?\d)/i' => 'pydchub.svg',
        '/^php[\s_-]?dchub(?:$|[\s\/_-]v?\d)/i' => 'phpdchub.svg',
        '/^dchub[\s_-]?java(?:$|[\s\/_-]v?\d)/i' => 'dchubjava.svg',
        '/^luadch[\s_-]?ng(?:$|[\s\/_-]v?\d)/i' => 'luadch-ng.svg',
    ];
    foreach ($icons as $pattern => $icon) {
        if (preg_match($pattern, $softwareName) === 1) {
            return 'assets/software-icons/' . $icon;
        }
    }
    return null;
}

function valid_navigation_url(string $url): bool
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 500 || preg_match('/[\x00-\x20\x7F]/', $url)) {
        return false;
    }
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        return true;
    }
    if (preg_match('/^[A-Za-z0-9_-]+\.php(?:\?[A-Za-z0-9_=&.%+-]*)?$/', $url)) {
        return true;
    }
    if (preg_match('#^dchub://([a-z0-9.-]+)(?::([0-9]{1,5}))?$#i', $url, $matches)) {
        return filter_var($matches[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && (!isset($matches[2]) || (int) $matches[2] >= 1 && (int) $matches[2] <= 65535);
    }
    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
}

function valid_public_contact_url(string $url): bool
{
    if (strlen($url) > 500 || preg_match('/[\x00-\x20\x7F]/', $url)
        || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $parts = parse_url($url);
    return is_array($parts)
        && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && isset($parts['host'])
        && !isset($parts['user'])
        && !isset($parts['pass']);
}

function social_platforms(): array
{
    return [
        'github' => ['GitHub', 'github', 'github.com'],
        'facebook' => ['Facebook', 'facebook', 'facebook.com'],
        'instagram' => ['Instagram', 'instagram', 'instagram.com'],
        'youtube' => ['YouTube', 'youtube', 'youtube.com'],
        'linkedin' => ['LinkedIn', 'linkedin', 'linkedin.com'],
        'twitch' => ['Twitch', 'twitch', 'twitch.tv'],
        'vk' => ['VKontakte', 'users-round', 'vk.com'],
        'ok' => ['Odnoklassniki', 'users-round', 'ok.ru'],
        'telegram' => ['Telegram', 'send', 't.me'],
        'viber' => ['Viber', 'phone', 'viber.com'],
        'wykop' => ['Wykop', 'circle-dot', 'wykop.pl'],
        'gg' => ['GG', 'message-circle', 'gg.pl'],
        'onet' => ['Onet', 'circle', 'onet.pl'],
        'wp' => ['WP', 'circle', 'wp.pl'],
        'polczat' => ['Polczat', 'message-circle', 'polczat.pl'],
        'kik' => ['Kik', 'message-circle', 'kik.com'],
        'discord' => ['Discord', 'message-circle', 'discord.com'],
        'teamspeak' => ['TeamSpeak 3', 'headphones', 'ts3server'],
        'tiktok' => ['TikTok', 'music-2', 'tiktok.com'],
        'wikipedia' => ['Wikipedia', 'book-open', 'wikipedia.org'],
        'sourceforge' => ['SourceForge', 'code', 'sourceforge.net'],
    ];
}

function valid_social_profile_url(string $url, string $domain): bool
{
    if ($domain === 'ts3server') {
        if (strlen($url) > 500 || preg_match('/[\x00-\x20\x7F]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'ts3server'
            || !isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) {
            return false;
        }
        $host = (string) $parts['host'];
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || (strlen($host) <= 253
                && preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/i', $host) === 1);
    }
    if (!valid_public_contact_url($url)) {
        return false;
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    return ($host === $domain || $host === 'www.' . $domain)
        && parse_url($url, PHP_URL_PORT) === null;
}

function upgrade_visitor_tracking(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS visitor_sessions (
        session_key CHAR(64) NOT NULL PRIMARY KEY,
        ip_address VARCHAR(45) NOT NULL,
        user_agent VARCHAR(500) NULL,
        member_id BIGINT UNSIGNED NULL,
        member_username VARCHAR(32) NULL,
        current_path VARCHAR(255) NOT NULL,
        first_seen DATETIME NOT NULL,
        last_seen DATETIME NOT NULL,
        INDEX idx_visitors_active (last_seen),
        INDEX idx_visitors_ip (ip_address)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS visitor_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        session_key CHAR(64) NOT NULL,
        ip_address VARCHAR(45) NOT NULL,
        user_agent VARCHAR(500) NULL,
        member_id BIGINT UNSIGNED NULL,
        member_username VARCHAR(32) NULL,
        path VARCHAR(255) NOT NULL,
        visited_at DATETIME NOT NULL,
        INDEX idx_visitor_history_date (visited_at),
        INDEX idx_visitor_history_ip_date (ip_address, visited_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS visitor_unique_pairs (
        fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM visitor_sessions LIKE 'user_agent'")->fetch()) {
        $pdo->exec('ALTER TABLE visitor_sessions ADD user_agent VARCHAR(500) NULL AFTER ip_address');
    }
    if (!$pdo->query("SHOW COLUMNS FROM visitor_history LIKE 'user_agent'")->fetch()) {
        $pdo->exec('ALTER TABLE visitor_history ADD user_agent VARCHAR(500) NULL AFTER ip_address');
    }
    foreach ([
        ['visitor_sessions', 'member_id', 'BIGINT UNSIGNED NULL AFTER user_agent'],
        ['visitor_sessions', 'member_username', 'VARCHAR(32) NULL AFTER member_id'],
        ['visitor_history', 'member_id', 'BIGINT UNSIGNED NULL AFTER user_agent'],
        ['visitor_history', 'member_username', 'VARCHAR(32) NULL AFTER member_id'],
    ] as [$table, $column, $definition]) {
        if (!$pdo->query("SHOW COLUMNS FROM {$table} LIKE '{$column}'")->fetch()) {
            $pdo->exec("ALTER TABLE {$table} ADD {$column} {$definition}");
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS ip_bans (
        ip_address VARCHAR(45) NOT NULL PRIMARY KEY,
        reason VARCHAR(255) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        INDEX idx_ip_bans_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $legacyPairsCleaned = $pdo->query(
        "SELECT setting_value FROM app_settings WHERE setting_key='visitor_unique_pairs_cleanup_v1'"
    )->fetchColumn();
    if ($legacyPairsCleaned !== '1') {
        $pdo->exec('DELETE FROM visitor_unique_pairs');
        $markCleanup = $pdo->prepare(
            "INSERT INTO app_settings (setting_key,setting_value)
             VALUES ('visitor_unique_pairs_cleanup_v1','1')
             ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)"
        );
        $markCleanup->execute();
    }
}

function visitor_request_path(): string
{
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $path = is_string($path) && str_starts_with($path, '/') ? $path : '/';
    $path = preg_replace('/[\x00-\x20\x7F]/', '', $path) ?? '/';
    $path = preg_replace_callback('/[^\x21-\x7E]/', static fn(array $match): string => rawurlencode($match[0]), $path) ?? '/';
    $parts = [];
    foreach (['id', 'page'] as $key) {
        $value = filter_var(is_string($_GET[$key] ?? null) ? $_GET[$key] : '', FILTER_VALIDATE_INT);
        if ($value !== false && $value > 0) {
            $parts[$key] = (string) $value;
        }
    }
    $category = is_string($_GET['category'] ?? null) ? $_GET['category'] : '';
    if (preg_match('/^[a-z0-9_-]{1,24}$/', $category)) {
        $parts['category'] = $category;
    }
    if ($parts !== []) {
        $path .= '?' . http_build_query($parts);
    }
    return substr($path, 0, 255);
}

function normalize_ip_address(string $ip): ?string
{
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return null;
    }
    $packed = inet_pton($ip);
    if ($packed === false) {
        return null;
    }
    $normalized = inet_ntop($packed);
    return $normalized === false ? null : $normalized;
}

function enforce_ip_ban(PDO $pdo): void
{
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($script, ['admin.php', 'setup.php'], true) || PHP_SAPI === 'cli') {
        return;
    }
    $ip = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($ip === null) {
        return;
    }
    $ban = $pdo->prepare('SELECT 1 FROM ip_bans WHERE ip_address=? LIMIT 1');
    $ban->execute([$ip]);
    if ($ban->fetchColumn()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="pl"><meta charset="utf-8"><title>Dostęp zablokowany</title>'
            . '<p>Dostęp do serwisu z tego adresu IP został zablokowany.</p></html>';
        exit;
    }
}

function track_visitor_request(): void
{
    static $tracked = false;
    if ($tracked || !visitor_analytics_consent()) {
        return;
    }
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    if ($script === 'admin.php' || $script === 'setup.php' || PHP_SAPI === 'cli'
        || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        return;
    }

    $ip = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($ip === null) {
        return;
    }

    $pdo = db();
    start_app_session();
    $sessionKey = hash_hmac('sha256', session_id(), app_secret());
    $path = visitor_request_path();
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
    $userAgent = $userAgent !== '' ? $userAgent : null;
    $now = gmdate('Y-m-d H:i:s');
    $member = current_member();
    $memberId = is_array($member) ? (int) $member['id'] : null;
    $memberUsername = is_array($member) ? (string) $member['username'] : null;
    $session = $pdo->prepare(
        'INSERT INTO visitor_sessions
         (session_key,ip_address,user_agent,member_id,member_username,current_path,first_seen,last_seen)
         VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE ip_address=VALUES(ip_address),
         user_agent=VALUES(user_agent),member_id=VALUES(member_id),member_username=VALUES(member_username),
         current_path=VALUES(current_path),last_seen=VALUES(last_seen)'
    );
    $session->execute([$sessionKey, $ip, $userAgent, $memberId, $memberUsername, $path, $now, $now]);
    $year = substr($now, 0, 4);
    $yearSetting = 'visitor_views_year_' . $year;
    $annualInit = $pdo->prepare('INSERT INTO app_settings (setting_key,setting_value)
        SELECT ?, CAST(COUNT(*) AS CHAR) FROM visitor_history WHERE visited_at>=? AND visited_at<?
        ON DUPLICATE KEY UPDATE setting_value=setting_value');
    $annualInit->execute([$yearSetting, $year . '-01-01 00:00:00', ((int) $year + 1) . '-01-01 00:00:00']);
    $history = $pdo->prepare(
        'INSERT INTO visitor_history
         (session_key,ip_address,user_agent,member_id,member_username,path,visited_at)
         VALUES (?,?,?,?,?,?,?)'
    );
    $history->execute([$sessionKey, $ip, $userAgent, $memberId, $memberUsername, $path, $now]);
    $annualIncrement = $pdo->prepare('UPDATE app_settings SET setting_value=CAST(setting_value AS UNSIGNED)+1 WHERE setting_key=?');
    $annualIncrement->execute([$yearSetting]);
    $tracked = true;

    $cleanup = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='visitor_cleanup_at'")->fetchColumn();
    if (!is_string($cleanup) || strtotime($cleanup . ' UTC') < time() - 86400) {
        $pdo->exec('DELETE FROM visitor_history WHERE visited_at < UTC_TIMESTAMP() - INTERVAL 365 DAY');
        $pdo->exec('DELETE FROM visitor_sessions WHERE last_seen < UTC_TIMESTAMP() - INTERVAL 30 DAY');
        $saveCleanup = $pdo->prepare("INSERT INTO app_settings (setting_key,setting_value) VALUES ('visitor_cleanup_at',?)
            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        $saveCleanup->execute([$now]);
    }
}

function visitor_analytics_consent(): bool
{
    if (!site_cookie_consent_accepted()) {
        return false;
    }
    $settings = site_settings();
    return ($settings['cookie_banner_enabled'] ?? '1') === '1'
        && ($settings['cookie_analytics_enabled'] ?? '1') === '1';
}

function visitor_browser_label(?string $userAgent): string
{
    if ($userAgent === null || trim($userAgent) === '') {
        return 'Nieznana przeglądarka';
    }
    $browser = match (true) {
        preg_match('/Edg(?:e|A|iOS)?\//i', $userAgent) === 1 => 'Microsoft Edge',
        preg_match('/SamsungBrowser\//i', $userAgent) === 1 => 'Samsung Internet',
        preg_match('/OPR\//i', $userAgent) === 1 => 'Opera',
        preg_match('/Firefox\/|FxiOS\//i', $userAgent) === 1 => 'Firefox',
        preg_match('/Chrome\/|CriOS\//i', $userAgent) === 1 => 'Chrome',
        preg_match('/Safari\//i', $userAgent) === 1 => 'Safari',
        preg_match('/MSIE|Trident\//i', $userAgent) === 1 => 'Internet Explorer',
        default => 'Inna przeglądarka',
    };
    $platform = match (true) {
        preg_match('/Windows/i', $userAgent) === 1 => 'Windows',
        preg_match('/Android/i', $userAgent) === 1 => 'Android',
        preg_match('/iPhone|iPad|iPod/i', $userAgent) === 1 => 'iOS',
        preg_match('/Macintosh|Mac OS X/i', $userAgent) === 1 => 'macOS',
        preg_match('/Linux/i', $userAgent) === 1 => 'Linux',
        default => '',
    };
    return $platform !== '' ? $browser . ' / ' . $platform : $browser;
}

function upgrade_hub_details(PDO $pdo): void
{
    static $checked = false;
    if ($checked || !$pdo->query("SHOW TABLES LIKE 'hubs'")->fetchColumn()) {
        return;
    }
    $checked = true;
    $columns = [
        'local_only' => "ALTER TABLE hubs ADD local_only TINYINT(1) NOT NULL DEFAULT 0",
        'protocol_probe_enabled' => "ALTER TABLE hubs ADD protocol_probe_enabled TINYINT(1) NOT NULL DEFAULT 0",
        'hub_extra_port' => "ALTER TABLE hubs ADD hub_extra_port SMALLINT UNSIGNED NULL",
        'icon_url' => "ALTER TABLE hubs ADD icon_url VARCHAR(500) NULL",
        'software_icon_path' => "ALTER TABLE hubs ADD software_icon_path VARCHAR(255) NULL",
        'country_source' => "ALTER TABLE hubs ADD country_source VARCHAR(12) NULL",
        'country_ip' => "ALTER TABLE hubs ADD country_ip VARCHAR(45) NULL",
        'submission_source' => "ALTER TABLE hubs ADD submission_source VARCHAR(24) NOT NULL DEFAULT 'unknown'",
        'last_ping_source' => "ALTER TABLE hubs ADD last_ping_source VARCHAR(24) NULL",
        'website_quick_ping_at' => "ALTER TABLE hubs ADD website_quick_ping_at DATETIME NULL",
        'social_links_json' => "ALTER TABLE hubs ADD social_links_json TEXT NULL",
        'owner_token_hash' => "ALTER TABLE hubs ADD owner_token_hash CHAR(64) NULL",
        'owner_ping_at' => "ALTER TABLE hubs ADD owner_ping_at DATETIME NULL",
        'hub_max_users' => "ALTER TABLE hubs ADD hub_max_users INT UNSIGNED NULL",
        'hub_min_share' => "ALTER TABLE hubs ADD hub_min_share BIGINT UNSIGNED NULL",
        'hub_min_slots' => "ALTER TABLE hubs ADD hub_min_slots SMALLINT UNSIGNED NULL",
        'hub_max_hubs' => "ALTER TABLE hubs ADD hub_max_hubs VARCHAR(11) NULL",
        'hub_server_version' => "ALTER TABLE hubs ADD hub_server_version VARCHAR(80) NULL",
        'hub_owner' => "ALTER TABLE hubs ADD hub_owner VARCHAR(150) NULL",
        'hub_category' => "ALTER TABLE hubs ADD hub_category MEDIUMTEXT NULL",
        'hub_encoding' => "ALTER TABLE hubs ADD hub_encoding VARCHAR(40) NULL",
        'hub_advertised_host' => "ALTER TABLE hubs ADD hub_advertised_host VARCHAR(253) NULL",
        'operators_online' => "ALTER TABLE hubs ADD operators_online INT UNSIGNED NULL",
        'hub_logo_url' => "ALTER TABLE hubs ADD hub_logo_url VARCHAR(500) NULL",
        'hub_server_description' => "ALTER TABLE hubs ADD hub_server_description MEDIUMTEXT NULL",
        'hub_info_manual' => "ALTER TABLE hubs ADD hub_info_manual TINYINT(1) NOT NULL DEFAULT 0",
        'tls_trusted_fingerprint' => "ALTER TABLE hubs ADD tls_trusted_fingerprint CHAR(64) NULL",
        'pinger_nick' => "ALTER TABLE hubs ADD pinger_nick VARCHAR(32) NULL",
    ];
    foreach ($columns as $name => $statement) {
        if (!$pdo->query("SHOW COLUMNS FROM hubs LIKE " . $pdo->quote($name))->fetch()) {
            $pdo->exec($statement);
        }
    }
    $descriptionType = $pdo->query("SHOW COLUMNS FROM hubs LIKE 'description'")->fetch();
    if (is_array($descriptionType) && strtoupper((string) $descriptionType['Type']) === 'text') {
        $pdo->exec('ALTER TABLE hubs MODIFY description MEDIUMTEXT NULL');
    }
    $serverDescriptionType = $pdo->query("SHOW COLUMNS FROM hubs LIKE 'hub_server_description'")->fetch();
    if (is_array($serverDescriptionType) && strtoupper((string) $serverDescriptionType['Type']) === 'text') {
        $pdo->exec('ALTER TABLE hubs MODIFY hub_server_description MEDIUMTEXT NULL');
    }
    $hubCategoryType = $pdo->query("SHOW COLUMNS FROM hubs LIKE 'hub_category'")->fetch();
    if (is_array($hubCategoryType) && strtoupper((string) $hubCategoryType['Type']) !== 'mediumtext') {
        $pdo->exec('ALTER TABLE hubs MODIFY hub_category MEDIUMTEXT NULL');
    }
    if ($pdo->query("SHOW TABLES LIKE 'ping_history'")->fetchColumn()
        && !$pdo->query("SHOW COLUMNS FROM ping_history LIKE 'shared_bytes'")->fetch()) {
        $pdo->exec('ALTER TABLE ping_history ADD shared_bytes BIGINT UNSIGNED NULL AFTER online_users');
    }
    if ($pdo->query("SHOW TABLES LIKE 'ping_history'")->fetchColumn()
        && !$pdo->query("SHOW COLUMNS FROM ping_history LIKE 'operators_online'")->fetch()) {
        $pdo->exec('ALTER TABLE ping_history ADD operators_online INT UNSIGNED NULL AFTER shared_bytes');
    }
    if ($pdo->query("SHOW TABLES LIKE 'ping_history'")->fetchColumn()
        && !$pdo->query("SHOW INDEX FROM ping_history WHERE Key_name='idx_ping_history_checked_at'")->fetch()) {
        $pdo->exec('ALTER TABLE ping_history ADD INDEX idx_ping_history_checked_at (checked_at)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS hub_endpoints (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        hub_id BIGINT UNSIGNED NOT NULL,
        protocol VARCHAR(8) NOT NULL,
        host VARCHAR(253) NOT NULL,
        port SMALLINT UNSIGNED NOT NULL,
        sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        source VARCHAR(16) NOT NULL DEFAULT 'manual',
        UNIQUE KEY uq_hub_endpoint (hub_id,protocol,host,port),
        INDEX idx_hub_endpoints_hub (hub_id,sort_order,id),
        CONSTRAINT fk_hub_endpoints_hub FOREIGN KEY (hub_id) REFERENCES hubs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM hub_endpoints LIKE 'source'")->fetch()) {
        $pdo->exec("ALTER TABLE hub_endpoints ADD source VARCHAR(16) NOT NULL DEFAULT 'manual'");
    }
    $pdo->exec("INSERT IGNORE INTO hub_endpoints (hub_id,protocol,host,port)
        SELECT id,protocol,host,port FROM hubs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hub_endpoint_checks (
        hub_id BIGINT UNSIGNED NOT NULL,
        protocol VARCHAR(8) NOT NULL,
        host VARCHAR(253) NOT NULL,
        port SMALLINT UNSIGNED NOT NULL,
        status VARCHAR(32) NOT NULL,
        error VARCHAR(255) NULL,
        ping_ms INT UNSIGNED NULL,
        tls_protocol VARCHAR(32) NULL,
        tls_cert_valid TINYINT(1) NULL,
        tls_cert_expires DATETIME NULL,
        tls_cert_issuer VARCHAR(255) NULL,
        tls_fingerprint CHAR(64) NULL,
        checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (hub_id,protocol,host,port),
        INDEX idx_endpoint_checks_checked (hub_id,checked_at),
        CONSTRAINT fk_endpoint_checks_hub FOREIGN KEY (hub_id) REFERENCES hubs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function download_categories(): array
{
    $categories = [];
    foreach (download_category_details() as $category) {
        $categories[$category['category_key']] = $category['name'];
    }
    return $categories;
}

function download_category_details(): array
{
    return db()->query('SELECT category_key,name,description,sort_order FROM download_categories ORDER BY sort_order,name')->fetchAll();
}

function safe_download_url(string $url): bool
{
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && ($scheme === 'https' || ($scheme === 'http' && $host === 'www.ptokax.org'));
}

function upgrade_observed_client_downloads(PDO $pdo): void
{
    $marker = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='catalog_dc_clients_v1'")->fetchColumn();
    if ($marker !== false) {
        return;
    }

    $searchUrl = 'https://www.softpedia.com/dyn-search.php?search_term=';
    $items = [
        ['Shareaza', 'https://sourceforge.net/projects/shareaza/', 'Klient Direct Connect i P2P. Źródło projektu na SourceForge; sprawdź dostępność i aktualność plików przed instalacją.', 'Windows'],
        ['CZDC', 'https://www.softpedia.com/get/Internet/File-Sharing/CZDC.shtml', 'Klient Direct Connect. Link prowadzi do strony Softpedia, nie do niezależnie zweryfikowanego instalatora.', 'Windows'],
        ['CommunityDC++', $searchUrl . 'CommunityDC%2B%2B', 'Nazwa zaobserwowana w statystykach. Nie potwierdzono oficjalnej strony ani instalatora; link prowadzi do wyszukiwania Softpedia.', 'Nieustalona'],
        ['DDD++', $searchUrl . 'DDD%2B%2B', 'Nazwa zaobserwowana w statystykach. Nie potwierdzono oficjalnej strony ani instalatora; link prowadzi do wyszukiwania Softpedia.', 'Nieustalona'],
        ['TigerDC++', $searchUrl . 'TigerDC%2B%2B', 'Nazwa zaobserwowana w statystykach. Nie potwierdzono oficjalnej strony ani instalatora; link prowadzi do wyszukiwania Softpedia.', 'Nieustalona'],
        ['ADC++', $searchUrl . 'ADC%2B%2B', 'Nazwa zaobserwowana w statystykach. Nie potwierdzono oficjalnej strony ani instalatora; link prowadzi do wyszukiwania Softpedia.', 'Nieustalona'],
        ['DCGPT', $searchUrl . 'DCGPT', 'Nazwa zaobserwowana w statystykach. Nie potwierdzono oficjalnej strony ani instalatora; link prowadzi do wyszukiwania Softpedia.', 'Nieustalona'],
    ];
    $find = $pdo->prepare("SELECT id FROM downloads WHERE category='client' AND name=? LIMIT 1");
    $insert = $pdo->prepare("INSERT INTO downloads (category,name,website,description,platform) VALUES ('client',?,?,?,?)");
    foreach ($items as [$name, $website, $description, $platform]) {
        $find->execute([$name]);
        if ($find->fetchColumn() === false) {
            $insert->execute([$name, $website, $description, $platform]);
        }
    }
    $pdo->exec("INSERT IGNORE INTO app_settings (setting_key,setting_value) VALUES ('catalog_dc_clients_v1','1')");
}

function upgrade_download_catalog(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    if (!$pdo->query("SHOW TABLES LIKE 'app_settings'")->fetchColumn()
        || !$pdo->query("SHOW TABLES LIKE 'downloads'")->fetchColumn()) {
        return;
    }
    $checked = true;

    $column = $pdo->query("SHOW COLUMNS FROM downloads LIKE 'category'")->fetch();
    if (is_array($column) && str_starts_with(strtolower((string) $column['Type']), 'enum(')) {
        $pdo->exec("ALTER TABLE downloads MODIFY category VARCHAR(24) NOT NULL DEFAULT 'client'");
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS download_categories (
        category_key VARCHAR(24) NOT NULL PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        description TEXT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $countColumn = $pdo->query("SHOW COLUMNS FROM downloads LIKE 'download_count'")->fetch();
    if (!is_array($countColumn)) {
        $pdo->exec('ALTER TABLE downloads ADD download_count BIGINT UNSIGNED NOT NULL DEFAULT 0');
    }
    $seedCategories = [
        ['server', 'Serwery hubów', 'Oprogramowanie do uruchamiania serwerów Direct Connect.', 10],
        ['client', 'Klienci Direct Connect', 'Klienty do łączenia się z hubami Direct Connect.', 20],
        ['script', 'Skrypty Lua i dodatki', 'Skrypty, rozszerzenia i dodatki do klientów oraz serwerów.', 30],
        ['other', 'Inne narzędzia', 'Pozostałe narzędzia związane z Direct Connect.', 40],
    ];
    $seedCategory = $pdo->prepare('INSERT IGNORE INTO download_categories (category_key,name,description,sort_order) VALUES (?,?,?,?)');
    foreach ($seedCategories as $seed) {
        $seedCategory->execute($seed);
    }

    $marker = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='catalog_categories_v6'")->fetchColumn();
    if ($marker !== false) {
        upgrade_observed_client_downloads($pdo);
        upgrade_softpedia_dc_client_catalog($pdo);
        return;
    }

    $items = [
        ['client', 'AirDC++', 'https://github.com/airdcpp/airdcpp-windows/releases', 'Oficjalne wydania klienta AirDC++ dla Windows 10 i 11. Klient webowy jest dostępny na stronie projektu.', 'Windows, Linux przez klient webowy'],
        ['client', 'DC++', 'https://dcpp.net/download', 'Klient Direct Connect dla systemu Windows.', 'Windows'],
        ['client', 'EiskaltDC++', 'https://github.com/eiskaltdcpp/eiskaltdcpp/releases', 'Otwartoźródłowy klient Direct Connect z wydaniami i kodem źródłowym.', 'Linux, Windows, macOS'],
        ['client', 'FlylinkDC++ (repozytorium społeczności)', 'https://github.com/pavel-pimenov/flylinkdc-r6xx', 'Społecznościowe repozytorium kodu klienta FlylinkDC++. Sprawdź instrukcje kompilacji i dostępność wydań.', 'Windows'],
        ['client', 'Jucy', 'https://github.com/Quicksilver666/jucy', 'Klient Direct Connect oparty na Javie; repozytorium społecznościowe, sprawdź zgodność i wydania.', 'Java, wiele systemów'],
        ['client', 'ShakesPeer', 'https://github.com/rufuscoder/Shakespeer', 'Wieloplatformowy klient Direct Connect z repozytorium społecznościowym. Sprawdź dostępność wydań i wymagania systemowe.', 'Wiele platform'],
        ['client', 'ncdc', 'https://dev.yorhel.nl/ncdc', 'Lekki klient Direct Connect z interfejsem tekstowym; obsługuje ADC i NMDC. Projekt jest utrzymywany pasywnie.', 'Linux, BSD, macOS, Android'],
        ['client', 'ApexDC++ (wersja archiwalna)', 'https://sourceforge.net/projects/apexdc/', 'Klasyczny klient Direct Connect oparty na DC++ i StrongDC++. Projekt archiwalny; sprawdź zgodność z aktualnym Windows i skanuj pobrane pliki.', 'Windows, archiwalny'],
        ['client', 'TorrentDC++ (archiwalny)', 'https://sourceforge.net/projects/p2ptorrentdc/', 'Historyczny klient Windows obsługujący Direct Connect, ADC i BitTorrent. Przed użyciem sprawdź dostępność oraz bezpieczeństwo plików projektu.', 'Windows, archiwalny'],
        ['client', 'FearDC', 'https://github.com/RoLex/feardc', 'Fork klienta DC++ z obsługą TLS dla NMDC; repozytorium zawiera kod i informacje o wydaniach.', 'Windows'],
        ['client', 'StrongDC++ (projekt historyczny)', 'https://en.wikipedia.org/wiki/DC%2B%2B', 'Historyczny klient i baza dla wielu forków DC++. Link prowadzi do przeglądu klientów; nie wskazuje zweryfikowanego instalatora.', 'Windows, archiwalny'],
        ['client', 'Open Direct Connect (klient historyczny)', 'https://en.wikipedia.org/wiki/Direct_Connect_(protocol)', 'Historyczny klient Direct Connect, niekompletny i nieutrzymywany. Link prowadzi do opisu protokołu; nie znaleziono zweryfikowanego, bezpiecznego wydania do pobrania.', 'Archiwalny'],
        ['server', 'Verlihub', 'https://github.com/Verlihub/verlihub/releases', 'Serwer hubów NMDC dla systemu Linux; obsługuje rozszerzenia Lua i Python.', 'Linux'],
        ['server', 'Verlihub — kod i dokumentacja', 'https://github.com/Verlihub/verlihub', 'Oficjalne repozytorium serwera, dokumentacja, wtyczki i skrypty.', 'Linux'],
        ['server', 'ADCH++', 'https://sourceforge.net/projects/adchpp/files/', 'Serwer hubów ADC; archiwum wydań SourceForge. Sprawdź aktualność, zgodność i system operacyjny przed instalacją.', 'Linux, Windows'],
        ['server', 'µHub (uhub)', 'https://github.com/janvidar/uhub', 'Lekki, wysokowydajny serwer hubów ADC z otwartym kodem źródłowym.', 'Linux, Unix'],
        ['server', 'Luadch', 'https://github.com/luadch/luadch', 'Serwer hubów ADC napisany w Lua; sprawdź wymagania i aktualność projektu przed wdrożeniem.', 'Linux, Unix'],
        ['server', 'Luadch-ng', 'https://github.com/luadch-ng/luadch-ng', 'Nowszy, rozwijany fork serwera Luadch dla ADC/ADCS. Sprawdź dokumentację i wymagania projektu.', 'Windows, Linux'],
        ['server', 'go-dcpp', 'https://github.com/direct-connect/go-dcpp', 'Hybrydowy serwer Direct Connect napisany w Go.', 'Windows, Linux'],
        ['server', 'YnHub (archiwalny)', 'https://portableapps.com/node/25130', 'Serwer hubów DC++ dla Windows. Rozwój zakończono w 2008 r.; strona zawiera historyczny opis, nie zweryfikowany instalator.', 'Windows, archiwalny'],
        ['server', 'ADCHub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: adchub-0.3-beta-release.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Admi Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: admihub-v0.028a.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Black DC (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: bdch-v0.20-alpha1-R0.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'DC Galaxy Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: DC-Galaxy.pr-0.6.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'DCH Pro (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: dchpro_0.0.0.4-alpha.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Dev Direct Connect (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: DDCH_svn292fixed_mod_by_sonickillu.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Digital Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: digitalhub-2.0.7.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Direct Connect Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: dchubsetup-20.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Dot Net Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: Dot-Net-Hub-1.0-beta.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Drakes DcPhantom (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: Phantom.Alpha.4.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'DSHub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: DSHub-Windows-Installer-Theta-RC4.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, Windows'],
        ['server', 'HexHub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: HeXHub_EN_5.01hFirewall1.08.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'LatHack (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: lathack_dc_hub_v0.5a.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'NAAF DC Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: naaf0.7.25.tar.tar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Nitro (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: Nitro_Hub_build_0.8.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'ODCH Console (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: ODCHSetup-0.4.2.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Open DC (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: opendchub-0.7.15.tar.gz. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, Unix/Linux'],
        ['server', 'RDC (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: RDCSetup-2.4.1.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'SBSoft EA Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: sbsoft-ea_hub.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'SDCH (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: SDCH0342.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'TamilHub Server (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: tamilhub_server_v1.0.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Underground DC Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: undergrounddc-hub.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'V-HuB (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: v-hub_1.0.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'X-Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: xHub_v0.2.5.6.tar.gz. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, Unix/Linux'],
        ['server', 'XS Hub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: xshub-r5.5.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Yabba (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: yabba0.9.72.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Yadch (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: yadch0.95.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'YHub (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: yhub388t1_ita_by_PeppezZ.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Zefir HUBsoft++ (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: zhpp.0.4.siberia.rar. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'ZpoC Room Server (archiwalny)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Historyczny hubsoft z listy cstrike.ro; wskazane archiwum: zpoc_room_server1.4.124.zip. Stara wersja, pobieranie i bezpieczeństwo niezweryfikowane.', 'Archiwalny, platforma niezweryfikowana'],
        ['server', 'Aquila DC (nazwa historyczna, niezweryfikowana)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Nazwa podana przez administratora jako historyczny hubsoft. Nie znaleziono potwierdzonego wpisu ani pliku na wskazanej liście.', 'Archiwalny, wydanie niezweryfikowane'],
        ['server', 'Verigio — Virtual Network Hub (nazwa historyczna, niezweryfikowana)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Nazwa podana przez administratora jako historyczny hubsoft. Nie znaleziono potwierdzonego wpisu ani pliku na wskazanej liście.', 'Archiwalny, wydanie niezweryfikowane'],
        ['server', 'Hub-Link (nazwa historyczna, niezweryfikowana)', 'https://www.cstrike.ro/download_dchub_servers.php', 'Nazwa podana przez administratora jako historyczny hubsoft. Nie znaleziono potwierdzonego wpisu ani pliku na wskazanej liście.', 'Archiwalny, wydanie niezweryfikowane'],
        ['other', 'Octopus DC-Linker (łączenie hubów)', 'https://github.com/burek/Octopus-DC-Linker', 'Narzędzie NMDC napisane w PHP do łączenia kilku hubów w jedną sieć; to linker, a nie samodzielny hubsoft.', 'PHP'],
        ['server', 'PtokaX', 'http://www.ptokax.org/', 'Serwer hubów NMDC z obsługą Lua. Oficjalna strona jest dostępna przez HTTP; sprawdź plik i źródło przed instalacją.', 'Windows, Linux'],
        ['script', 'Skrypty Lua do PtokaX — jasmucrai', 'https://github.com/jasmucrai/ptokax-scripts', 'Archiwum społecznościowe z katalogami dla Lua 5.0.2 i 5.1. Stare skrypty mogą nie działać z aktualnym hubsoftem; sprawdź licencję i kod.', 'Lua 5.0/5.1, PtokaX'],
        ['script', 'Skrypty Lua do PtokaX — vy_scripts', 'https://github.com/vyvl/vy_scripts', 'Zestaw skryptów Lua do PtokaX. Sprawdź wymagania wersji, licencję i kod przed instalacją.', 'Lua, PtokaX'],
        ['script', 'Lua do EiskaltDC++', 'https://github.com/eiskaltdcpp/eiskaltdcpp/tree/master/data/luascripts', 'Skrypty dostarczane z klientem EiskaltDC++; zgodność zależy od wersji klienta.', 'Lua, EiskaltDC++'],
        ['script', 'Wtyczka Lua dla Verlihub', 'https://github.com/Verlihub/verlihub/tree/master/plugins/lua', 'Kod wtyczki Lua z oficjalnego repozytorium Verlihub; to komponent serwera, nie samodzielny hubsoft.', 'Lua, Verlihub, Linux'],
        ['other', 'Biblioteka list hubów Direct Connect', 'https://github.com/DCNF/Hublist', 'Otwartoźródłowy projekt narzędzia do pracy z listami hubów. Sprawdź README projektu.', 'Python'],
    ];
    $find = $pdo->prepare('SELECT id FROM downloads WHERE category=? AND name=? AND website=? LIMIT 1');
    $insert = $pdo->prepare('INSERT INTO downloads (category,name,website,description,platform) VALUES (?,?,?,?,?)');
    foreach ($items as [$category, $name, $website, $description, $platform]) {
        $find->execute([$category, $name, $website]);
        if ($find->fetchColumn() === false) {
            $insert->execute([$category, $name, $website, $description, $platform]);
        }
    }
    $pdo->exec("UPDATE downloads SET website='https://sourceforge.net/projects/adchpp/files/' WHERE category='server' AND name='ADCH++' AND website LIKE 'https://github.com/ADCHpp/%'");
    $pdo->exec("UPDATE downloads SET website='http://www.ptokax.org/' WHERE category='server' AND name='PtokaX' AND website LIKE 'https://github.com/ptokax/%'");
    $pdo->exec("INSERT INTO app_settings (setting_key,setting_value) VALUES ('catalog_categories_v6','1')");
    upgrade_observed_client_downloads($pdo);
    upgrade_softpedia_dc_client_catalog($pdo);
}

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('hublist_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function hub_display_text(?string $value, ?string $fallback = null): ?string
{
    $text = trim((string) $value);
    if ($text === '' || str_contains($text, "\u{FFFD}")) {
        $fallback = trim((string) $fallback);
        return $fallback !== '' && !str_contains($fallback, "\u{FFFD}") ? $fallback : null;
    }
    return $text;
}

function build_hublist_xml(array $hubs): string
{
    $columns = [
        'Name' => 'string',
        'Address' => 'string',
        'Description' => 'string',
        'Country' => 'string',
        'Protocols' => 'string',
        'Endpoints' => 'string',
        'Owner' => 'string',
        'Website' => 'string',
        'Users' => 'int',
        'Shared' => 'bytes',
        'Status' => 'string',
        'Minshare' => 'bytes',
        'Minslots' => 'int',
        'Maxhubs' => 'int',
        'Maxusers' => 'int',
        'Reliability' => 'string',
        'Rating' => 'string',
    ];
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<Hublist Name="' . e((string) site_settings()['site_name']) . '" Description="Polska, niezależna lista zweryfikowanych hubów Direct Connect." URL="' . e(site_base_url()) . '">' . "\n  <Hubs>\n    <Columns>\n";
    foreach ($columns as $name => $type) {
        $xml .= '      <Column Name="' . $name . '" Type="' . $type . "\" />\n";
    }
    $xml .= "    </Columns>\n";
    foreach ($hubs as $hub) {
        $attributes = [
            'Name' => (string) $hub['name'],
            'Address' => hub_address($hub),
            'Description' => (string) (($hub['hub_server_description'] ?? '') ?: ($hub['description'] ?? '')),
            'Country' => (string) ($hub['country'] ?? ''),
            'Protocols' => (string) ($hub['protocols'] ?? $hub['protocol']),
            'Endpoints' => (string) ($hub['endpoints'] ?? hub_address($hub)),
            'Owner' => (string) ($hub['hub_owner'] ?? ''),
            'Website' => (string) ($hub['website'] ?? ''),
            'Users' => (string) ($hub['online_users'] ?? 0),
            'Shared' => (string) ($hub['shared_bytes'] ?? ''),
            'Status' => ($hub['pinger_status'] ?? null) === 'online' ? 'Online' : 'Offline',
            'Minshare' => (string) ($hub['hub_min_share'] ?? ''),
            'Minslots' => (string) ($hub['hub_min_slots'] ?? ''),
            'Maxhubs' => (string) ($hub['hub_max_hubs'] ?? ''),
            'Maxusers' => (string) ($hub['hub_max_users'] ?? ''),
            'Reliability' => ($hub['reliability'] ?? null) === null ? '' : (string) $hub['reliability'],
            'Rating' => ($hub['rating'] ?? null) === null ? '' : number_format((float) $hub['rating'], 1, '.', '') . '/5',
        ];
        $xml .= '    <Hub';
        foreach ($attributes as $name => $value) {
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';
            $xml .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        $xml .= " />\n";
    }
    return $xml . "  </Hubs>\n</Hublist>\n";
}

function post_string(array $input, string $key): string
{
    $value = $input[$key] ?? '';
    return is_string($value) || is_numeric($value) ? (string) $value : '';
}

function utf8_length(string $value): ?int
{
    if (preg_match_all('/./us', $value, $matches) === false) {
        return null;
    }
    return count($matches[0]);
}

function utf8_truncate(string $value, int $maximum): string
{
    if (preg_match('/^.{0,' . $maximum . '}/us', $value, $matches) !== 1) {
        return '';
    }
    return $matches[0];
}

function csrf_token(): string
{
    start_app_session();
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function require_csrf(): void
{
    start_app_session();
    $provided = $_POST['csrf'] ?? '';
    if (!is_string($provided) || !hash_equals($_SESSION['csrf'] ?? '', $provided)) {
        http_response_code(400);
        exit('Sesja formularza wygasła. Wróć do strony i spróbuj ponownie.');
    }
}

function redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function protocol_default_port(string $protocol): int
{
    return match ($protocol) {
        'ADC' => 1511,
        'ADCS' => 1511,
        'NMDCS' => 1411,
        default => 411,
    };
}

function standard_protocol_probe_endpoints(array $hub): array
{
    $host = strtolower(trim((string) ($hub['host'] ?? '')));
    if ($host === '') {
        return [];
    }
    return [
        ['protocol' => 'NMDC', 'host' => $host, 'port' => 411],
        ['protocol' => 'NMDCS', 'host' => $host, 'port' => 1411],
        ['protocol' => 'ADC', 'host' => $host, 'port' => 1511],
        ['protocol' => 'ADCS', 'host' => $host, 'port' => 1511],
        ['protocol' => 'ADCS', 'host' => $host, 'port' => 1512],
    ];
}

function protocol_probe_endpoints_for_port(string $host, int $port): array
{
    if ($port < 1 || $port > 65535 || !valid_host($host)) {
        return [];
    }
    return array_map(
        static fn(string $protocol): array => ['protocol' => $protocol, 'host' => strtolower($host), 'port' => $port],
        ['NMDC', 'NMDCS', 'ADC', 'ADCS']
    );
}

function valid_host(string $host): bool
{
    $host = rtrim(trim($host), '.');
    if ($host === '' || strlen($host) > 253 || preg_match('/[\s\/@?#]/', $host)) {
        return false;
    }
    $ip = trim($host, '[]');
    if (filter_var($ip, FILTER_VALIDATE_IP)) {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
    if (strcasecmp($host, 'localhost') === 0 || !str_contains($host, '.')) {
        return false;
    }
    return (bool) preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/i', $host);
}

function valid_local_hub_ip(string $host): bool
{
    $ip = trim($host, '[]');
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }

    $packed = inet_pton($ip);
    if ($packed === false) {
        return false;
    }
    if (strlen($packed) === 4) {
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        return $first === 10
            || ($first === 172 && $second >= 16 && $second <= 31)
            || ($first === 192 && $second === 168);
    }

    return strlen($packed) === 16 && (ord($packed[0]) & 0xfe) === 0xfc;
}

function advertised_hub_port(?string $advertisedAddress, string $hubHost, string $protocol): ?int
{
    if ($advertisedAddress === null) {
        return null;
    }
    $advertisedAddress = trim($advertisedAddress);
    $protocol = strtoupper(trim($protocol));
    if ($advertisedAddress === '' || !in_array($protocol, HUB_PROTOCOLS, true)) {
        return null;
    }

    $schemeProtocols = [
        'adc' => 'ADC',
        'adcs' => 'ADCS',
        'dchub' => 'DCHUB',
        'nmdc' => 'NMDC',
        'nmdcs' => 'NMDCS',
    ];
    $advertisedHost = '';
    $port = null;
    if (str_contains($advertisedAddress, '://')) {
        $parts = parse_url($advertisedAddress);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (($schemeProtocols[$scheme] ?? null) !== $protocol
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['path'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }
        $advertisedHost = (string) ($parts['host'] ?? '');
        $port = $parts['port'] ?? null;
    } elseif (preg_match('/^\[([^\]]+)\]:([0-9]{1,5})$/', $advertisedAddress, $matches)
        || preg_match('/^([a-z0-9.-]+):([0-9]{1,5})$/i', $advertisedAddress, $matches)) {
        $advertisedHost = $matches[1];
        $port = (int) $matches[2];
    } else {
        return null;
    }

    $hubHost = trim($hubHost, '[]');
    $advertisedHost = trim($advertisedHost, '[]');
    if (!valid_host($advertisedHost)
        || strcasecmp(rtrim($advertisedHost, '.'), rtrim($hubHost, '.')) !== 0
        || !is_int($port)
        || $port < 1
        || $port > 65535) {
        return null;
    }
    return $port;
}

function advertised_hub_port_is_available(PDO $pdo, int $hubId, string $hubHost, int $port): bool
{
    $duplicate = $pdo->prepare(
        "SELECT id FROM hubs
         WHERE id<>? AND LOWER(host)=LOWER(?) AND port=? AND status IN ('approved','pending')
         LIMIT 1"
    );
    $duplicate->execute([$hubId, $hubHost, $port]);
    return $duplicate->fetchColumn() === false;
}

function submission_public_hub_ips(string $host): array
{
    $host = trim($host, '[]');
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (filter_var($host, FILTER_VALIDATE_IP, $flags) === false) {
            throw new InvalidArgumentException('Adres IP huba nie jest publiczny.');
        }
        return [$host];
    }

    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (!is_array($records)) {
        throw new RuntimeException('Nie udało się rozwiązać nazwy hosta.');
    }
    $addresses = [];
    foreach ($records as $record) {
        $address = $record['ip'] ?? $record['ipv6'] ?? null;
        if (is_string($address)
            && filter_var($address, FILTER_VALIDATE_IP, $flags) !== false
            && !in_array($address, $addresses, true)) {
            $addresses[] = $address;
        }
    }
    if ($addresses !== []) {
        return $addresses;
    }
    throw new InvalidArgumentException('Host nie wskazuje publicznego adresu IP.');
}

function submission_public_hub_ip(string $host): string
{
    return submission_public_hub_ips($host)[0];
}

function country_for_public_ip(string $ip): string
{
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
        throw new InvalidArgumentException('Geolokalizacja wymaga publicznego adresu IP.');
    }
    $url = 'https://ipwho.is/' . rawurlencode($ip) . '?fields=success,country_code';
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Nie udało się rozpocząć zapytania geolokalizacyjnego.');
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'Hublist-IP-country-lookup/1.0',
    ]);
    $body = curl_exec($curl);
    $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    if (!is_string($body) || $statusCode !== 200) {
        throw new RuntimeException('Usługa geolokalizacji IP nie odpowiedziała poprawnie'
            . ($curlError !== '' ? ': ' . $curlError : ' (HTTP ' . $statusCode . ').'));
    }
    $data = json_decode($body, true);
    $country = is_array($data) ? strtoupper((string) ($data['country_code'] ?? '')) : '';
    if (!is_array($data) || ($data['success'] ?? false) !== true || !preg_match('/^[A-Z]{2}$/', $country)) {
        throw new RuntimeException('Usługa geolokalizacji IP nie zwróciła prawidłowego kraju.');
    }
    return $country;
}

function hub_country_from_host(string $host): array
{
    $ip = submission_public_hub_ip($host);
    return ['country' => country_for_public_ip($ip), 'ip' => $ip];
}

function polish_global_hub_condition(string $alias): string
{
    return "($alias.measured_country='PL' OR UPPER(TRIM($alias.country)) IN ('PL','POLAND','POLSKA')
        OR LOWER($alias.host) LIKE '%.pl'
        OR LOWER($alias.name) REGEXP '(^|[^[:alnum:]])(polska|polski|polskie|poland|polish|pl)([^[:alnum:]]|$)')";
}

function polish_global_hub_reason(array $hub): string
{
    if (strtoupper((string) ($hub['measured_country'] ?? '')) === 'PL') {
        return 'IP w Polsce';
    }
    if (preg_match('/\.pl$/i', (string) ($hub['host'] ?? ''))) {
        return 'Domena .pl';
    }
    if (in_array(strtoupper(trim((string) ($hub['country'] ?? ''))), ['PL', 'POLAND', 'POLSKA'], true)) {
        return 'Kraj z feedu';
    }
    return 'Nazwa huba';
}

function polish_global_hub_matches(array $hub): bool
{
    return strtoupper((string) ($hub['measured_country'] ?? '')) === 'PL'
        || in_array(strtoupper(trim((string) ($hub['country'] ?? ''))), ['PL', 'POLAND', 'POLSKA'], true)
        || preg_match('/\.pl$/i', (string) ($hub['host'] ?? '')) === 1
        || preg_match('/(^|[^[:alnum:]])(polska|polski|polskie|poland|polish|pl)([^[:alnum:]]|$)/iu',
            (string) ($hub['name'] ?? '')) === 1;
}

function normalize_hub_input(array $input, bool $allowLocalIp = false): array
{
    $protocol = strtoupper(trim(post_string($input, 'protocol')));
    $host = trim(post_string($input, 'host'));
    $portRaw = trim(post_string($input, 'port'));
    $port = $portRaw === '' ? protocol_default_port($protocol) : filter_var($portRaw, FILTER_VALIDATE_INT);
    $name = trim(post_string($input, 'name'));
    $country = strtoupper(trim(post_string($input, 'country')));
    $description = trim(post_string($input, 'description'));
    $software = trim(post_string($input, 'software'));
    $website = trim(post_string($input, 'website'));
    $iconUrl = trim(post_string($input, 'icon_url'));

    if (!in_array($protocol, HUB_PROTOCOLS, true)) {
        throw new InvalidArgumentException('Wybierz poprawny protokół ADC, ADCS, DCHUB, NMDC lub NMDCS.');
    }
    if (!valid_host($host) && !($allowLocalIp && valid_local_hub_ip($host))) {
        throw new InvalidArgumentException($allowLocalIp
            ? 'Podaj poprawną nazwę hosta lub publiczny albo lokalny adres IP huba.'
            : 'Podaj poprawną publiczną nazwę hosta lub publiczny adres IP huba.');
    }
    if (!is_int($port) || $port < 1 || $port > 65535) {
        throw new InvalidArgumentException('Port musi być liczbą od 1 do 65535.');
    }
    $nameLength = utf8_length($name);
    if ($name === '' || $nameLength === null || $nameLength > 150) {
        throw new InvalidArgumentException('Nazwa huba jest wymagana i może mieć maksymalnie 150 znaków.');
    }
    foreach ([
        [$description, 100000, 'Opis huba'],
        [$software, 120, 'Nazwa oprogramowania'],
        [$website, 500, 'Adres strony WWW'],
        [$iconUrl, 500, 'Adres ikony huba'],
    ] as [$value, $maximum, $label]) {
        $length = utf8_length($value);
        if ($length === null || $length > $maximum) {
            throw new InvalidArgumentException($label . ' przekracza dopuszczalną długość.');
        }
    }
    if ($country !== '' && !preg_match('/^[A-Z]{2}$/', $country)) {
        throw new InvalidArgumentException('Kraj musi być dwuliterowym kodem ISO, np. PL.');
    }
    foreach (['website' => $website] as $label => $url) {
        if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https')) {
            throw new InvalidArgumentException('Adres strony WWW musi być prawidłowym adresem HTTPS.');
        }
    }
    if ($iconUrl !== '' && (!filter_var($iconUrl, FILTER_VALIDATE_URL)
        || strtolower((string) parse_url($iconUrl, PHP_URL_SCHEME)) !== 'https')) {
        throw new InvalidArgumentException('Adres ikony huba musi być prawidłowym adresem HTTPS.');
    }

    return [
        'name' => $name,
        'protocol' => $protocol,
        'host' => strtolower($host),
        'port' => $port,
        'country' => $country !== '' ? $country : null,
        'description' => $description !== '' ? $description : null,
        'software' => $software !== '' ? $software : null,
        'website' => $website !== '' ? $website : null,
        'icon_url' => $iconUrl !== '' ? $iconUrl : null,
    ];
}

function normalize_hub_endpoints(array $input, array $primary): array
{
    $raw = post_string($input, 'additional_endpoints');
    $endpoints = [[
        'protocol' => $primary['protocol'],
        'host' => $primary['host'],
        'port' => $primary['port'],
    ]];
    $seen = [strtolower($primary['protocol'] . '|' . $primary['host'] . '|' . $primary['port']) => true];
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
    foreach ($lines as $lineNumber => $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parts = preg_split('/\s+/', $line);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Każdy dodatkowy endpoint wpisz jako: PROTOKÓŁ host port (wiersz '
                . ($lineNumber + 1) . ').');
        }
        [$protocol, $host, $portRaw] = $parts;
        $protocol = strtoupper($protocol);
        $port = filter_var($portRaw, FILTER_VALIDATE_INT);
        if (!in_array($protocol, HUB_PROTOCOLS, true) || !valid_host($host)
            || !is_int($port) || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Nieprawidłowy dodatkowy endpoint w wierszu ' . ($lineNumber + 1) . '.');
        }
        $host = strtolower(trim($host, '[]'));
        $key = strtolower($protocol . '|' . $host . '|' . $port);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $endpoints[] = ['protocol' => $protocol, 'host' => $host, 'port' => $port];
        if (count($endpoints) > 10) {
            throw new InvalidArgumentException('Jeden hub może mieć maksymalnie 10 endpointów.');
        }
    }
    return $endpoints;
}

function hub_address(array $hub): string
{
    $scheme = match ($hub['protocol']) {
        'ADCS' => 'adcs',
        'ADC' => 'adc',
        'NMDCS' => 'nmdcs',
        'DCHUB' => 'dchub',
        default => 'nmdc',
    };
    $host = (string) $hub['host'];
    if (str_contains($host, ':') && !str_starts_with($host, '[')) {
        $host = '[' . $host . ']';
    }
    return $scheme . '://' . $host . ':' . $hub['port'];
}

function flag_emoji(?string $country): string
{
    if (!is_string($country) || !preg_match('/^[A-Z]{2}$/', $country)) {
        return '🌐';
    }
    return html_entity_decode(
        '&#' . (127397 + ord($country[0])) . ';&#' . (127397 + ord($country[1])) . ';',
        ENT_QUOTES | ENT_HTML5,
        'UTF-8'
    );
}

function flag_image(?string $country): string
{
    if (!is_string($country) || !preg_match('/^[A-Z]{2}$/', $country)) {
        return e(flag_emoji($country));
    }
    return '<img src="https://flagcdn.com/w40/' . strtolower($country)
        . '.png" width="24" height="18" alt="Flaga ' . e($country) . '" loading="lazy">';
}

function pretty_bytes(?int $bytes): string
{
    if ($bytes === null || $bytes < 0) {
        return '—';
    }
    $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
    $value = (float) $bytes;
    $unit = 0;
    while ($value >= 1024 && $unit < count($units) - 1) {
        $value /= 1024;
        $unit++;
    }
    return number_format($value, $unit === 0 ? 0 : 1, ',', ' ') . ' ' . $units[$unit];
}

function connect_latency_class(int $connectMs): string
{
    if ($connectMs <= 300) {
        return 'connect-latency-fast';
    }
    if ($connectMs <= 500) {
        return 'connect-latency-medium';
    }
    return 'connect-latency-slow';
}

function ping_status_text(?string $status): string
{
    return match ($status) {
        'online' => 'Online',
        'offline' => 'Offline',
        'tls_error' => 'Błąd certyfikatu TLS',
        'auth_required' => 'Wymaga autoryzacji',
        'rejected' => 'Hub odrzucił pingera',
        'redirected' => 'Hub przekierowuje',
        'dns_error' => 'Błąd DNS',
        'invalid_address' => 'Niepubliczny adres',
        'protocol_error' => 'Błąd protokołu',
        default => $status ? 'Niezweryfikowany' : 'Brak pomiaru',
    };
}

function hub_verification_label(?string $status, $onlineUsers, $sharedBytes): string
{
    if ($status === null || $status === '') {
        return 'Nie sprawdzono';
    }
    if ($status === 'online') {
        return $onlineUsers !== null && $sharedBytes !== null
            ? 'Hub odpowiedział; dostępne podstawowe statystyki'
            : 'Hub odpowiedział; statystyki niepełne — sprawdź ponownie';
    }
    if ($status === 'offline') {
        return 'Brak potwierdzenia połączenia — nie oznacza, że hub jest zły';
    }

    return ping_status_text($status) . ' — wymaga dalszej weryfikacji';
}

function ping_source_label(?string $source): string
{
    return match ($source) {
        'website_quick' => 'Szybki ping WWW',
        'website_cron' => 'Pinger WWW (cron)',
        'website' => 'Pinger WWW',
        'desktop' => 'Pinger Windows',
        'global_pinger' => 'Pinger HublistGlobal',
        default => 'Rodzaj pingu nieustalony',
    };
}

function hub_submission_source_label(?string $source): string
{
    return match ($source) {
        'manual' => 'Hub dodany ręcznie',
        'reg' => 'Zgłoszenie przez serwer REG',
        'pinger' => 'Hub dodany przez aplikację Windows',
        'admin' => 'Hub dodany przez administratora',
        'feed' => 'Hub dodany z importu feedu',
        'global_feed' => 'Hub dodany z HublistGlobal',
        default => 'Źródło nieustalone',
    };
}

function recent_hub_activity_label(?string $submissionSource, ?string $pingSource): string
{
    if ($pingSource === 'website_quick') {
        return 'Ping wykonany na stronie WWW';
    }
    if ($pingSource === 'admin_quick') {
        return 'Ping wykonany przez administratora';
    }

    return match ($submissionSource) {
        'manual' => 'Hub dodany ręcznie',
        'reg' => 'Zgłoszenie przez serwer REG',
        'pinger' => 'Hub dodany przez aplikację Windows',
        'admin' => 'Hub dodany przez administratora',
        'feed' => 'Hub dodany z importu feedu',
        'global_feed' => 'Hub dodany z HublistGlobal',
        default => $pingSource === null || $pingSource === ''
            ? 'Pochodzenie nieustalone'
            : ping_source_label($pingSource),
    };
}

function utc_datetime(?string $datetime): string
{
    if ($datetime === null || $datetime === '') {
        return 'Brak danych';
    }
    try {
        return (new DateTimeImmutable($datetime, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i');
    } catch (Throwable) {
        return 'Brak danych';
    }
}

function admin_logged_in(): bool
{
    start_app_session();
    if (active_admin_impersonation() !== null) {
        return false;
    }
    $now = time();
    $lastActivity = filter_var($_SESSION['admin_last_activity'] ?? null, FILTER_VALIDATE_INT);
    if (!isset($_SESSION['admin_id'])) {
        $member = current_member();
        if ($member === null || $member['status'] !== 'approved' || $member['role'] !== 'admin') {
            unset($_SESSION['admin_name'], $_SESSION['admin_last_activity']);
            return false;
        }
        $_SESSION['admin_name'] = $member['username'];
        $_SESSION['admin_last_activity'] = $now;
        return true;
    }
    if (!isset($_SESSION['admin_name'])) {
        return false;
    }
    if ($lastActivity === false || $lastActivity === null || $lastActivity > $now || $now - $lastActivity > 1800) {
        unset($_SESSION['admin_id'], $_SESSION['admin_name'], $_SESSION['admin_last_activity']);
        $_SESSION['admin_flash'] = [
            'kind' => 'error',
            'message' => 'Sesja administratora wygasła lub jest nieprawidłowa. Zaloguj się ponownie.',
        ];
        session_regenerate_id(true);
        return false;
    }
    $_SESSION['admin_last_activity'] = $now;
    return true;
}

function active_admin_impersonation(): ?array
{
    start_app_session();
    $state = $_SESSION['admin_impersonation'] ?? null;
    if (!is_array($state)) {
        return null;
    }

    $sourceId = filter_var($state['id'] ?? null, FILTER_VALIDATE_INT);
    $targetId = filter_var($state['target_id'] ?? null, FILTER_VALIDATE_INT);
    $lastActivity = filter_var($state['last_activity'] ?? null, FILTER_VALIDATE_INT);
    $now = time();
    if (!in_array($state['source'] ?? null, ['admins', 'users'], true)
        || $sourceId === false || $sourceId === null || $sourceId < 1
        || $targetId === false || $targetId === null || $targetId < 1
        || !is_string($state['admin_name'] ?? null) || trim($state['admin_name']) === ''
        || !is_string($state['target_username'] ?? null) || $state['target_username'] === ''
        || !is_string($state['target_display_name'] ?? null)
        || $lastActivity === false || $lastActivity === null
        || $lastActivity > $now || $now - $lastActivity > 1800) {
        unset($_SESSION['admin_impersonation'], $_SESSION['member_id'], $_SESSION['member_last_activity']);
        $_SESSION['member_flash'] = 'Sesja impersonacji użytkownika wygasła lub jest nieprawidłowa. Zaloguj się ponownie.';
        session_regenerate_id(true);
        return null;
    }

    return $state;
}

function start_admin_impersonation(PDO $pdo, int $targetId): void
{
    if (active_admin_impersonation() !== null || !admin_logged_in()) {
        throw new RuntimeException('Wymagane jest aktywne konto administratora.');
    }

    $targetStmt = $pdo->prepare("SELECT id,username,display_name FROM users
        WHERE id=? AND role='user' AND status='approved' LIMIT 1");
    $targetStmt->execute([$targetId]);
    $target = $targetStmt->fetch();
    if (!is_array($target)) {
        throw new InvalidArgumentException('Można wejść tylko na zatwierdzone konto zwykłego użytkownika.');
    }

    if (isset($_SESSION['admin_id'])) {
        $actorId = filter_var($_SESSION['admin_id'], FILTER_VALIDATE_INT);
        if ($actorId === false || $actorId === null || $actorId < 1) {
            throw new RuntimeException('Nieprawidłowa sesja administratora.');
        }
        $actorStmt = $pdo->prepare('SELECT id,username FROM admins WHERE id=? LIMIT 1');
        $actorStmt->execute([$actorId]);
        $actor = $actorStmt->fetch();
        $source = 'admins';
    } else {
        $actorId = filter_var($_SESSION['member_id'] ?? null, FILTER_VALIDATE_INT);
        if ($actorId === false || $actorId === null || $actorId < 1) {
            throw new RuntimeException('Nieprawidłowa sesja administratora.');
        }
        $actorStmt = $pdo->prepare("SELECT id,username FROM users
            WHERE id=? AND role='admin' AND status='approved' LIMIT 1");
        $actorStmt->execute([$actorId]);
        $actor = $actorStmt->fetch();
        $source = 'users';
    }
    if (!is_array($actor)) {
        throw new RuntimeException('Konto administratora nie jest już aktywne.');
    }

    $adminName = (string) $actor['username'];
    try {
        record_admin_audit($pdo, 'impersonation_start', 'user', (int) $target['id']);
    } catch (PDOException $exception) {
        error_log('Hublist could not record user impersonation start: ' . $exception->getMessage());
    }

    session_regenerate_id(true);
    $_SESSION['admin_impersonation'] = [
        'source' => $source,
        'id' => (int) $actor['id'],
        'admin_name' => $adminName,
        'target_id' => (int) $target['id'],
        'target_username' => (string) $target['username'],
        'target_display_name' => (string) $target['display_name'],
        'last_activity' => time(),
    ];
    unset($_SESSION['admin_id'], $_SESSION['admin_name'], $_SESSION['admin_last_activity']);
    unset($_SESSION['member_id'], $_SESSION['member_last_activity']);
    $_SESSION['member_id'] = (int) $target['id'];
    $_SESSION['member_last_activity'] = time();
}

function stop_admin_impersonation(PDO $pdo): bool
{
    $state = active_admin_impersonation();
    if ($state === null) {
        return false;
    }

    $actorId = (int) $state['id'];
    if ($state['source'] === 'admins') {
        $actorStmt = $pdo->prepare('SELECT id,username FROM admins WHERE id=? LIMIT 1');
        $actorStmt->execute([$actorId]);
        $actor = $actorStmt->fetch();
    } else {
        $actorStmt = $pdo->prepare("SELECT id,username FROM users
            WHERE id=? AND role='admin' AND status='approved' LIMIT 1");
        $actorStmt->execute([$actorId]);
        $actor = $actorStmt->fetch();
    }
    if (!is_array($actor)) {
        unset($_SESSION['admin_impersonation'], $_SESSION['member_id'], $_SESSION['member_last_activity']);
        session_regenerate_id(true);
        return false;
    }

    unset($_SESSION['admin_impersonation'], $_SESSION['member_id'], $_SESSION['member_last_activity']);
    if ($state['source'] === 'admins') {
        $_SESSION['admin_id'] = (int) $actor['id'];
        $_SESSION['admin_name'] = (string) $actor['username'];
        $_SESSION['admin_last_activity'] = time();
    } else {
        $_SESSION['member_id'] = (int) $actor['id'];
        $_SESSION['member_last_activity'] = time();
        $_SESSION['admin_name'] = (string) $actor['username'];
        $_SESSION['admin_last_activity'] = time();
    }
    session_regenerate_id(true);

    try {
        record_admin_audit($pdo, 'impersonation_stop', 'user', (int) $state['target_id']);
    } catch (PDOException $exception) {
        error_log('Hublist could not record user impersonation stop: ' . $exception->getMessage());
    }
    return true;
}

function require_admin(): void
{
    if (!admin_logged_in()) {
        redirect('admin.php');
    }
}

function security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    $referrerPolicy = in_array(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')), ['hub_account_pairing.php', 'winverli_worker_pair_admin.php'], true)
        ? 'no-referrer' : 'strict-origin-when-cross-origin';
    header('Referrer-Policy: ' . $referrerPolicy);
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://translate.googleapis.com; script-src 'self' 'unsafe-inline' https://translate.google.com https://translate.googleapis.com https://www.gstatic.com; connect-src 'self' https://translate.google.com https://translate.googleapis.com; img-src 'self' data: https:; frame-src https://translate.google.com https://translate.googleapis.com; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
}

function page_start(string $title): void
{
    security_headers();
    track_visitor_request();
    $site = site_settings();
    $siteName = trim((string) $site['site_name']) ?: 'Hublist.pl';
    $siteDescription = trim((string) $site['site_description']);
    $christmasMode = ($site['christmas_mode_enabled'] ?? '0') === '1';
    $favicon = menu_image_path(is_string($site['site_favicon']) ? $site['site_favicon'] : null);
    $member = current_member();
    $adminSignedIn = (($member['role'] ?? null) === 'admin' || isset($_SESSION['admin_id']))
        && admin_logged_in();
    $adminName = $adminSignedIn ? (string) ($_SESSION['admin_name'] ?? '') : '';
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    $isAdminPage = $script === 'admin.php';
    $adminImpersonation = active_admin_impersonation();
    $canonicalPath = $script === 'index.php' ? '/' : '/' . rawurlencode($script);
    $canonicalParams = [];
    if ($script === 'hub.php') {
        $hubId = filter_var(is_string($_GET['id'] ?? null) ? $_GET['id'] : '', FILTER_VALIDATE_INT);
        if ($hubId && $hubId > 0) {
            $canonicalParams['id'] = $hubId;
        }
    } elseif ($script === 'article.php') {
        $slug = is_string($_GET['slug'] ?? null) ? $_GET['slug'] : '';
        if (valid_article_slug($slug)) {
            $canonicalParams['slug'] = $slug;
        }
    } elseif ($script === 'articles.php') {
        $category = is_string($_GET['category'] ?? null) ? $_GET['category'] : '';
        if ($category !== '' && valid_article_slug($category)) {
            $canonicalParams['category'] = $category;
        }
    } elseif ($script === 'download.php') {
        $category = is_string($_GET['category'] ?? null) ? $_GET['category'] : '';
        if ($category !== '' && array_key_exists($category, download_categories())) {
            $canonicalParams['category'] = $category;
        }
    }
    $canonicalUrl = site_base_url() . $canonicalPath
        . ($canonicalParams !== [] ? '?' . http_build_query($canonicalParams) : '');
    ?>
    <!doctype html>
    <html lang="pl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="<?= e($siteDescription) ?>">
        <meta name="keywords" content="<?= e((string) $site['site_keywords']) ?>">
        <meta name="robots" content="<?= e((string) $site['site_meta_robots']) ?>">
        <?php if ($favicon !== null): ?>
        <link rel="icon" href="/<?= e($favicon) ?>">
        <link rel="shortcut icon" href="/<?= e($favicon) ?>">
        <?php else: ?>
        <link rel="icon" type="image/png" sizes="512x512" href="/assets/hublist-favicon.png?v=20261104">
        <link rel="shortcut icon" href="/favicon.ico?v=20261104">
        <link rel="apple-touch-icon" href="/assets/hublist-favicon.png?v=20261104">
        <?php endif; ?>
        <link rel="alternate" type="application/xml" href="feed.php?format=xml">
        <meta name="theme-color" content="#102944">
            <link rel="canonical" href="<?= e($canonicalUrl) ?>">
            <title><?= e($title) ?> — <?= e($siteName) ?></title>
        <style>
            :root{color-scheme:light;--ink:#1a1d21;--muted:#68717f;--line:#e0e3e8;--paper:#fff;--bg:#f5f6f8;--blue:#326dd3;--green:#168a53;--amber:#9b6c00;--red:#c93535;--poland-red:#d4213d}
            *{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif}
            a{color:var(--blue)}
            .top{background:#fff;color:var(--ink);border-bottom:1px solid var(--line)}            .top-inner,main,footer{width:min(1800px,calc(100% - 48px));margin-inline:auto}
            .top-inner{padding:15px 0;display:flex;justify-content:space-between;align-items:center;gap:20px}.brand{display:inline-flex;align-items:center;gap:10px;font-weight:800;font-size:1.25rem;color:var(--ink);text-decoration:none;letter-spacing:-.02em}.brand-mark{display:inline-block;flex:none;width:126px;height:126px;overflow:hidden;border-radius:8px}.brand-mark img{display:block;width:100%;height:100%;object-fit:cover}.brand-domain{color:var(--blue);font-weight:650}.nav{display:flex;gap:3px;flex-wrap:wrap}.nav a{color:#5d6571;text-decoration:none}.nav a:hover{color:var(--blue)}.nav .menu-link{display:inline-flex;align-items:center;gap:7px;padding:8px 10px;border:0;border-radius:8px;background:transparent;font-weight:650}.nav .menu-link:hover{background:#f2f5fa;text-decoration:none}.menu-icon{width:24px;height:24px;object-fit:contain;border-radius:4px}.nav .menu-system-icon{width:18px;height:18px;flex:none;stroke-width:1.9}.admin-tab{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:42px;padding:8px 13px;border:1px solid var(--line);border-radius:9px;background:#fff;color:var(--blue);font-weight:700;text-decoration:none}.admin-tab:hover,.admin-tab.is-current{background:var(--blue);border-color:var(--blue);color:#fff}.admin-tab-icon{width:26px;height:26px;object-fit:contain;border-radius:4px}.menu-image-preview{display:inline-flex;align-items:center;gap:8px;color:var(--muted)}.menu-image-preview img{width:36px;height:36px;object-fit:contain;border:1px solid var(--line);border-radius:5px;background:#fff}
            main{padding-top:24px;padding-bottom:48px}h1{font-size:clamp(1.7rem,4vw,2.5rem);line-height:1.2;margin:.1rem 0 .45rem}h2{margin:0 0 12px;font-size:1.2rem}
            .google-translate{display:flex;align-items:center;min-height:36px}.google-translate button{min-height:36px;padding:7px 9px;border:1px solid var(--line);border-radius:6px;background:var(--paper);color:var(--ink);font:inherit;font-weight:700;white-space:nowrap}.google-translate button:hover{border-color:var(--violet);color:var(--violet)}.google-translate .goog-te-gadget{font:inherit!important;color:var(--muted)!important}.google-translate .goog-te-combo{max-width:145px;min-height:36px;margin:0!important;padding:5px 25px 5px 8px;border:1px solid var(--line);border-radius:6px;background:var(--paper);color:var(--ink);font:inherit}body{top:0!important}.hero{padding:22px 0 18px}.hero p{color:var(--muted);margin:0}.home-hero{position:relative;overflow:hidden;margin-top:2px;padding:20px 0 18px;border:0;border-radius:0;background:transparent}.home-hero:after{content:none}.hero-kicker{display:inline-flex;align-items:center;gap:8px;margin-bottom:8px;color:var(--blue);font-size:.75rem;font-weight:800;letter-spacing:.09em;text-transform:uppercase}.hero-kicker:before{content:"";width:8px;height:8px;border-radius:50%;background:var(--blue)}.cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin:16px 0}
            .card,.panel{border:1px solid var(--line);border-radius:16px;background:var(--paper)}.card{padding:17px 20px;box-shadow:0 2px 4px #1825380d}.card strong{display:block;font-size:1.8rem;line-height:1.25;letter-spacing:-.025em}.card .muted{font-size:.8rem;letter-spacing:.07em;text-transform:uppercase}.muted,small{color:var(--muted)}
            .panel{padding:20px;margin:14px 0;border-radius:14px;box-shadow:0 2px 6px #1825380a}.actions,form{display:flex;gap:9px;flex-wrap:wrap;align-items:center}input,select,textarea{font:inherit;border:1px solid #d7dce3;border-radius:9px;background:#fff;padding:10px 12px;min-height:42px;color:var(--ink)}input:focus,select:focus,textarea:focus{outline:3px solid #326dd326;border-color:var(--blue)}input[type=search]{flex:1 1 240px}textarea{width:100%;min-height:92px}button,.button{display:inline-block;border:1px solid #326dd3;border-radius:9px;background:#326dd3;color:white;padding:9px 15px;font:inherit;font-weight:650;text-decoration:none;cursor:pointer}button:hover,.button:hover{background:#285bb6;border-color:#285bb6}.button.secondary,button.secondary{background:#fff;color:var(--blue);border-color:#d7dce3}
            .table-wrap{overflow:auto;border:1px solid var(--line);border-radius:12px}table{border-collapse:collapse;width:100%;min-width:1050px}th,td{padding:11px 12px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}th{font-size:.8rem;text-transform:uppercase;color:var(--muted);letter-spacing:.035em;background:#fafbfc}tbody tr:last-child td{border-bottom:0}tbody tr:hover{background:#f8faff}td small{display:block}.proto,.pill{display:inline-block;border-radius:6px;background:#eef3fb;color:#315b9b;padding:3px 8px;font-size:.8rem;font-weight:650;white-space:nowrap}.ok,.connect-latency-fast{color:var(--green);font-weight:700}.connect-latency-medium{color:var(--amber);font-weight:700}.connect-latency-slow,.bad{color:var(--red);font-weight:700}.wait{color:var(--amber);font-weight:700}.address{font-family:ui-monospace,monospace;overflow-wrap:anywhere}.detail{margin-top:2px}.note{padding:11px 14px;background:#fff8e7;border-left:4px solid #d1a23b;border-radius:8px}.error{padding:11px 14px;background:#fff0ef;border-left:4px solid var(--red);border-radius:8px}.success{padding:11px 14px;background:#edf9f1;border-left:4px solid var(--green);border-radius:8px}
            .global-hublist-main{width:min(1800px,calc(100% - 48px))}.global-hublist-main .hero{padding-top:24px;padding-bottom:20px}.global-hublist-panel{padding:24px}.global-hublist-main .global-hublist-filters{grid-template-columns:minmax(280px,2fr) minmax(200px,.8fr) auto;align-items:end;gap:14px;margin:18px 0 10px}.global-hublist-filters .field{margin:0}.global-hublist-filters input,.global-hublist-filters select{width:100%}.global-hublist-filters .field:last-child{display:flex;align-items:center;gap:12px;min-height:42px;white-space:nowrap}.global-hublist-summary{display:flex;align-items:center;flex-wrap:wrap;gap:7px;margin:14px 0 10px;font-size:.88rem}.global-hublist-summary strong{color:var(--ink);font-size:1.05rem}.global-hublist-table-wrap{border-radius:12px}.global-hublist-table{width:100%;min-width:1420px;table-layout:fixed;font-size:.9rem}.global-hublist-table th{position:sticky;top:0;z-index:1;padding:12px;background:#f6f8fb;font-size:.72rem;letter-spacing:.055em}.global-hublist-table td{padding:13px 12px;overflow-wrap:anywhere}.global-hublist-table th:nth-child(1){width:18%}.global-hublist-table th:nth-child(2){width:8%}.global-hublist-table th:nth-child(3){width:15%}.global-hublist-table th:nth-child(4){width:8%}.global-hublist-table th:nth-child(5){width:10%}.global-hublist-table th:nth-child(6){width:10%}.global-hublist-table th:nth-child(7){width:21%}.global-hublist-table th:nth-child(8){width:10%}.global-hublist-table tbody tr:nth-child(even){background:#fafbfd}.global-hublist-table tbody tr:hover{background:#f0f5ff}.global-hublist-table td:first-child strong{display:block;font-size:.97rem;line-height:1.35}.global-hublist-table td small{margin-top:4px;font-size:.78rem;line-height:1.45}.global-hublist-table .address{display:inline-block;max-width:100%;overflow-wrap:anywhere}.global-hublist-table td:nth-child(4),.global-hublist-table td:nth-child(5){font-variant-numeric:tabular-nums;white-space:nowrap}.global-hublist-table .protocol-icon{font-size:.7rem}
            .home-page-main{width:min(1800px,calc(100% - 48px))}.home-page-main .home-columns{grid-template-columns:minmax(0,2.5fr) minmax(280px,.85fr)}.home-approved-panel{padding:24px}.home-approved-table-wrap{border-radius:12px}.home-main .home-approved-table{width:100%;min-width:820px;table-layout:fixed;font-size:.9rem}.home-approved-table th{position:sticky;top:0;z-index:1;padding:12px;background:#f6f8fb;font-size:.72rem;letter-spacing:.055em}.home-approved-table td{padding:13px 12px;vertical-align:middle;overflow-wrap:anywhere}.home-approved-table th:nth-child(1){width:27%}.home-approved-table th:nth-child(2){width:26%}.home-approved-table th:nth-child(3){width:13%}.home-approved-table th:nth-child(4){width:17%}.home-approved-table th:nth-child(5){width:17%}.home-approved-table tbody tr:nth-child(even){background:#fafbfd}.home-approved-table tbody tr:hover{background:#f0f5ff}                                                .home-approved-table .hub-name{font-family:Impact,Haettenschweiler,"Arial Narrow Bold",sans-serif;font-size:1.08rem;font-weight:400;letter-spacing:.025em;line-height:1.25;text-shadow:1px 2px 2px rgb(26 29 33 / 28%);overflow-wrap:anywhere}.home-approved-table .address{font-family:"MV Boli","Comic Sans MS",cursive;font-size:.9rem;font-weight:400;letter-spacing:.015em}.home-approved-table .protocol-icon{font-size:.7rem}.home-hub-status{display:inline-flex;align-items:center;gap:7px;padding:4px 9px;border-radius:999px;font-size:.78rem;font-weight:700;white-space:nowrap}.home-hub-status:before{content:"";width:7px;height:7px;border-radius:50%;background:currentColor}.home-hub-status.is-online{background:#e8f6ee;color:#168a53}.home-hub-status.is-offline{background:#fff0ef;color:#c93535}.home-hub-status.is-unchecked{background:#f0f2f5;color:#68717f}.home-hub-users{font-variant-numeric:tabular-nums;font-weight:700;white-space:nowrap}
            html[data-theme="dark"] .home-approved-table th{background:#1b2b3e}html[data-theme="dark"] .home-approved-table tbody tr:nth-child(even){background:#142337}html[data-theme="dark"] .home-approved-table tbody tr:hover{background:#1d3045}html[data-theme="dark"] .home-hub-status.is-online{background:#1c392b;color:#74d59b}html[data-theme="dark"] .home-hub-status.is-offline{background:#3d2428;color:#ff8b8b}html[data-theme="dark"] .home-hub-status.is-unchecked{background:#27394d;color:#a6b4c8}
            html[data-theme="dark"] .global-hublist-table th{background:#1b2b3e}html[data-theme="dark"] .global-hublist-table tbody tr:nth-child(even){background:#142337}html[data-theme="dark"] .global-hublist-table tbody tr:hover{background:#1d3045}
            @media(max-width:760px){.global-hublist-main{width:calc(100% - 24px)}.global-hublist-panel{padding:14px}.global-hublist-main .global-hublist-filters{grid-template-columns:1fr}.global-hublist-filters .field:last-child{justify-content:flex-start}.global-hublist-summary{gap:5px}.global-hublist-table{min-width:1300px}.home-page-main{width:calc(100% - 24px)}.home-approved-panel{padding:14px}.home-main .home-approved-table{min-width:820px}}
            .hub-flag{font-size:1.25rem;vertical-align:middle;margin-right:5px}.hub-flag img{width:24px;height:18px;object-fit:cover;vertical-align:middle;border:1px solid var(--line)}.hub-name{font-weight:750;text-decoration:none;color:var(--ink)}.hub-name:hover{text-decoration:underline}.status-dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin:0 7px 0 1px;vertical-align:middle}.status-dot.is-online{background:#19a35b;box-shadow:0 0 0 3px #e4f5eb}.status-dot.is-offline{background:#d43b3b;box-shadow:0 0 0 3px #fdeaea}.protocol-icon{display:inline-flex;align-items:center;gap:5px;border-radius:6px;padding:4px 7px;font-size:.76rem;font-weight:750;white-space:nowrap}.protocol-adc{background:#e8f3ff;color:#14588d}.protocol-adcs{background:#e9edff;color:#3d4d9e}.protocol-dchub{background:#fff1dc;color:#87540d}.protocol-nmdc{background:#e9f6ec;color:#27633a}.protocol-nmdcs{background:#f2e9ff;color:#653a92}.hub-icon{width:76px;height:76px;border-radius:14px;object-fit:cover;border:1px solid var(--line);background:#eaf0f8}.software-detail{display:flex;align-items:center;gap:9px;min-width:0}.software-icon{display:grid;place-items:center;flex:none;width:38px;height:38px;border:1px solid var(--line);border-radius:9px;background:var(--violet-soft);color:var(--violet);font-size:.76rem;font-weight:850;letter-spacing:.02em}.software-icon[src]{object-fit:contain;padding:3px}.dc-client-icon{width:34px;height:34px;border-radius:7px;background:#e8eff8;color:#234e78;font-size:.66rem}.client-stat-row{display:flex;align-items:center;gap:9px}.hub-detail-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.hub-detail{border:1px solid var(--line);border-radius:9px;padding:12px}.hub-detail strong{display:block;font-size:.78rem;color:var(--muted);margin-bottom:4px}.hub-detail span{overflow-wrap:anywhere}.hub-weekly-graphs{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.hub-weekly-graph{min-width:0;border:1px solid var(--line);border-radius:10px;padding:12px}.hub-weekly-graph h4{margin:0 0 6px}.hub-weekly-graph p{margin:0 0 8px;font-size:.85rem}.hub-weekly-graph svg{display:block;width:100%;height:auto}.hub-weekly-axis{display:flex;justify-content:space-between;color:var(--muted);font-size:.75rem}.topic{font-size:1.1rem;padding:15px;background:#f5f8fb;border-radius:9px}
            .grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.field{display:grid;gap:4px}.field.full{grid-column:1/-1}.downloads{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:12px}.download{border:1px solid var(--line);border-radius:10px;padding:15px}.download h3{margin:0}.empty{padding:15px;color:var(--muted)}.pager{display:flex;justify-content:center;gap:16px;padding-top:16px}.pager a{text-decoration:none;font-weight:650}footer{padding:0 0 26px;color:var(--muted);font-size:.9rem}.footer-brand{border-top:1px solid var(--line);padding-top:15px}.footer-rights{font-size:.82rem}.footer-rights strong{color:var(--ink)}
            .home-columns{display:grid;grid-template-columns:minmax(0,2fr) minmax(260px,.9fr);gap:14px;align-items:start}.home-main,.home-sidebar{min-width:0}.home-main .panel,.home-sidebar .panel{margin-top:0}.home-main table{min-width:720px}.home-sidebar .cards{grid-template-columns:1fr 1fr}.home-sidebar .card strong{font-size:1.35rem}.popular-hub-list{list-style:none;margin:0;padding:0;display:grid;gap:10px}.popular-hub-list li{display:grid;grid-template-columns:30px 1fr;align-items:start;gap:8px;padding:10px 0;border-bottom:1px solid var(--line)}.popular-rank{display:grid;place-items:center;width:26px;height:26px;border-radius:4px;background:#edf2ee;color:#315d38;font-weight:800}.popular-hub-info{display:grid;gap:3px;min-width:0}.popular-hub-info .hub-name{overflow-wrap:anywhere}.popular-hub-info small{font-size:.78rem}
            .home-search{max-width:650px;margin:18px 0 0}.home-search input{flex:1 1 330px;min-width:0}.home-search button{white-space:nowrap}.home-visitor-note{font-size:.83rem;margin-top:-4px}.visually-hidden{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
            html[data-theme="dark"]{color-scheme:dark;--ink:#e5edf8;--muted:#a6b4c8;--line:#34465b;--paper:#172638;--bg:#0e1926;--blue:#8ec5f2;--green:#74d59b;--amber:#f1ca75;--red:#ff8b8b}
            html.christmas-mode body{--blue:#19734c;--violet:#b53442;--violet-soft:#ffeff0;background:repeating-linear-gradient(0deg,#f5faf7 0,#f5faf7 39px,#e8f1eb 40px)}
            html[data-theme="dark"].christmas-mode body{--blue:#83d6a5;--violet:#ff9ba5;--violet-soft:#492a34;background:#101c20}
            html.christmas-mode .top{border-bottom:3px solid #b53442}
            html.christmas-mode button:hover,html.christmas-mode .button:hover{background:#912f3c;border-color:#912f3c}
            html.christmas-mode .brand-mark{position:relative;overflow:visible}
            html.christmas-mode .brand-mark img{border-radius:6px}
            html.christmas-mode .brand-mark:after{content:"✦";position:absolute;top:-10px;right:-10px;color:#b48700;font-size:22px;font-weight:900;line-height:1;text-shadow:0 0 2px #fff,0 1px 4px #fff}
            .christmas-snow{display:none;position:fixed;inset:0;z-index:999;pointer-events:none;opacity:.7;background-image:radial-gradient(4px 4px at 20px 30px,#b53442 50%,transparent 60%),radial-gradient(4px 4px at 80px 120px,#19734c 50%,transparent 60%),radial-gradient(3px 3px at 150px 70px,#b48700 50%,transparent 60%),radial-gradient(3px 3px at 100px 20px,#9ab7c8 50%,transparent 60%);background-size:190px 190px,230px 230px,270px 270px,310px 310px;animation:christmas-snow-fall 14s linear infinite}
            html.christmas-mode .christmas-snow{display:block}
            @keyframes christmas-snow-fall{to{background-position:0 380px,0 460px,0 540px}}
            @media(prefers-reduced-motion:reduce){.christmas-snow{display:none}}
            .christmas-audio-toggle{position:fixed;z-index:998;left:16px;bottom:14px;padding:7px 10px;border:1px solid var(--line);border-radius:6px;background:var(--paper);color:var(--ink);font:inherit;font-size:.82rem;font-weight:700;cursor:pointer}
            html:not(.christmas-mode) .christmas-audio-toggle{display:none}
            .christmas-audio-toggle:hover{border-color:var(--violet);color:var(--violet)}
            html.christmas-mode .header-actions .appearance-toggle{border-color:#b53442;color:#b53442}
            @media(max-width:590px){.christmas-audio-toggle{left:10px;bottom:10px;font-size:.74rem}}
            html[data-theme="dark"] .top{background:#172638;color:var(--ink);border-color:#34465b}html[data-theme="dark"] .brand{color:#e5edf8}html[data-theme="dark"] .brand-domain,html[data-theme="dark"] .nav a{color:#a9d2f1}html[data-theme="dark"] .nav .menu-link:hover{background:#22364c}html[data-theme="dark"] .google-translate button,html[data-theme="dark"] .google-translate .goog-te-combo{background:var(--paper);color:var(--ink);border-color:var(--line)}html[data-theme="dark"] tbody tr:hover{background:#1d3045}html[data-theme="dark"] th{background:#1b2b3e}html[data-theme="dark"] .button.secondary,html[data-theme="dark"] button.secondary{background:#172638;color:var(--blue);border-color:var(--line)}
            html[data-theme="dark"] .admin-tab,html[data-theme="dark"] .button.secondary,html[data-theme="dark"] button.secondary{background:#172638;color:var(--blue)}
            html[data-theme="dark"] input,html[data-theme="dark"] select,html[data-theme="dark"] textarea{background:#101d2b;color:var(--ink);border-color:#52657b}
            html[data-theme="dark"] .proto,html[data-theme="dark"] .pill,html[data-theme="dark"] .protocol-adc,html[data-theme="dark"] .protocol-adcs,html[data-theme="dark"] .protocol-dchub,html[data-theme="dark"] .protocol-nmdc,html[data-theme="dark"] .protocol-nmdcs{background:#27394d;color:#d8e8fa}
            html[data-theme="dark"] .note{background:#3d3420}html[data-theme="dark"] .error{background:#3d2428}html[data-theme="dark"] .success{background:#1c392b}
            .destructive-actions{margin:16px 0;padding:12px;border:1px solid var(--line);border-radius:8px}.destructive-actions summary,.inline-edit-row summary{cursor:pointer;font-weight:700}.inline-edit-row td{background:var(--bg)}
            .sortable-table th[role="button"]{cursor:pointer;user-select:none}.sortable-table th[role="button"]:focus{outline:2px solid var(--blue);outline-offset:-2px}.sortable-table th[aria-sort="ascending"]:after{content:" ▲"}.sortable-table th[aria-sort="descending"]:after{content:" ▼"}
            @media(max-width:900px){.home-columns{grid-template-columns:1fr}.home-sidebar .cards{grid-template-columns:repeat(2,minmax(0,1fr))}}
            @media(max-width:760px){.top-inner{align-items:flex-start;flex-direction:column}.admin-page .top-inner{align-items:center;flex-direction:row}.brand-mark{width:99px;height:99px}.cards{grid-template-columns:repeat(2,minmax(0,1fr))}.grid,.hub-detail-grid,.hub-weekly-graphs{grid-template-columns:1fr}.field.full{grid-column:auto}.home-search{align-items:stretch}.home-search button{flex:1}.panel{padding:16px} }
            .download-card{display:flex;flex-direction:column;gap:12px;min-width:0;padding:16px;border:1px solid var(--line);border-radius:12px;background:var(--paper);box-shadow:0 4px 14px #1623380a}.download-card-head{display:flex;align-items:center;gap:12px;min-height:64px}.download-card-head h3{margin:0;font-size:1.05rem}.download-meta,.download-description{margin:3px 0;color:var(--muted)}.download-icon{display:grid;place-items:center;flex:0 0 64px;width:64px;height:64px;padding:4px;border:1px solid var(--line);border-radius:12px;background:var(--bg)}.download-icon img{width:100%;height:100%;object-fit:contain}.download-icon-placeholder{color:var(--blue);font-size:1.7rem}.download-card-foot{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-top:auto}.download-count{margin-right:auto;color:var(--muted);font-size:.9rem}.download-screenshot{display:grid;gap:5px;width:100%;padding:7px;border:1px solid var(--line);border-radius:9px;background:var(--bg);color:var(--muted);font-size:.82rem}.download-screenshot img{display:block;width:100%;height:150px;object-fit:cover;border-radius:5px}.image-dialog{width:min(900px,calc(100% - 28px));max-width:none;max-height:90vh;padding:14px;border:1px solid var(--line);border-radius:12px;background:var(--paper);color:var(--ink)}.image-dialog::backdrop{background:#081321cc}.image-dialog form{justify-content:flex-end;margin-bottom:10px}.image-dialog img{display:block;max-width:100%;max-height:72vh;margin:auto;object-fit:contain}.image-dialog p{margin:8px 0 0;color:var(--muted);text-align:center}.review-list{display:grid;gap:12px;margin-top:18px}.review-card{display:grid;grid-template-columns:40px 1fr;gap:12px;padding:13px;border:1px solid var(--line);border-radius:10px;background:var(--bg)}.review-avatar{width:40px;height:40px;border-radius:50%;object-fit:cover}.review-avatar-placeholder{display:grid;place-items:center;background:#dce8f5;color:var(--blue);font-weight:800}.review-card p{margin:7px 0;overflow-wrap:anywhere}.review-stars{color:#b97800;white-space:nowrap}
        </style>
        <style>
            :root{--ink:#252d43;--muted:#626b82;--line:#dce1ee;--bg:#f4f6fb;--blue:#2768ba;--violet:#4c55b6;--violet-soft:#eef0ff}
            body{background:repeating-linear-gradient(0deg,#f4f6fb 0,#f4f6fb 39px,#e9edf6 40px);font:14px/1.45 "Trebuchet MS",Verdana,sans-serif}
            .top-inner,main,footer{width:min(1800px,calc(100% - 48px))}
            .top-inner{min-height:64px;padding:10px 0;gap:12px;flex-direction:row;align-items:center}
            .brand{font-size:1.15rem;letter-spacing:0;white-space:nowrap}.brand-mark{width:126px;height:126px;border-radius:6px}
            main{padding-top:22px}.hero{padding:16px 0}.card,.panel{border-radius:7px;box-shadow:none}.panel{padding:16px;margin:12px 0}
            h1{font-size:clamp(1.55rem,3vw,2rem)}.card strong{font-size:1.5rem;letter-spacing:0}
            button,.button{border-radius:6px;background:var(--violet);border-color:var(--violet)}button:hover,.button:hover{background:#3e469e;border-color:#3e469e}
            input,select,textarea{border-radius:6px}input:focus,select:focus,textarea:focus{outline-color:#4c55b644;border-color:var(--violet)}
            .admin-page{background:#edf1f6}
            .admin-page .top-nav,.admin-page .menu-toggle,.admin-page footer,.admin-page .header-actions>.menu-link,.admin-page .header-translate{display:none}
            .admin-page .christmas-snow,.admin-page .christmas-audio-toggle{display:none!important}
            .admin-page .header-actions{display:flex}
            .admin-page .top-inner{width:min(1800px,calc(100% - 48px));margin:auto;min-height:64px}
            .admin-page main{width:100%;max-width:none;margin:0;padding:24px clamp(16px,3vw,40px) 48px}
            .admin-shell{display:grid;grid-template-columns:250px minmax(0,1fr);gap:22px;align-items:start;width:min(1800px,100%);margin:0 auto}
            .admin-sidebar{display:grid;gap:16px;padding:16px;border-radius:12px;background:#102944;color:#edf4fc;box-shadow:0 6px 20px #10294420}
            .admin-sidebar-heading{display:grid;gap:2px;padding:3px 8px 13px;border-bottom:1px solid #ffffff24}
            .admin-sidebar-heading span{color:#aac0d7;font-size:.7rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase}
            .admin-sidebar-heading strong{font-size:1.05rem}
            .admin-sidebar-nav{display:grid;gap:16px}
            .admin-sidebar .admin-tab-group{gap:4px}
            .admin-sidebar .admin-tab-group h2{padding:0 8px 4px;color:#aabed2;font-size:.68rem}
            .admin-sidebar .admin-tab-group-dashboard{grid-column:auto}
            .admin-sidebar .admin-tab-group-dashboard .admin-tab{width:100%}
            .admin-sidebar .admin-tab{justify-content:flex-start;width:100%;min-height:38px;padding:7px 8px;border-color:transparent;background:transparent;color:#e3edf8;font-size:.88rem}
            .admin-sidebar .admin-tab:hover{background:#ffffff18;color:#fff}
            .admin-sidebar .admin-tab.is-current{background:#2768ba;border-color:#2768ba;color:#fff}
            .admin-sidebar .admin-tab-icon{width:20px;height:20px}
            .admin-settings-subnav{display:grid;gap:3px;margin:2px 0 0 17px;padding-left:9px;border-left:1px solid #ffffff30}
            .admin-settings-subnav a{padding:5px 7px;border-radius:6px;color:#c5d5e5;font-size:.78rem;text-decoration:none}
            .admin-settings-subnav a:hover,.admin-settings-subnav a[aria-current="page"]{background:#ffffff18;color:#fff}
            .admin-view-site{display:flex;align-items:center;gap:8px;padding:10px 8px;border-top:1px solid #ffffff24;color:#c9d8e8;font-size:.85rem;font-weight:700;text-decoration:none}
            .admin-view-site:hover{color:#fff}
            .admin-workspace{min-width:0}
            .admin-toolbar{display:flex;align-items:center;justify-content:space-between;gap:18px;margin:0 0 18px;padding:18px 22px;border:1px solid var(--line);border-radius:12px;background:var(--paper);box-shadow:0 2px 8px #1623380a}
            .admin-toolbar h1{margin:0;font-size:clamp(1.45rem,2.4vw,2rem)}
            .admin-toolbar p{margin:4px 0 0;color:var(--muted)}
            .admin-toolbar .admin-eyebrow{margin:0 0 2px;color:var(--blue);font-size:.7rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase}
            .admin-toolbar-actions{display:flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap}
            .admin-toolbar-actions form{margin:0}
            .admin-brand-summary{display:flex;align-items:center;gap:10px;flex:1;min-width:0}
            .admin-page .brand-mark{width:64px;height:64px}
            .admin-brand-identity{display:grid;gap:2px;flex:0 1 210px;min-width:145px}
            .admin-brand-title{color:var(--blue);font-size:.62rem;font-weight:800;letter-spacing:.07em;text-transform:uppercase}
            .admin-brand-identity h1{margin:0;color:var(--ink);font-size:1.15rem;line-height:1.15}
            .admin-brand-identity p{margin:0;color:var(--muted);font-size:.65rem;line-height:1.25;overflow-wrap:anywhere}
            .admin-top-stats{display:grid;grid-template-columns:repeat(9,minmax(0,1fr));gap:5px;flex:1;min-width:0}
            .admin-top-stat{display:flex;align-items:center;gap:5px;min-width:0;padding:5px 7px;border:1px solid var(--line);border-radius:7px;background:var(--paper)}
            .admin-top-stat strong{flex:none;font-size:.95rem;line-height:1.1}
            .admin-top-stat span{min-width:0;color:var(--muted);font-size:.58rem;line-height:1.15;overflow-wrap:anywhere}
            .admin-settings-nav{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px;margin:0 0 16px}
            .admin-settings-nav a{display:grid;align-content:start;gap:4px;min-height:74px;padding:12px;border:1px solid var(--line);border-radius:10px;background:var(--paper);color:var(--ink);text-decoration:none;box-shadow:0 2px 6px #16233808}
            .admin-settings-nav a:hover,.admin-settings-nav a.is-current{border-color:var(--blue);box-shadow:0 0 0 2px #326dd326}
            .admin-settings-nav a.is-current{background:var(--violet-soft)}
            .admin-settings-nav span{color:var(--muted);font-size:.77rem;line-height:1.35}
            .admin-workspace>.success,.admin-workspace>.error{margin:12px 0}
            .admin-workspace>.panel{margin:0 0 16px}
            .admin-workspace .table-wrap{max-width:100%}
            .admin-workspace .grid{gap:16px}
            .admin-workspace .field{font-weight:650}
            .admin-workspace .field input,.admin-workspace .field select,.admin-workspace .field textarea{min-width:0;max-width:100%;margin-top:3px}
            .admin-workspace .panel>h2{margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid var(--line)}
            .admin-workspace .panel>p:first-of-type{max-width:100ch}
            html[data-theme="dark"] .admin-page{background:#0e1926}
            html[data-theme="dark"] .admin-toolbar{background:#172638;border-color:#34465b}
            @media(max-width:900px){.admin-shell{grid-template-columns:210px minmax(0,1fr);gap:14px}.admin-sidebar{padding:12px}}
            @media(max-width:900px){.admin-settings-nav{grid-template-columns:repeat(2,minmax(0,1fr))}}
            @media(max-width:1100px){.admin-top-stats{grid-template-columns:repeat(5,minmax(0,1fr))}}
            @media(max-width:1000px){.admin-page .admin-brand-summary{flex:1 1 100%}}
            @media(max-width:700px){.admin-page main{padding:14px 12px 32px}.admin-shell{grid-template-columns:1fr}.admin-sidebar{position:static;max-height:none;overflow:visible}.admin-sidebar-nav{grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.admin-sidebar .admin-tab-group-dashboard{grid-column:1/-1}.admin-toolbar{align-items:flex-start;flex-direction:column;padding:16px}.admin-toolbar-actions{justify-content:flex-start}.admin-brand-summary{align-items:flex-start;flex-wrap:wrap}.admin-brand-identity{flex:1 1 160px}.admin-top-stats{grid-template-columns:repeat(3,minmax(0,1fr));flex-basis:100%;width:100%}.admin-settings-nav{gap:7px}.admin-settings-nav a{min-height:68px;padding:10px;font-size:.9rem}}
            @media(max-width:420px){.admin-top-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
            .table-wrap,.download-card{border-radius:7px}.download-card{box-shadow:none}
            html[data-theme="dark"]{--violet:#b3baff;--violet-soft:#303765;--blue:#91c4f4}
            html[data-theme="dark"] body{background:#0e1926}
            .home-page-main{width:min(1800px,calc(100% - 48px))}.home-page-main .home-hero{margin:0;padding:16px 0 20px;background:none;border:0}
            .home-page-main .home-hero h1{font-size:clamp(1.7rem,3vw,2.1rem);letter-spacing:0}.home-page-main .home-hero p{max-width:680px}
            .home-page-main .home-hero .actions{gap:7px}.home-page-main .cards{gap:9px}.home-page-main .card{padding:12px 14px}
            .home-page-main .home-stats{grid-template-columns:repeat(6,minmax(0,1fr));gap:8px;margin:10px 0 6px}
            .footer-home-stats{grid-template-columns:repeat(6,minmax(0,1fr));gap:8px;margin:14px 0 6px}
            .footer-home-stats .card{min-width:0;padding:9px 12px;border-radius:9px}
            .footer-home-stats .card strong{font-size:1.25rem;line-height:1.15}
            .footer-home-stats .card .muted{display:block;margin-top:3px;font-size:.72rem;line-height:1.3}
            @media(max-width:1100px){.footer-home-stats{grid-template-columns:repeat(3,minmax(0,1fr))}}
            @media(max-width:590px){.footer-home-stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px}.footer-home-stats .card{padding:8px 10px}.footer-home-stats .card .muted{font-size:.64rem}}
            .home-page-main .home-stats .card{min-width:0;padding:9px 12px;border-radius:9px}
            .home-page-main .home-stats .card strong{font-size:1.25rem;line-height:1.15;letter-spacing:0}
            .home-page-main .home-stats .card .muted{display:block;margin-top:3px;font-size:.67rem;line-height:1.25;letter-spacing:.025em}
            .home-page-main .home-visitor-note{margin:0 0 12px;font-size:.75rem}
            .home-page-main .home-columns{grid-template-columns:minmax(0,2fr) minmax(260px,1fr);gap:12px}.home-approved-panel{padding:16px}
            .home-page-main .panel h2,.download-section h2{margin-top:0;font-size:1.08rem}.home-approved-table th,.home-approved-table td{padding:9px}
            .download-hero{display:flex;align-items:end;justify-content:space-between;gap:18px;margin:0 0 14px;padding:4px 0 12px}.download-hero h1{margin:2px 0 5px}
            .download-hero .button{display:inline-flex;align-items:center;gap:7px;flex:none;white-space:nowrap}.download-hero .button svg,.download-filters button svg{width:17px;height:17px}
            .download-eyebrow{color:var(--violet);font-size:11px;font-weight:800;text-transform:uppercase}.download-filters{display:flex;align-items:center;gap:12px;margin:14px 0 18px}
            .download-filters form{position:relative;display:flex;flex:0 1 340px;min-width:170px;margin:0}.download-filters input{width:100%;height:39px;padding:8px 40px 8px 11px;background:var(--paper)}
            .download-filters button{position:absolute;right:2px;top:2px;width:35px;height:35px;padding:7px;border:0;background:transparent;color:var(--muted)}.download-filters button:hover{color:var(--violet);background:var(--violet-soft)}
            .download-categories{display:flex;align-items:center;gap:4px;overflow-x:auto;min-width:0;padding:2px 0}.download-categories a{flex:none;padding:7px 10px;border-radius:6px;color:var(--muted);font-weight:700;white-space:nowrap;text-decoration:none}
            .download-categories a:hover,.download-categories a[aria-current="page"]{background:var(--violet-soft);color:var(--violet)}
            .download-section{margin:20px 0;padding-top:14px;border-top:1px solid var(--line)}.download-section h2 small{margin-left:5px;font-size:.75rem;font-weight:400}.download-section>p{margin:4px 0 10px;color:var(--muted)}
            .download-section .downloads{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.download-section .download-card{padding:14px;gap:8px}
            .download-section .download-card-head{min-height:44px}.download-section .download-icon{width:44px;height:44px;flex-basis:44px;border-radius:6px}.download-section .download-card-head h3{font-size:1rem}
            .download-section .download-description{font-size:.87rem}.download-section .download-card-foot{gap:6px}.download-section .button{padding:6px 9px;font-size:.83rem}
            .top-nav{display:flex;align-items:center;gap:2px;min-width:0;flex-wrap:nowrap}
            .top-nav .menu-link,.top-nav summary{display:inline-flex;align-items:center;gap:7px;min-height:36px;padding:7px 9px;border-radius:6px;color:var(--muted);font-size:.92rem;font-weight:700;white-space:nowrap;text-decoration:none;cursor:pointer;list-style:none}
            .top-nav .menu-link:hover,.top-nav summary:hover,.top-nav .menu-link[aria-current="page"]{background:var(--violet-soft);color:var(--violet)}
            .top-nav .menu-system-icon{width:17px;height:17px;flex:none;stroke-width:1.9}.top-nav .menu-icon{width:20px;height:20px;flex:none;object-fit:contain}
            .home-priority-notice{width:min(1800px,calc(100% - 48px));margin:8px auto 12px;padding:14px 18px;border:2px solid #e6a700;border-left-width:7px;border-radius:10px;background:#fff8df;color:#493700;box-shadow:0 3px 12px rgba(34,45,58,.12)}
            .home-priority-notice h2{margin:0 0 5px;font-family:Impact,Haettenschweiler,'Arial Narrow Bold',sans-serif;font-size:1.12rem;color:#168a53}
            html[data-theme="dark"] .home-priority-notice h2{color:#74d59b}
            .home-priority-notice p{margin:0;line-height:1.55;white-space:normal;overflow-wrap:anywhere}
            html[data-theme="dark"] .home-priority-notice{background:#3b321c;color:#fff0bd;border-color:#d6a52f}
            html.nuke-mode .home-priority-notice{border-radius:2px;background:#fff3c4;color:#493700}
            .secondary-nav{display:flex;align-items:center;justify-content:flex-end;flex-wrap:wrap;gap:3px;width:min(1800px,calc(100% - 48px));margin:0 auto;padding:5px 0 2px}
            .secondary-nav .menu-link{display:inline-flex;align-items:center;gap:6px;min-height:30px;padding:4px 8px;border:1px solid transparent;border-radius:5px;color:var(--muted);font-size:.78rem;font-weight:650;text-decoration:none;white-space:nowrap}
            .secondary-nav .menu-link:hover,.secondary-nav .menu-link[aria-current="page"]{border-color:var(--line);background:var(--paper);color:var(--violet)}
            .secondary-nav .menu-system-icon{width:15px;height:15px;flex:none}
            .secondary-nav .menu-icon{width:17px;height:17px;flex:none;object-fit:contain}
            html[data-theme="dark"] .secondary-nav .menu-link{color:#c6d3e6}
            html[data-theme="dark"] .secondary-nav .menu-link:hover,html[data-theme="dark"] .secondary-nav .menu-link[aria-current="page"]{border-color:var(--line);background:var(--paper);color:var(--violet)}
            html.nuke-mode .secondary-nav .menu-link{border-radius:2px;color:#d5e0e9}
            html.nuke-mode .secondary-nav .menu-link:hover,html.nuke-mode .secondary-nav .menu-link[aria-current="page"]{border-color:#6f8ba2;background:#285778;color:#fff}
            .home-promo-nav{display:flex;align-items:center;justify-content:flex-end;gap:7px;width:min(1800px,calc(100% - 48px));min-height:42px;margin:0 auto;padding:5px 0;border-top:1px solid var(--line)}
            .home-promo-nav-label{margin-right:3px;color:var(--muted);font-family:ui-monospace,SFMono-Regular,Consolas,"Liberation Mono",monospace;font-size:.37rem;font-weight:700;letter-spacing:.015em;white-space:nowrap}
            .home-promo-nav a,.home-promo-nav button,.home-promo-nav summary{display:inline-flex;align-items:center;min-height:29px;padding:4px 9px;border:1px solid var(--line);border-radius:5px;background:var(--paper);color:var(--ink);font:inherit;font-size:.78rem;font-weight:700;line-height:1.25;text-decoration:none;white-space:nowrap;cursor:pointer}
            .home-promo-nav .home-promo-connect img{width:18px;height:18px;flex:none;object-fit:contain}
            .home-promo-nav a:hover,.home-promo-nav button:hover,.home-promo-nav summary:hover{border-color:var(--violet);background:var(--violet-soft);color:var(--violet)}
            .home-promo-nav .home-promo-connect{gap:8px;border-color:#326dd3;background:#326dd3;color:#fff}
            .home-promo-nav .home-promo-connect:hover{border-color:#285bb6;background:#285bb6;color:#fff}
            .home-promo-nav .home-promo-address{color:var(--muted);font-weight:500}
            .home-promo-member-actions{display:inline-flex;align-items:center;gap:7px;margin-left:auto}
            .home-promo-hubs-menu{position:relative;display:inline-flex}
            .home-promo-hubs-menu .home-promo-hubs-dropdown{position:absolute;top:100%;right:0;z-index:20;display:none;min-width:190px;padding:6px;border:1px solid var(--line);border-radius:7px;background:var(--paper);box-shadow:0 8px 20px rgb(26 29 33 / 16%)}
            .home-promo-hubs-menu:not(details):hover .home-promo-hubs-dropdown,.home-promo-hubs-menu:not(details):focus-within .home-promo-hubs-dropdown,details.home-promo-hubs-menu[open] .home-promo-hubs-dropdown{display:grid;gap:3px}
            .home-promo-hubs-menu summary::-webkit-details-marker{display:none}
            .home-promo-hubs-menu .home-promo-hubs-dropdown a{justify-content:flex-start;width:100%;border-color:transparent}
            .home-promo-hubs-menu .home-promo-hubs-dropdown a:hover{border-color:var(--line)}
            html[data-theme="dark"] .home-promo-nav{border-color:var(--line)}
            html[data-theme="dark"] .home-promo-nav a,html[data-theme="dark"] .home-promo-nav button,html[data-theme="dark"] .home-promo-nav summary{background:var(--paper);color:var(--ink)}
            html[data-theme="dark"] .home-promo-nav .home-promo-connect{background:#326dd3;color:#fff}
            html.nuke-mode .home-promo-nav{border-color:#6f8ba2}
            html.nuke-mode .home-promo-nav-label{color:#d5e0e9}
            html.nuke-mode .home-promo-nav a,html.nuke-mode .home-promo-nav button,html.nuke-mode .home-promo-nav summary{border-radius:2px;border-color:#6f8ba2;background:#1a496b;color:#fff}
            html.nuke-mode .home-promo-nav .home-promo-connect{border-color:#d5a539;background:#d5a539;color:#123b5e}
            @media(max-width:1000px){.home-promo-nav{width:calc(100% - 48px)}}
            @media(max-width:590px){.home-promo-nav{width:calc(100% - 24px);flex-wrap:wrap;gap:5px;padding:7px 0}.home-promo-nav-label{font-size:.35rem}.home-promo-nav a,.home-promo-nav button,.home-promo-nav summary{font-size:.72rem}}
            .flag-icon{width:20px;height:15px;flex:none;border:1px solid var(--line);border-radius:2px;background:linear-gradient(to bottom,#fff 50%,#dc143c 50%)}
            .header-actions{display:flex;align-items:center;gap:5px;margin-left:auto;white-space:nowrap}
            .header-actions .menu-link,.header-actions .appearance-toggle,.header-actions .background-toggle,.menu-toggle{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:36px;padding:7px 9px;border:1px solid var(--line);border-radius:6px;background:var(--paper);color:var(--ink);font-weight:700;text-decoration:none;cursor:pointer}
            .header-actions .menu-system-icon,.menu-toggle .menu-system-icon{width:17px;height:17px;flex:none}.menu-toggle{display:none}
            .header-actions .menu-link:hover,.header-actions .appearance-toggle:hover,.header-actions .background-toggle:hover,.menu-toggle:hover{border-color:var(--violet);color:var(--violet);background:var(--paper)}
            html[data-theme="dark"] .top-nav .menu-link,html[data-theme="dark"] .top-nav summary{color:#c6d3e6}
            html[data-theme="dark"] .header-actions .menu-link,html[data-theme="dark"] .header-actions .appearance-toggle,html[data-theme="dark"] .header-actions .background-toggle,html[data-theme="dark"] .menu-toggle{background:var(--paper);color:var(--ink)}
            @media(max-width:1200px){.header-actions .menu-link span{display:none}.top-inner{gap:10px}.top-nav{flex-wrap:wrap}}
            @media(max-width:1000px){.top-inner{flex-wrap:wrap}.menu-toggle{display:inline-flex;margin-left:auto}.top-nav{display:none;order:3;flex:1 0 100%;flex-wrap:wrap;padding-top:7px;border-top:1px solid var(--line)}.top-nav.is-open{display:flex}.header-actions{margin-left:0}.download-filters{flex-wrap:wrap}.download-filters form{flex:1 0 100%}.download-categories{width:100%}}
            @media(max-width:1100px){.home-page-main .home-stats{grid-template-columns:repeat(3,minmax(0,1fr))}}
            @media(max-width:900px){.home-page-main .home-columns{grid-template-columns:1fr}}
            @media(max-width:590px){.top-inner,main,footer{width:calc(100% - 24px)}}
            @media(max-width:590px){.header-actions .menu-link,.menu-toggle{width:36px;padding:7px}.menu-toggle span,.header-actions .menu-link span{display:none}}
            @media(max-width:590px){.secondary-nav{width:calc(100% - 24px)}}
            @media(max-width:590px){.home-priority-notice{width:calc(100% - 24px);padding:12px 14px}}
            @media(max-width:590px){.home-page-main{width:calc(100% - 24px)}.download-hero{align-items:flex-start;flex-direction:column;gap:12px}.download-hero .button{width:100%;justify-content:center}.download-section .downloads{grid-template-columns:1fr}}
            @media(max-width:590px){.home-page-main .home-stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px}.home-page-main .home-stats .card{padding:8px 10px}.home-page-main .home-stats .card .muted{font-size:.64rem}}
            .home-page-main .home-nuke-layout{display:flex;flex-direction:column}
            .home-page-main .home-sidebar{display:flex;flex-direction:column}
            .home-page-main .home-main{order:-1}
            .home-page-main .nuke-menu-panel,.home-page-main .nuke-stats-panel,.home-page-main .nuke-home-stats{display:none}
            html.nuke-mode{--ink:#172b3d;--muted:#526579;--line:#b8c8d6;--paper:#fff;--bg:#e7edf2;--blue:#174f7a;--violet:#174f7a;--violet-soft:#e4edf5;color-scheme:light}
            html.nuke-mode body{background:#e7edf2;font-family:Tahoma,Arial,sans-serif}
            html.nuke-mode .top{background:#123b5e;color:#fff;border-bottom:4px solid #d5a539}
            html.nuke-mode .top-inner{width:min(1800px,calc(100% - 48px));padding:10px 0}
            html.nuke-mode .brand,html.nuke-mode .top-nav .menu-link,html.nuke-mode .top-nav summary{color:#fff}
            html.nuke-mode .brand-mark{border-radius:3px}
            html.nuke-mode .top-nav .menu-link,html.nuke-mode .top-nav summary{border-radius:2px;font-size:.85rem}
            html.nuke-mode .top-nav .menu-link:hover,html.nuke-mode .top-nav summary:hover,html.nuke-mode .top-nav .menu-link[aria-current="page"],html.nuke-mode .top-nav details[open] summary{background:#285778;color:#fff}
            html.nuke-mode .header-actions .menu-link,html.nuke-mode .header-actions .appearance-toggle,html.nuke-mode .header-actions .background-toggle,html.nuke-mode .menu-toggle{border-color:#6f8ba2;border-radius:2px;background:#1a496b;color:#fff}
            html.nuke-mode .header-actions .menu-link:hover,html.nuke-mode .header-actions .appearance-toggle:hover,html.nuke-mode .header-actions .background-toggle:hover,html.nuke-mode .menu-toggle:hover{background:#285778;color:#fff}
            html.nuke-mode .google-translate button{border-radius:2px}
            html.nuke-mode main{padding-top:18px}
            html.nuke-mode .panel,html.nuke-mode .card{border:1px solid #b8c8d6;border-radius:3px;box-shadow:none}
            html.nuke-mode .panel{padding:14px;margin:10px 0}
            html.nuke-mode .panel h2{margin:-14px -14px 12px;padding:8px 11px;background:#174f7a;color:#fff;font-size:1rem}
            html.nuke-mode .table-wrap{border-radius:2px}
            html.nuke-mode th{background:#dce7ef;color:#173b57}
            html.nuke-mode tbody tr:hover{background:#edf4f8}
            html.nuke-mode button,html.nuke-mode .button{border-color:#174f7a;border-radius:2px;background:#174f7a}
            html.nuke-mode button:hover,html.nuke-mode .button:hover{border-color:#103b5e;background:#103b5e}
            html.nuke-mode .button.secondary,html.nuke-mode button.secondary{background:#fff;color:#174f7a}
            html.nuke-mode footer{border-top:4px solid #d5a539}
            html.nuke-mode .home-page-main .home-nuke-layout{display:grid;grid-template-columns:minmax(245px,310px) minmax(0,1fr);grid-template-areas:"sidebar content";align-items:start;gap:16px}
            html.nuke-mode .home-page-main .home-sidebar{display:block;grid-area:sidebar;min-width:0}
            html.nuke-mode .home-page-main .home-main{grid-area:content;min-width:0}
            html.nuke-mode .home-page-main .nuke-menu-panel{display:block}
            html.nuke-mode .home-page-main .nuke-stats-panel{display:block}
            html.nuke-mode .home-page-main .home-sidebar .panel{padding:12px}
            html.nuke-mode .home-page-main .home-sidebar .panel h2{margin:-12px -12px 10px;padding:8px 10px;font-size:.92rem}
            html.nuke-mode .home-page-main .nuke-sidebar-menu{display:grid;gap:3px}
            html.nuke-mode .home-page-main .nuke-sidebar-menu a{display:block;padding:7px 9px;border:1px solid #d2dee7;background:#f4f8fa;color:#174f7a;font-weight:700;text-decoration:none}
            html.nuke-mode .home-page-main .nuke-sidebar-menu a:hover{background:#e4edf5;text-decoration:underline}
            html.nuke-mode .home-page-main .home-sidebar .table-wrap{font-size:.82rem}
            html.nuke-mode .home-page-main .home-sidebar table{width:100%;min-width:0;table-layout:fixed}
            html.nuke-mode .home-page-main .home-sidebar th,html.nuke-mode .home-page-main .home-sidebar td{padding:6px;overflow-wrap:anywhere}
            html.nuke-mode .home-page-main .home-sidebar th:nth-child(2),html.nuke-mode .home-page-main .home-sidebar td:nth-child(2),html.nuke-mode .home-page-main .home-sidebar th:nth-child(5),html.nuke-mode .home-page-main .home-sidebar td:nth-child(5){display:none}
            html.nuke-mode .home-page-main .nuke-home-stats{display:grid;grid-template-columns:1fr;gap:5px;margin:0}
            html.nuke-mode .home-page-main .nuke-home-stats .card{display:flex;align-items:baseline;gap:9px;padding:6px 8px}
            html.nuke-mode .home-page-main .nuke-home-stats .card strong{flex:none;font-size:1.15rem}
            html.nuke-mode .home-page-main .nuke-home-stats .card .muted{font-size:.72rem;letter-spacing:0;text-transform:none}
            html.nuke-mode .footer-home-stats{display:none}
            @media(max-width:1000px){html.nuke-mode .home-page-main .home-nuke-layout{grid-template-columns:minmax(210px,270px) minmax(0,1fr);gap:10px}}
            @media(max-width:800px){html.nuke-mode .home-page-main .home-nuke-layout{grid-template-columns:1fr;grid-template-areas:"content" "sidebar"}}
            @media(max-width:590px){html.nuke-mode .top-inner{width:calc(100% - 24px)}}
            html[data-theme="dark"] body{background-color:#08111e;background-image:linear-gradient(rgba(7,15,27,.56),rgba(7,15,27,.72)),var(--site-background-image,url("assets/site-background.png"));background-position:center center;background-size:cover;background-attachment:fixed;background-repeat:no-repeat}
            html[data-theme="dark"] .top,html[data-theme="dark"] .panel,html[data-theme="dark"] .card,html[data-theme="dark"] .admin-toolbar{background-color:rgba(23,38,56,.82)}
            html[data-theme="dark"] th{background-color:rgba(27,43,62,.9)}
            html[data-theme="dark"] tbody tr:nth-child(even){background-color:rgba(20,35,55,.62)}
            html[data-theme="dark"] tbody tr:hover{background-color:rgba(29,48,69,.82)}
            html[data-theme="dark"] .home-approved-table tbody tr:nth-child(even),html[data-theme="dark"] .global-hublist-table tbody tr:nth-child(even){background-color:rgba(20,35,55,.62)}
            html[data-theme="dark"] .home-approved-table tbody tr:hover,html[data-theme="dark"] .global-hublist-table tbody tr:hover{background-color:rgba(29,48,69,.82)}
            .header-actions #background-toggle{display:none}
            html[data-theme="dark"] .header-actions #background-toggle{display:inline-flex}
            @media(max-width:1200px){#background-toggle span{display:none}}
            @media(max-width:590px){.header-actions #background-toggle{width:36px;padding:7px}}
        </style>
        <script>
            let appearance = <?= json_encode($christmasMode ? 'christmas' : 'dark') ?>;
            try {
                const defaultAppearanceVersion = 'dark-background-2026-11';
                if (localStorage.getItem('hublist-default-appearance') !== defaultAppearanceVersion) {
                    appearance = 'dark';
                    localStorage.setItem('hublist-default-appearance', defaultAppearanceVersion);
                    localStorage.removeItem('hublist-appearance');
                    localStorage.removeItem('hublist-theme');
                    localStorage.removeItem('hublist-christmas-theme');
                } else {
                    const savedAppearance = localStorage.getItem('hublist-appearance');
                    const savedTheme = localStorage.getItem('hublist-theme');
                    const savedChristmasTheme = localStorage.getItem('hublist-christmas-theme');
                    if (['light', 'dark', 'christmas', 'nuke'].includes(savedAppearance)) appearance = savedAppearance;
                    else if (savedChristmasTheme === 'on') appearance = 'christmas';
                    else if (savedTheme === 'dark' || savedTheme === 'light') appearance = savedTheme;
                    else if (savedChristmasTheme === 'off') appearance = 'light';
                }
            } catch (error) {
                console.warn('Hublist appearance preference could not be loaded.', error);
            }
            document.documentElement.dataset.theme = appearance === 'dark' ? 'dark' : 'light';
            document.documentElement.classList.toggle('christmas-mode', appearance === 'christmas');
            document.documentElement.classList.toggle('nuke-mode', appearance === 'nuke');
        </script>
        <script src="lucide.min.js" defer></script>
        <script>document.addEventListener('DOMContentLoaded', () => window.lucide?.createIcons());</script>
    </head>
    <?php
    $primaryItems = [];
    $moreItems = [];
    $connectItems = [];
    $hostingMenuItem = null;
    foreach (navigation_items() as $item) {
        if ($item['item_key'] === 'hosting') {
            $hostingMenuItem = $item;
        } elseif (in_array($item['item_key'], ['home', 'stats', 'download'], true)) {
            $primaryItems[] = $item;
        } elseif (str_starts_with((string) ($item['item_key'] ?? ''), 'promo_')) {
            $connectItems[] = $item;
        } else {
            $moreItems[] = $item;
        }
    }
    if ($hostingMenuItem !== null) {
        $downloadPosition = count($primaryItems);
        foreach ($primaryItems as $index => $item) {
            if ($item['item_key'] === 'download') {
                $downloadPosition = $index;
                break;
            }
        }
        array_splice($primaryItems, $downloadPosition, 0, [$hostingMenuItem]);
    }
    $menuIcons = ['home' => 'house', 'search' => 'search', 'global_hublist' => 'globe',
        'download' => 'download', 'hosting' => 'server', 'add_hub' => 'circle-plus',
        'feed' => 'rss', 'about' => 'info', 'faq' => 'circle-help', 'rules' => 'scroll-text', 'articles' => 'newspaper',
        'contact' => 'mail', 'admin' => 'shield'];
    $currentPath = basename((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
    ?>
    <body<?= $isAdminPage ? ' class="admin-page"' : '' ?>><div class="christmas-snow" aria-hidden="true"></div><div class="top"><div class="top-inner">
    <?php if ($isAdminPage): ?>
    <div class="admin-brand-summary">
        <a class="brand" href="index.php" aria-label="<?= e($siteName) ?>"><span class="brand-mark"><img src="assets/hublist-logo.png" alt="" width="126" height="126" decoding="async"></span></a>
        <?php if (is_array($GLOBALS['admin_header_context'] ?? null)): $adminHeader = $GLOBALS['admin_header_context']; ?>
            <div class="admin-brand-identity">
                <span class="admin-brand-title">Panel administracyjny</span>
                <h1><?= e($adminHeader['title']) ?></h1>
                <p>Zalogowano jako <?= e($adminHeader['signed_in']) ?><?php if (is_string($adminHeader['last_login'])): ?> · Ostatnie logowanie: <?= e($adminHeader['last_login']) ?><?php endif; ?></p>
            </div>
        <?php endif; ?>
        <?php if (is_array($GLOBALS['admin_dashboard_stats'] ?? null)): ?>
            <section class="admin-top-stats" aria-label="Stan serwisu"><?php foreach ($GLOBALS['admin_dashboard_stats'] as $stat): ?>
                <div class="admin-top-stat"><strong><?= e((string) $stat['value']) ?></strong><span><?= e($stat['label']) ?></span></div>
            <?php endforeach; ?></section>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <?php if (($site['site_logo_enabled'] ?? '0') === '1'): ?>
    <a class="brand" href="index.php" aria-label="<?= e($siteName) ?>"><span class="brand-mark"><img src="assets/hublist-logo.png" alt="" width="126" height="126" decoding="async"></span></a>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($primaryItems !== []): ?>
    <button class="menu-toggle" id="menu-toggle" type="button" aria-expanded="false" aria-controls="main-nav" aria-label="Otwórz menu" title="Menu"><i class="menu-system-icon" data-lucide="menu" aria-hidden="true"></i></button>
    <nav class="top-nav" id="main-nav" aria-label="Menu główne">
    <?php foreach ($primaryItems as $item): $icon = menu_image_path($item['icon_path']); $key = $item['item_key'];
        $itemPath = (string) parse_url($item['url'], PHP_URL_PATH);
        $active = ($currentPath === $itemPath || ($key === 'articles' && $currentPath === 'article.php'))
            && ($key !== 'polish_hubs' || isset($_GET['polish']))
            && ($key !== 'global_hublist' || !isset($_GET['polish'])); ?>
        <a class="menu-link<?= $key === 'stats' ? ' nav-stats' : '' ?>" href="<?= e($item['url']) ?>" <?= $active ? 'aria-current="page"' : '' ?>>
            <?php if ($key === 'stats'): ?><img class="menu-icon" src="assets/stats-chart-color.svg?v=20261104" alt=""><?php elseif ($key === 'global_hublist'): ?><img class="menu-icon" src="assets/global-globe-color.svg?v=20261104" alt=""><?php elseif ($icon !== null): ?><img class="menu-icon" src="<?= e($icon) ?>" alt=""><?php elseif ($key === 'polish_hubs'): ?><span class="flag-icon" aria-hidden="true"></span><?php else: ?><i class="menu-system-icon" data-lucide="<?= e($menuIcons[$key] ?? 'link') ?>" aria-hidden="true"></i><?php endif; ?><span><?= e($item['label']) ?></span>
        </a>
    <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <div class="header-actions">
        <?php if ($adminSignedIn): ?>
            <a class="menu-link" href="admin.php" title="Zalogowano jako <?= e($adminName) ?> — panel administratora" aria-label="Zalogowano jako <?= e($adminName) ?>; otwórz panel administratora"><i class="menu-system-icon" data-lucide="shield-check" aria-hidden="true"></i><span>Zalogowano: <?= e($adminName) ?></span></a>
        <?php else: ?>
            <a class="menu-link" href="<?= $member !== null ? 'account.php' : 'login.php' ?>" title="<?= $member !== null ? 'Moje konto' : 'Zaloguj / rejestracja' ?>" aria-label="<?= $member !== null ? 'Moje konto' : 'Zaloguj / rejestracja' ?>"><i class="menu-system-icon" data-lucide="user-round" aria-hidden="true"></i><span><?= $member !== null ? 'Moje konto' : 'Zaloguj się' ?></span></a>
        <?php endif; ?>
        <div class="google-translate header-translate" id="google_translate_element"><button type="button" id="load-google-translate" aria-label="Wybierz język witryny">🌐 Język</button></div><button class="background-toggle" id="background-toggle" type="button" aria-label="Zmień tło strony" title="Zmień tło strony"><i class="menu-system-icon" data-lucide="image" aria-hidden="true"></i><span>Zmień tło</span></button><button class="appearance-toggle" id="appearance-toggle" type="button" aria-label="Zmień wygląd strony">☀ Jasny</button></div></div>
    <?php if (!$isAdminPage && $moreItems !== []): ?>
    <nav class="secondary-nav" aria-label="Pozostałe strony">
        <?php foreach ($moreItems as $item): $icon = menu_image_path($item['icon_path']); $key = $item['item_key'];
            $itemPath = (string) parse_url($item['url'], PHP_URL_PATH);
            $active = $currentPath === $itemPath || ($key === 'articles' && $currentPath === 'article.php'); ?>
            <a class="menu-link" href="<?= e($item['url']) ?>" <?= $active ? 'aria-current="page"' : '' ?>>
                <?php if ($key === 'stats'): ?><img class="menu-icon" src="assets/stats-chart-color.svg?v=20261104" alt=""><?php elseif ($key === 'global_hublist'): ?><img class="menu-icon" src="assets/global-globe-color.svg?v=20261104" alt=""><?php elseif ($icon !== null): ?><img class="menu-icon" src="<?= e($icon) ?>" alt=""><?php else: ?><i class="menu-system-icon" data-lucide="<?= e($menuIcons[$key] ?? 'link') ?>" aria-hidden="true"></i><?php endif; ?>
                <span><?= e($item['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <?php if (!$isAdminPage && $connectItems !== []): ?>
    <nav class="home-promo-nav" aria-label="Połącz z hubem Hublist.pl">
        <?php if ($member === null && !$adminSignedIn): ?>
        <?php foreach ($connectItems as $item):
            $icon = menu_image_path($item['icon_path']);
            if ($item['item_key'] === 'promo_hub_connect'): ?>
                <span class="home-promo-nav-label">Dołącz do sieci:</span>
            <?php elseif ($item['item_key'] === 'promo_reg_address'): ?>
                <span class="home-promo-nav-label">Serwer REG:</span>
            <?php endif; ?>
            <?php if ($item['item_type'] === 'copy'): ?>
                <button class="copy-code<?= $item['item_key'] === 'promo_reg_address' ? ' home-promo-address' : '' ?>" type="button" data-copy="<?= e($item['url']) ?>"><?= e($item['label']) ?></button>
            <?php else: ?>
                <a class="<?= $item['item_key'] === 'promo_hub_connect' ? 'home-promo-connect' : '' ?>" href="<?= e($item['url']) ?>">
                    <?php if ($item['item_key'] === 'promo_hub_connect'): ?><img src="assets/dc-client-icons/dcplusplus.png" alt=""><?php elseif ($icon !== null): ?><img src="<?= e($icon) ?>" alt=""><?php endif; ?>
                    <?= e($item['label']) ?>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($adminSignedIn): ?>
            <span class="home-promo-member-actions">
                <a href="admin.php?tab=profile" aria-label="Otwórz profil administratora">Profil administratora</a>
                <a href="admin.php?tab=hubs" aria-label="Pokaż huby administratora">Huby administratora</a>
            </span>
        <?php elseif ($member !== null && $member['status'] === 'approved'): ?>
            <span class="home-promo-member-actions">
                <a href="account.php" aria-label="Otwórz mój profil">Mój profil</a>
                <details class="home-promo-hubs-menu">
                    <summary>WinVerliHub</summary>
                    <span class="home-promo-hubs-dropdown">
                        <a href="winverli_orders.php?view=mine">Moje huby</a>
                        <a href="winverli_orders.php?view=order">Zamów hub</a>
                        <a href="winverli_recovery.php">Odzyskaj hub</a>
                    </span>
                </details>
                <span class="home-promo-hubs-menu">
                    <a href="my_hubs.php" aria-haspopup="true" aria-label="Pokaż moje huby i dostępne działania">Moje huby</a>
                    <span class="home-promo-hubs-dropdown">
                        <a href="my_hubs.php">Lista moich hubów</a>
                        <a href="add_hub.php">Dodaj hub</a>
                        <a href="my_hubs.php#recover-hub">Odzyskaj hub</a>
                    </span>
                </span>
            </span>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php if (!$isAdminPage && in_array($currentPath, ['', 'index.php'], true)
        && trim((string) ($site['home_notice_message'] ?? '')) !== ''): ?>
    <section class="home-priority-notice" role="status" aria-label="Ważna informacja">
        <?php if (trim((string) ($site['home_notice_title'] ?? '')) !== ''): ?>
            <h2><?= e((string) $site['home_notice_title']) ?></h2>
        <?php endif; ?>
        <p><?= nl2br(e((string) $site['home_notice_message'])) ?></p>
    </section>
    <?php endif; ?>
    <?php if ($adminImpersonation !== null): ?>
    <section class="home-priority-notice" role="status" aria-label="Impersonacja użytkownika">
        <p>Jesteś zalogowany jako użytkownik <strong><?= e((string) ($adminImpersonation['target_display_name'] ?? $adminImpersonation['target_username'])) ?></strong> (@<?= e((string) $adminImpersonation['target_username']) ?>). Działania są wykonywane na tym koncie.</p>
        <form method="post" action="admin.php">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="stop_user_impersonation">
            <button class="secondary" type="submit">Zakończ i wróć do administratora</button>
        </form>
    </section>
    <?php endif; ?>
    </div>
    <script>const menuToggle = document.getElementById('menu-toggle'); if (menuToggle) menuToggle.addEventListener('click', function () { const open = document.getElementById('main-nav').classList.toggle('is-open'); this.setAttribute('aria-expanded', String(open)); });</script>
    <?php
}

function public_visitor_summary(PDO $pdo): array
{
    $year = gmdate('Y');
    $cached = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='public_visitor_summary'")->fetchColumn();
    $summary = is_string($cached) ? json_decode($cached, true) : null;
    if (is_array($summary) && isset($summary['updated_at'], $summary['unique_ips_24h'],
        $summary['unique_ips_365d'], $summary['registered_members'], $summary['active_sessions'],
        $summary['views_24h'], $summary['views_30d'], $summary['sessions_30d'], $summary['views_year'], $summary['year'])
        && $summary['year'] === $year
        && is_int($summary['updated_at']) && $summary['updated_at'] > time() - 60) {
        return $summary;
    }

    $summary = $pdo->query("SELECT
        (SELECT COUNT(*) FROM visitor_sessions WHERE last_seen >= UTC_TIMESTAMP() - INTERVAL 5 MINUTE) AS active_sessions,
        (SELECT COUNT(*) FROM visitor_sessions WHERE last_seen >= UTC_TIMESTAMP() - INTERVAL 30 DAY) AS sessions_30d,
        (SELECT COUNT(*) FROM visitor_history WHERE visited_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR) AS views_24h,
        (SELECT COUNT(*) FROM visitor_history WHERE visited_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY) AS views_30d,
        (SELECT COUNT(DISTINCT ip_address) FROM visitor_history WHERE visited_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR) AS unique_ips_24h,
        (SELECT COUNT(DISTINCT ip_address) FROM visitor_history WHERE visited_at >= UTC_TIMESTAMP() - INTERVAL 365 DAY) AS unique_ips_365d,
        (SELECT COUNT(*) FROM users WHERE status='approved') AS registered_members"
    )->fetch();
    $annualViews = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');
    $annualViews->execute(['visitor_views_year_' . $year]);
    $storedAnnualViews = $annualViews->fetchColumn();
    if ($storedAnnualViews === false) {
        $availableViews = $pdo->prepare('SELECT COUNT(*) FROM visitor_history WHERE visited_at>=? AND visited_at<?');
        $availableViews->execute([$year . '-01-01 00:00:00', ((int) $year + 1) . '-01-01 00:00:00']);
        $storedAnnualViews = $availableViews->fetchColumn();
    }
    $summary['views_year'] = (int) $storedAnnualViews;
    $summary['year'] = $year;
    $summary['updated_at'] = time();
    $stmt = $pdo->prepare("INSERT INTO app_settings (setting_key,setting_value) VALUES ('public_visitor_summary',?)
        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    $stmt->execute([json_encode($summary, JSON_THROW_ON_ERROR)]);
    return $summary;
}

function page_end(?array $homeStats = null): void
{
    $site = site_settings();
    $siteName = trim((string) $site['site_name']) ?: 'Hublist.pl';
    $showMessengerButton = basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'index.php';
    $cookieBannerEnabled = ($site['cookie_banner_enabled'] ?? '1') === '1';
    $cookieAnalyticsEnabled = $cookieBannerEnabled && ($site['cookie_analytics_enabled'] ?? '1') === '1';
    $visitorSummary = null;
    if ($cookieAnalyticsEnabled) {
        $visitorSummary = public_visitor_summary(db());
    }
    $socialLinks = [];
    foreach (social_platforms() as $platform => [$label, $icon, $domain]) {
        $url = trim((string) ($site['social_' . $platform] ?? ''));
        if ($url !== '' && valid_social_profile_url($url, $domain)) {
            $socialLinks[] = [$label, $icon, $url];
        }
    }
    $cookieConsentDays = filter_var($site['cookie_consent_days'] ?? '180', FILTER_VALIDATE_INT);
    if ($cookieConsentDays === false || $cookieConsentDays < 30 || $cookieConsentDays > 365) {
        $cookieConsentDays = 180;
    }
    ?>
    <style>
        .cookie-consent{position:fixed;z-index:1000;right:18px;bottom:18px;width:min(560px,calc(100% - 36px));padding:18px;border:1px solid var(--line);border-radius:12px;background:var(--paper);color:var(--ink);box-shadow:0 12px 40px #10294433}
        .cookie-consent[hidden]{display:none}.cookie-consent h2{margin:0 0 8px}.cookie-consent p{margin:0 0 12px}.cookie-consent .actions{justify-content:flex-end}
        .footer-visits{display:flex;flex-wrap:wrap;gap:8px 22px;font-variant-numeric:tabular-nums}.footer-visits strong{color:var(--ink)}
        .footer-socials{display:flex;flex-wrap:wrap;align-items:center;gap:8px 22px;margin:14px 0}.footer-socials a,.footer-socials .hub-social-unlinked{display:inline-flex;align-items:center;gap:7px;min-height:32px}.footer-socials .hub-social-unlinked{opacity:.4}.footer-socials svg{width:18px;height:18px;flex:none}
        .cookie-settings-link{position:fixed;z-index:999;right:16px;bottom:14px;padding:7px 10px;border:1px solid var(--line);border-radius:6px;background:var(--paper);color:var(--ink);font-size:.8rem}
        .messenger-fab{position:fixed;z-index:998;right:20px;bottom:68px;display:grid;width:58px;height:58px;place-items:center;border:0;border-radius:50%;background:#0866ff;box-shadow:0 5px 18px #001b4d55;color:#fff;text-decoration:none;transition:transform .18s ease,box-shadow .18s ease}
        .messenger-fab:hover{transform:translateY(-2px);background:#0866ff;box-shadow:0 8px 24px #001b4d66}
        .messenger-fab:focus-visible{outline:3px solid #fff;outline-offset:3px}
        .messenger-fab svg{width:34px;height:34px}
        @media(max-width:600px){.cookie-consent{right:10px;bottom:10px;width:calc(100% - 20px)}.cookie-consent .actions{justify-content:flex-start}.messenger-fab{right:14px;bottom:66px;width:54px;height:54px}}
        @media(prefers-reduced-motion:reduce){.messenger-fab{transition:none}}
    </style>
    <footer><div class="footer-brand"><p><strong><?= e($siteName) ?></strong> — polska hublista Direct Connect. Łączymy społeczność, promujemy otwarte huby i wspieramy polską scenę DC.</p>
        <?php if ($homeStats !== null): ?>
            <section class="cards footer-home-stats" aria-label="Statystyki listy">
                <div class="card"><strong><?= number_format((int) ($homeStats['total'] ?? 0), 0, ',', ' ') ?></strong><span class="muted">zatwierdzonych hubów</span></div>
                <div class="card"><strong class="ok"><?= number_format((int) ($homeStats['online'] ?? 0), 0, ',', ' ') ?></strong><span class="muted">ostatnio dostępnych</span></div>
                <div class="card"><strong><?= number_format((int) ($homeStats['secure'] ?? 0), 0, ',', ' ') ?></strong><span class="muted">zatwierdzonych z poprawnym certyfikatem TLS</span></div>
                <div class="card"><strong><?= number_format((int) ($homeStats['pending'] ?? 0), 0, ',', ' ') ?></strong><span class="muted">zgłoszeń oczekujących</span></div>
                <div class="card"><strong><?= number_format((int) ($homeStats['unique_visitors'] ?? 0), 0, ',', ' ') ?></strong><span class="muted">unikalnych sesji dziś</span></div>
                <div class="card"><strong><?= number_format((int) ($homeStats['active_visitors'] ?? 0), 0, ',', ' ') ?></strong><span class="muted">aktywnych gości (ostatnie 5 min)</span></div>
            </section>
            <p class="muted home-visitor-note">Statystyki odwiedzin obejmują osoby, które zaakceptowały analityczne pliki cookie. Unikatowe wejścia są szacowane na podstawie adresu IP, więc osoby korzystające ze wspólnego łącza mogą być liczone łącznie.</p>
        <?php endif; ?>
        <?php if (is_array($visitorSummary)): ?>
            <div class="footer-visits" aria-label="Statystyki odwiedzin">
                <span>Aktywne sesje (5 min): <strong><?= number_format((int) $visitorSummary['active_sessions'], 0, ',', ' ') ?></strong></span>
                <span>Zarejestrowani użytkownicy: <strong><?= number_format((int) $visitorSummary['registered_members'], 0, ',', ' ') ?></strong></span>
                <span>Unikatowe IP (24 godz.): <strong><?= number_format((int) $visitorSummary['unique_ips_24h'], 0, ',', ' ') ?></strong></span>
                <span>Unikatowe IP (365 dni): <strong><?= number_format((int) $visitorSummary['unique_ips_365d'], 0, ',', ' ') ?></strong></span>
                <span>Sesje (30 dni): <strong><?= number_format((int) $visitorSummary['sessions_30d'], 0, ',', ' ') ?></strong></span>
                <span>Odsłony (24 godz.): <strong><?= number_format((int) $visitorSummary['views_24h'], 0, ',', ' ') ?></strong></span>
                <span>Odsłony (30 dni): <strong><?= number_format((int) $visitorSummary['views_30d'], 0, ',', ' ') ?></strong></span>
                <span>Odsłony (rok <?= e($visitorSummary['year']) ?>): <strong><?= number_format((int) $visitorSummary['views_year'], 0, ',', ' ') ?></strong></span>
            </div>
            <p class="muted">Liczymy tylko wizyty osób, które zgodziły się na statystyki. Aktywność oznacza kontakt w ostatnich 5 minutach; dane aktualizują się co minutę. Szczegółowa historia odsłon jest przechowywana do 12 miesięcy. Unikatowe IP nie oznacza liczby konkretnych osób — kilka osób za jednym łączem może mieć ten sam adres.</p>
        <?php else: ?><p class="muted">Statystyki odwiedzin są wyłączone.</p><?php endif; ?>
        <?php if ($socialLinks !== []): ?><nav class="footer-socials" aria-label="Media społecznościowe">
            <?php foreach ($socialLinks as [$label, $icon, $url]): ?><a href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer"><i data-lucide="<?= e($icon) ?>" aria-hidden="true"></i><?= e($label) ?></a><?php endforeach; ?>
        </nav><?php endif; ?>
        <p><a href="about.php">O serwisie</a> · <a href="faq.php">FAQ</a> · <a href="rules.php">Regulamin</a> · <a href="privacy.php">Prywatność</a> · <a href="cookies.php">Polityka ciasteczek</a> · <a href="download.php">Pobieralnia</a> · <a href="admin.php">Administracja</a></p><p class="footer-rights">© <?= date('Y') ?> <?= e($siteName) ?>. <strong>Wszelkie prawa zastrzeżone</strong> do oryginalnych treści, projektu graficznego, logo i układu serwisu. Kopiowanie lub ponowne publikowanie całości serwisu albo jego istotnych części wymaga zgody administratora. Nazwy, znaki i oprogramowanie podmiotów trzecich należą do ich właścicieli.</p></div></footer>
    <?php if ($showMessengerButton): ?>
        <a class="messenger-fab" href="https://m.me/61596240273105" target="_blank" rel="noopener noreferrer"
            aria-label="Napisz wiadomość do PPsa Ppsasoft w Messengerze" title="Napisz do nas na Messengerze">
            <svg viewBox="0 0 48 48" aria-hidden="true" focusable="false">
                <path fill="#fff" d="M24 5C13.5 5 5 12.8 5 22.4c0 5.2 2.5 9.8 6.6 12.8L10 43l8.4-4.4c1.8.5 3.7.7 5.6.7 10.5 0 19-7.8 19-17.4S34.5 5 24 5z"/>
                <path fill="#0866ff" d="m15 27 7-7 4 4 7-4-7 8-4-4-7 3z"/>
            </svg>
        </a>
    <?php endif; ?>
    <a class="cookie-settings-link" href="cookies.php#settings" id="cookie-settings-link" <?= $cookieBannerEnabled ? '' : 'hidden' ?>>Ustawienia ciasteczek</a>
    <section class="cookie-consent" id="cookie-consent" role="dialog" aria-labelledby="cookie-consent-title" aria-describedby="cookie-consent-description" hidden>
        <h2 id="cookie-consent-title">Ciasteczka i prywatność</h2>
        <p id="cookie-consent-description">Aby korzystać z pozostałych stron serwisu, zaakceptuj ciasteczka. Wybór „Tylko niezbędne” pozostawia dostęp do strony „O serwisie” i publicznych artykułów. Serwis używa niezbędnego ciasteczka sesyjnego do logowania, bezpieczeństwa i formularzy. <?php if ($cookieAnalyticsEnabled): ?>Za Twoją zgodą zapisujemy także statystyki odwiedzin (IP, przeglądarka i odwiedzane strony).<?php else: ?>Opcjonalne statystyki odwiedzin są obecnie wyłączone.<?php endif; ?> <?php if (site_cookie_consent_accepted()): ?>Szczegóły opisujemy w <a href="cookies.php">Polityce ciasteczek</a>.<?php else: ?>Polityka ciasteczek będzie dostępna po zaakceptowaniu ciasteczek.<?php endif; ?></p>
        <div class="actions">
            <button class="secondary" type="button" data-cookie-choice="necessary">Tylko niezbędne</button>
            <button type="button" data-cookie-choice="analytics"><?= $cookieAnalyticsEnabled ? 'Akceptuję ciasteczka i statystyki' : 'Akceptuję ciasteczka i przechodzę dalej' ?></button>
        </div>
    </section>
    <button class="christmas-audio-toggle" id="christmas-audio-toggle" type="button" aria-pressed="false">♫ Włącz świąteczne dzwonki</button>
    <script>
        const christmasAudioButton = document.getElementById('christmas-audio-toggle');
        let christmasAudioContext = null;
        let christmasAudioTimer = null;
        if (christmasAudioButton) {
            const playChristmasPhrase = () => {
                const notes = [784, 988, 1175, 988, 880, 1047, 1319, 1047];
                const start = christmasAudioContext.currentTime;
                notes.forEach((frequency, index) => {
                    const oscillator = christmasAudioContext.createOscillator();
                    const gain = christmasAudioContext.createGain();
                    const noteStart = start + index * 0.32;
                    oscillator.type = 'sine';
                    oscillator.frequency.value = frequency;
                    gain.gain.setValueAtTime(0.0001, noteStart);
                    gain.gain.exponentialRampToValueAtTime(0.12, noteStart + 0.025);
                    gain.gain.exponentialRampToValueAtTime(0.0001, noteStart + 0.28);
                    oscillator.connect(gain);
                    gain.connect(christmasAudioContext.destination);
                    oscillator.start(noteStart);
                    oscillator.stop(noteStart + 0.3);
                });
            };
            christmasAudioButton.addEventListener('click', async () => {
                if (christmasAudioTimer !== null) {
                    window.clearInterval(christmasAudioTimer);
                    christmasAudioTimer = null;
                    christmasAudioContext.suspend();
                    christmasAudioButton.textContent = '♫ Włącz świąteczne dzwonki';
                    christmasAudioButton.setAttribute('aria-pressed', 'false');
                    return;
                }
                try {
                    const AudioContextConstructor = window.AudioContext || window.webkitAudioContext;
                    if (!AudioContextConstructor) throw new Error('Przeglądarka nie obsługuje dźwięku Web Audio.');
                    christmasAudioContext = christmasAudioContext || new AudioContextConstructor();
                    await christmasAudioContext.resume();
                    playChristmasPhrase();
                    christmasAudioTimer = window.setInterval(playChristmasPhrase, 3200);
                    christmasAudioButton.textContent = '♫ Wyłącz świąteczne dzwonki';
                    christmasAudioButton.setAttribute('aria-pressed', 'true');
                } catch (error) {
                    christmasAudioButton.textContent = 'Dźwięk niedostępny';
                    christmasAudioButton.title = error.message;
                    console.warn('Christmas chime playback could not start.', error);
                }
            });
        }
        const cookieConsentKey = 'hublist_cookie_consent';
        const cookieSettings = {
            bannerEnabled: <?= json_encode($cookieBannerEnabled) ?>,
            analyticsEnabled: <?= json_encode($cookieAnalyticsEnabled) ?>,
            consentDays: <?= (int) $cookieConsentDays ?>
        };
        const cookieConsent = document.getElementById('cookie-consent');
        const cookieSettingsLink = document.getElementById('cookie-settings-link');
        const getCookieConsent = () => {
            const cookie = document.cookie.split('; ').find((item) => item.startsWith(cookieConsentKey + '='));
            if (!cookie) return null;
            try {
                const value = decodeURIComponent(cookie.split('=').slice(1).join('='));
                return ['analytics', 'necessary'].includes(value) ? value : null;
            } catch (error) {
                console.warn('Hublist cookie consent value could not be read.', error);
                return null;
            }
        };
        const saveCookieConsent = (choice) => {
            if (!['analytics', 'necessary'].includes(choice)) return;
            const secure = window.location.protocol === 'https:' ? '; Secure' : '';
            const maxAge = cookieSettings.consentDays * 86400;
            document.cookie = cookieConsentKey + '=' + encodeURIComponent(choice)
                + '; Path=/; Max-Age=' + maxAge + '; SameSite=Lax' + secure;
            if (choice === 'analytics') {
                const continueTo = new URLSearchParams(window.location.search).get('continue');
                if (continueTo) {
                    const target = new URL(continueTo, window.location.origin);
                    if (target.origin === window.location.origin) {
                        window.location.assign(target.pathname + target.search + target.hash);
                        return;
                    }
                }
            }
            window.location.reload();
        };
        if (cookieSettings.bannerEnabled && getCookieConsent() !== 'analytics') cookieConsent.hidden = false;
        if (window.location.hash === '#settings' && cookieSettings.bannerEnabled) cookieConsent.hidden = false;
        cookieSettingsLink.addEventListener('click', (event) => {
            if (cookieSettings.bannerEnabled) {
                event.preventDefault();
                cookieConsent.hidden = false;
                cookieConsent.scrollIntoView({behavior: 'smooth', block: 'end'});
            }
        });
        cookieConsent.querySelectorAll('[data-cookie-choice]').forEach((button) => {
            button.addEventListener('click', () => {
                const choice = button.dataset.cookieChoice;
                saveCookieConsent(choice);
            });
        });
        function visitorAnalyticsAllowed() {
            return cookieSettings.bannerEnabled && cookieSettings.analyticsEnabled && getCookieConsent() === 'analytics';
        }
        const appearanceToggle = document.getElementById('appearance-toggle');
        const backgroundToggle = document.getElementById('background-toggle');
        const siteBackgrounds = [
            {id: 'satellite', label: 'Satelita nad Ziemią', path: 'assets/site-background.png'},
            {id: 'satellite-deep', label: 'Satelita w głębokim kosmosie', path: 'assets/background-satellite-deep.png'},
            {id: 'network-devices', label: 'Połączone komputery i serwery', path: 'assets/background-network-devices.png'},
            {id: 'network-users', label: 'Sieć użytkowników', path: 'assets/background-network-users.png'},
            {id: 'network-nodes', label: 'Abstrakcyjna sieć węzłów', path: 'assets/background-network-nodes.png'}
        ];
        let currentBackground = siteBackgrounds[0];
        try {
            const savedBackground = localStorage.getItem('hublist-background');
            currentBackground = siteBackgrounds.find((background) => background.id === savedBackground) ?? currentBackground;
        } catch (error) {
            console.warn('Hublist background preference could not be loaded.', error);
        }
        const applyBackground = (background) => {
            document.documentElement.style.setProperty('--site-background-image', 'url("' + background.path + '")');
            backgroundToggle.setAttribute('aria-label', 'Zmień tło strony. Aktualne tło: ' + background.label + '.');
            backgroundToggle.title = 'Aktualne tło: ' + background.label + '. Kliknij, aby zmienić.';
        };
        applyBackground(currentBackground);
        backgroundToggle.addEventListener('click', () => {
            const currentIndex = siteBackgrounds.findIndex((background) => background.id === currentBackground.id);
            currentBackground = siteBackgrounds[(currentIndex + 1) % siteBackgrounds.length];
            applyBackground(currentBackground);
            try {
                localStorage.setItem('hublist-background', currentBackground.id);
            } catch (error) {
                console.warn('Hublist background preference could not be saved.', error);
            }
        });
        const appearanceModes = ['light', 'dark', 'christmas', 'nuke'];
        const appearanceLabels = {light: '☀ Jasny', dark: '☾ Ciemny', christmas: '✦ Świąteczny', nuke: '▦ Nuke'};
        const currentAppearance = () => document.documentElement.classList.contains('christmas-mode')
            ? 'christmas'
            : (document.documentElement.classList.contains('nuke-mode')
                ? 'nuke'
                : (document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light'));
        const applyAppearance = (appearance) => {
            document.documentElement.dataset.theme = appearance === 'dark' ? 'dark' : 'light';
            document.documentElement.classList.toggle('christmas-mode', appearance === 'christmas');
            document.documentElement.classList.toggle('nuke-mode', appearance === 'nuke');
            appearanceToggle.textContent = appearanceLabels[appearance];
            appearanceToggle.setAttribute('aria-label', 'Aktualny wygląd: ' + appearanceLabels[appearance] + '. Zmień wygląd strony.');
            appearanceToggle.title = 'Aktualny wygląd: ' + appearanceLabels[appearance] + '. Kliknij, aby przełączyć.';
        };
        applyAppearance(currentAppearance());
        appearanceToggle.addEventListener('click', () => {
            const current = currentAppearance();
            const nextAppearance = appearanceModes[(appearanceModes.indexOf(current) + 1) % appearanceModes.length];
            applyAppearance(nextAppearance);
            try {
                localStorage.setItem('hublist-appearance', nextAppearance);
                localStorage.setItem('hublist-theme', nextAppearance === 'dark' ? 'dark' : 'light');
                localStorage.setItem('hublist-christmas-theme', nextAppearance === 'christmas' ? 'on' : 'off');
            } catch (error) {
                console.warn('Hublist appearance preference could not be saved.', error);
            }
            if (nextAppearance !== 'christmas' && christmasAudioTimer !== null) {
                window.clearInterval(christmasAudioTimer);
                christmasAudioTimer = null;
                christmasAudioContext.suspend().catch(error =>
                    console.warn('Christmas chime playback could not be stopped.', error));
                christmasAudioButton.textContent = '♫ Włącz świąteczne dzwonki';
                christmasAudioButton.setAttribute('aria-pressed', 'false');
            }
        });
        const translateButton = document.getElementById('load-google-translate');
        if (translateButton) {
            translateButton.addEventListener('click', () => {
                translateButton.disabled = true;
                translateButton.textContent = 'Ładowanie języków…';
                window.googleTranslateElementInit = () => {
                    if (!window.google || !window.google.translate) {
                        translateButton.disabled = false;
                        translateButton.textContent = 'Nie udało się załadować — spróbuj ponownie';
                        return;
                    }
                    try {
                        new window.google.translate.TranslateElement({
                            pageLanguage: 'pl',
                            autoDisplay: false
                        }, 'google_translate_element');
                        translateButton.remove();
                    } catch (error) {
                        console.error('Hublist could not initialize Google Translate.', error);
                        translateButton.disabled = false;
                        translateButton.textContent = 'Nie udało się uruchomić — spróbuj ponownie';
                    }
                };
                const script = document.createElement('script');
                script.src = 'https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit';
                script.async = true;
                script.onerror = () => {
                    translateButton.disabled = false;
                    translateButton.textContent = 'Nie udało się załadować — spróbuj ponownie';
                };
                document.head.appendChild(script);
            });
        }
        document.querySelectorAll('.copy-code').forEach((button) => {
            button.addEventListener('click', async () => {
                const code = button.dataset.copy || '';
                try {
                    await navigator.clipboard.writeText(code);
                    button.textContent = 'Skopiowano';
                } catch (error) {
                    const temporary = document.createElement('textarea');
                    temporary.value = code;
                    temporary.setAttribute('readonly', '');
                    document.body.appendChild(temporary);
                    temporary.select();
                    const copied = document.execCommand('copy');
                    temporary.remove();
                    if (copied) {
                        button.textContent = 'Skopiowano';
                    } else {
                        console.warn('Hublist owner code could not be copied.', error);
                    }
                }
            });
        });
        document.querySelectorAll('table.sortable-table').forEach((table) => {
            const headers = Array.from(table.querySelectorAll('thead th')).filter((header) => !header.hasAttribute('data-sort-ignore'));
            headers.forEach((header, column) => {
                header.tabIndex = 0;
                header.setAttribute('role', 'button');
                header.setAttribute('aria-label', 'Sortuj tabelę według kolumny ' + header.textContent.trim());
                const sort = () => {
                    const body = table.tBodies[0];
                    if (!body) return;
                    const descending = header.getAttribute('aria-sort') !== 'ascending';
                    headers.forEach((other) => other.removeAttribute('aria-sort'));
                    header.setAttribute('aria-sort', descending ? 'descending' : 'ascending');
                    const rows = Array.from(body.rows);
                    rows.sort((left, right) => {
                        const a = left.cells[column]?.textContent.trim() || '';
                        const b = right.cells[column]?.textContent.trim() || '';
                        const numericA = Number(a.replace(',', '.'));
                        const numericB = Number(b.replace(',', '.'));
                        const result = a !== '' && b !== '' && Number.isFinite(numericA) && Number.isFinite(numericB)
                            ? numericA - numericB
                            : a.localeCompare(b, 'pl', {numeric: true, sensitivity: 'base'});
                        return descending ? -result : result;
                    });
                    rows.forEach((row) => body.appendChild(row));
                };
                header.addEventListener('click', sort);
                header.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        sort();
                    }
                });
            });
        });
        window.setInterval(() => {
            if (document.visibilityState === 'visible' && visitorAnalyticsAllowed()) {
                fetch('visitor_ping.php', {method: 'POST', credentials: 'same-origin', keepalive: true})
                    .catch(error => console.warn('Hublist visitor heartbeat failed.', error));
            }
        }, 60000);
    </script>
    </body></html>
    <?php
}
