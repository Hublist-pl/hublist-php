<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli'
    && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/common.php';

const PING_CONNECT_TIMEOUT = 7;
const PING_SESSION_TIMEOUT = 30;
const PING_NMDC_SHARE_WAIT = 15.0;
const PING_NMDC_MAX_INFO_REQUESTS = 500;
const PING_NMDC_MAX_FRAME_SIZE = 1048576;
const PING_HISTORY_DAYS = 1826;
const PING_RUN_TIME_LIMIT = 240;
const PING_TIMEOUT_RETRY_DELAYS = [5, 10, 20, 40];

final class HubPingStatus extends Exception
{
    public string $status;
    public bool $retryableNoResponse;

    public function __construct(string $status, string $message = '', bool $retryableNoResponse = false)
    {
        $this->status = $status;
        $this->retryableNoResponse = $retryableNoResponse;
        parent::__construct($message !== '' ? $message : $status);
    }
}

function is_hub_timeout_error(string $message, int $errorCode = 0): bool
{
    return preg_match('/timed?\s*out|timeout|operation now in progress|przekroczono limit czasu/i', $message) === 1
        || in_array($errorCode, [60, 110, 10060], true)
        || (defined('SOCKET_ETIMEDOUT') && $errorCode === SOCKET_ETIMEDOUT);
}

function send_all($stream, string $message): void
{
    $remaining = $message;
    while ($remaining !== '') {
        $written = @fwrite($stream, $remaining);
        if ($written === false || $written === 0) {
            throw new RuntimeException('Nie udało się wysłać komunikatu protokołu.');
        }
        $remaining = substr($remaining, $written);
    }
}

function read_frame($stream, string $delimiter, float $deadline, int $maximum = 65536): ?string
{
    $remaining = $deadline - microtime(true);
    if ($remaining <= 0) {
        throw new HubPingStatus('offline', 'Przekroczono limit czasu oczekiwania na odpowiedź huba.', true);
    }
    stream_set_timeout($stream, (int) $remaining, (int) (($remaining - (int) $remaining) * 1000000));
    $message = @stream_get_line($stream, $maximum, $delimiter);
    if ($message === false || $message === '') {
        $meta = stream_get_meta_data($stream);
        if (!empty($meta['timed_out'])) {
            throw new HubPingStatus('offline', 'Przekroczono limit czasu oczekiwania na odpowiedź huba.', true);
        }
        if (feof($stream)) {
            return null;
        }
        return $message === '' ? '' : null;
    }
    return rtrim($message, "\r");
}

function wait_for_pinger_presence(?float $authenticatedAt, array $profile): void
{
    $seconds = filter_var($profile['presence_seconds'] ?? 10, FILTER_VALIDATE_INT);
    if ($seconds === false || $seconds < 1 || $seconds > 60) {
        throw new RuntimeException('Nieprawidłowy czas obecności pingera.');
    }
    if ($authenticatedAt === null) {
        throw new RuntimeException('Hub nie potwierdził zalogowania pingera.');
    }

    $remainingMicroseconds = (int) ceil(($authenticatedAt + $seconds - microtime(true)) * 1000000);
    while ($remainingMicroseconds > 0) {
        $sleepMicroseconds = min(100000, $remainingMicroseconds);
        usleep($sleepMicroseconds);
        $remainingMicroseconds = (int) ceil(($authenticatedAt + $seconds - microtime(true)) * 1000000);
    }
}

function pinned_hub_certificate_sha256(array $hub): ?string
{
    if (!in_array($hub['protocol'] ?? null, ['ADCS', 'NMDCS'], true)) {
        return null;
    }

    $fingerprint = strtolower(trim((string) ($hub['tls_trusted_fingerprint'] ?? '')));
    return preg_match('/^[a-f0-9]{64}$/', $fingerprint) ? $fingerprint : null;
}

function hub_certificate_pin_warning(array $hub, ?string $fingerprint): ?string
{
    $trustedFingerprint = pinned_hub_certificate_sha256($hub);
    if ($trustedFingerprint === null) {
        return null;
    }

    $fingerprint = $fingerprint !== null
        ? strtolower(str_replace(':', '', trim($fingerprint)))
        : null;
    if ($fingerprint !== null && hash_equals($trustedFingerprint, $fingerprint)) {
        return null;
    }

    return $fingerprint === null
        ? 'Nie udało się odczytać certyfikatu TLS zgodnego z przypiętym odciskiem; pomiar kontynuowano, ale certyfikat nie jest zaufany.'
        : 'Odcisk certyfikatu TLS uległ zmianie; pomiar kontynuowano, ale certyfikat nie jest zaufany.';
}

function hub_ping_failure_after_handshake(
    array $result,
    bool $handshakeComplete,
    string $error,
    ?string $certificateWarning = null
): array {
    if (!$handshakeComplete) {
        return $result;
    }

    $result['status'] = 'online';
    $note = $certificateWarning !== null ? $certificateWarning . ' ' : '';
    $note .= 'Handshake Direct Connect potwierdzony; pełne statystyki niedostępne: ' . $error;
    $result['error'] = substr($note, 0, 255);
    return $result;
}

function adaptive_ping_timeout_ms(array $hub, int $baseMs, int $maximumMs, int $multiplier): int
{
    $previousConnectMs = filter_var($hub['connect_ms'] ?? null, FILTER_VALIDATE_INT);
    if ($previousConnectMs === false || $previousConnectMs === null || $previousConnectMs < 0) {
        return $baseMs;
    }

    return min($maximumMs, max($baseMs, $baseMs + $previousConnectMs * $multiplier));
}

function connect_hub(array $hub)
{
    $secure = in_array($hub['protocol'], ['ADCS', 'NMDCS'], true);
    $transport = $secure ? 'tls' : 'tcp';
    $host = (string) $hub['host'];
    $connectIps = array_slice(public_hub_ips($host), 0, 4);
    $sslOptions = [
        'peer_name' => trim($host, '[]'),
        'SNI_enabled' => true,
        'capture_peer_cert' => true,
    ];
    $contexts = $secure
        ? [
            stream_context_create(['ssl' => $sslOptions + [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ]]),
            stream_context_create(['ssl' => $sslOptions + [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ]]),
        ]
        : [stream_context_create()];

    $errno = 0;
    $errstr = '';
    $start = microtime(true);
    $stream = false;
    $tlsVerifiedBySystem = false;
    $errors = [];
    $retryableTimeout = false;
    $connectTimeoutSeconds = adaptive_ping_timeout_ms(
        $hub,
        PING_CONNECT_TIMEOUT * 1000,
        20000,
        3
    ) / 1000;
    foreach ($connectIps as $index => $connectIp) {
        $target = str_contains($connectIp, ':') ? '[' . trim($connectIp, '[]') . ']' : $connectIp;
        foreach ($contexts as $contextIndex => $context) {
            $remaining = $connectTimeoutSeconds - (microtime(true) - $start);
            if ($remaining <= 0) {
                break 2;
            }
            $attemptsLeft = (count($connectIps) - $index) * count($contexts) - $contextIndex;
            $attemptTimeout = $remaining / $attemptsLeft;
            $stream = @stream_socket_client(
                $transport . '://' . $target . ':' . (int) $hub['port'],
                $errno,
                $errstr,
                $attemptTimeout,
                STREAM_CLIENT_CONNECT,
                $context
            );
            if ($stream !== false) {
                $tlsVerifiedBySystem = $secure && $contextIndex === 0;
                break 2;
            }
            $errors[] = $connectIp . ': ' . ($errstr !== '' ? $errstr : 'connection failed')
                . ($errno !== 0 ? ' (' . $errno . ')' : '');
            $retryableTimeout = $retryableTimeout || is_hub_timeout_error($errstr, $errno);
        }
    }
    if ($stream === false) {
        $error = $errors !== [] ? implode('; ', $errors) : 'Przekroczono limit czasu połączenia.';
        $lower = strtolower($error);
        $status = $secure && (str_contains($lower, 'certificate') || str_contains($lower, 'ssl') || str_contains($lower, 'crypto'))
            ? 'tls_error'
            : 'offline';
        throw new HubPingStatus($status, substr($error, 0, 255),
            $status === 'offline' && ($retryableTimeout || is_hub_timeout_error($error, $errno)));
    }

    stream_set_blocking($stream, true);
    $sessionTimeoutMs = adaptive_ping_timeout_ms($hub, PING_SESSION_TIMEOUT * 1000, 60000, 4);
    stream_set_timeout($stream, intdiv($sessionTimeoutMs, 1000), ($sessionTimeoutMs % 1000) * 1000);
    $connectMs = max(0, (int) round((microtime(true) - $start) * 1000));
    $cert = null;
    if ($secure && function_exists('openssl_x509_parse')) {
        $options = stream_context_get_options($stream);
        $peerCert = $options['ssl']['peer_certificate'] ?? null;
        if ($peerCert !== null) {
            $parsedCertificate = openssl_x509_parse($peerCert);
            $cert = is_array($parsedCertificate) ? $parsedCertificate : null;
        }
    }
    return [$stream, $start, $cert, $tlsVerifiedBySystem, $connectMs, $sessionTimeoutMs];
}

function public_hub_ips(string $host): array
{
    $host = trim($host, '[]');
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (filter_var($host, FILTER_VALIDATE_IP, $flags) === false) {
            throw new HubPingStatus('invalid_address', 'Adres IP nie jest publiczny.');
        }
        return [$host];
    }

    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (!is_array($records)) {
        throw new HubPingStatus('dns_error', 'Nie udało się rozwiązać nazwy hosta.');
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
    throw new HubPingStatus('invalid_address', 'Host nie wskazuje publicznego adresu IP.');
}

function public_hub_ip(string $host): string
{
    return public_hub_ips($host)[0];
}

function current_certificate($stream): array
{
    $options = stream_context_get_options($stream);
    $peerCert = $options['ssl']['peer_certificate'] ?? null;
    $parsedCertificate = $peerCert !== null ? openssl_x509_parse($peerCert) : null;
    $cert = is_array($parsedCertificate) ? $parsedCertificate : null;
    $fingerprint = $peerCert !== null && function_exists('openssl_x509_fingerprint')
        ? (openssl_x509_fingerprint($peerCert, 'sha256') ?: null)
        : null;
    return [$cert, $fingerprint];
}

function certificate_metadata(
    ?array $certificate,
    ?string $fingerprint,
    array $hub,
    bool $tlsVerifiedBySystem = false
): array
{
    $fingerprint = $fingerprint !== null ? strtolower(str_replace(':', '', $fingerprint)) : null;
    $trustedFingerprint = pinned_hub_certificate_sha256($hub);
    $trusted = $fingerprint !== null && ($trustedFingerprint !== null
        ? hash_equals($trustedFingerprint, $fingerprint)
        : $tlsVerifiedBySystem);
    $secure = in_array($hub['protocol'] ?? null, ['ADCS', 'NMDCS'], true);

    return [
        'tls_cert_valid' => $secure ? ($trusted ? 1 : 0) : null,
        'tls_cert_expires' => isset($certificate['validTo_time_t'])
            ? gmdate('Y-m-d H:i:s', (int) $certificate['validTo_time_t']) : null,
        'tls_cert_issuer' => isset($certificate['issuer']['CN'])
            ? substr((string) $certificate['issuer']['CN'], 0, 255) : null,
        'tls_fingerprint' => $fingerprint,
    ];
}

function escape_nmdc_key(string $lock): string
{
    $bytes = array_values(unpack('C*', $lock));
    $length = count($bytes);
    if ($length < 3) {
        throw new RuntimeException('Hub NMDC zwrócił nieprawidłowy Lock.');
    }
    $key = [];
    $key[0] = $bytes[0] ^ $bytes[$length - 1] ^ $bytes[$length - 2] ^ 5;
    for ($index = 1; $index < $length; $index++) {
        $key[$index] = $bytes[$index] ^ $bytes[$index - 1];
    }
    foreach ($key as &$byte) {
        $byte = ((($byte << 4) | ($byte >> 4)) & 0xff);
    }
    unset($byte);

    $result = '';
    foreach ($key as $byte) {
        if (in_array($byte, [0, 5, 36, 96, 124, 126], true)) {
            $result .= sprintf('/%%DCN%03d%%/', $byte);
        } else {
            $result .= chr($byte);
        }
    }
    return $result;
}

function sanitize_nmdc_profile_field(string $value): string
{
    return trim(preg_replace('/[\x00-\x1F\x7F|$]/u', ' ', $value) ?? '');
}

function sanitize_nmdc_nick(string $value): string
{
    return preg_replace('/[^A-Za-z0-9_.\[\]-]/', '', $value) ?? '';
}

function valid_nmdc_nick(string $value, int $minimumLength = 1): bool
{
    return $minimumLength >= 1 && $minimumLength <= 32
        && strlen($value) >= $minimumLength && strlen($value) <= 32
        && preg_match('/^[A-Za-z0-9_.\[\]-]+$/D', $value) === 1;
}

function nmdc_pinger_description(string $description): string
{
    $description = sanitize_nmdc_profile_field($description);
    $description = str_replace(['<', '>'], '', $description);
    return $description;
}

function random_pinger_share_bytes(): int
{
    return random_int(100000000000, 10995116277760);
}

function nmdc_client_tag(array $settings): string
{
    $client = (string) ($settings['pinger_tag_client'] ?? 'HublistPinger');
    $version = (string) ($settings['pinger_tag_version'] ?? '1.0');
    $mode = (string) ($settings['pinger_tag_mode'] ?? 'P');
    $hubs = (string) ($settings['pinger_tag_hubs'] ?? '1/0/0');
    $slots = (string) ($settings['pinger_tag_slots'] ?? '1');

    if (!preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $client)
        || !preg_match('/^[A-Za-z0-9._+-]{1,24}$/', $version)
        || !in_array($mode, ['A', 'P', '5'], true)
        || !preg_match('/^\d{1,3}\/\d{1,3}\/\d{1,3}$/', $hubs)
        || !preg_match('/^\d{1,2}$/', $slots)) {
        throw new RuntimeException('Nieprawidłowy tag NMDC w ustawieniach pingera.');
    }

    return '<' . $client . ' V:' . $version . ',M:' . $mode . ',H:' . $hubs . ',S:' . $slots . '>';
}

function escape_adc_profile_field(string $value): string
{
    return str_replace(["\\", " "], ["\\\\", "\\s"], $value);
}

function nmdc_myinfo_share(string $line): ?array
{
    if (preg_match('/^\$MyINFO \$ALL ([^ ]+) /i', $line, $identity) !== 1
        || !str_ends_with($line, '$')) {
        return null;
    }
    $finalDelimiter = strrpos(substr($line, 0, -1), '$');
    if ($finalDelimiter === false) {
        return null;
    }
    $shareText = substr($line, $finalDelimiter + 1, -1);
    if ($shareText === '' || !ctype_digit($shareText)) {
        return null;
    }
    $normalizedShare = ltrim($shareText, '0');
    $normalizedShare = $normalizedShare === '' ? '0' : $normalizedShare;
    $maximumShare = (string) PHP_INT_MAX;
    if (strlen($normalizedShare) > strlen($maximumShare)
        || (strlen($normalizedShare) === strlen($maximumShare) && strcmp($normalizedShare, $maximumShare) > 0)) {
        return null;
    }
    return [
        'nick' => $identity[1],
        'share_bytes' => (int) $normalizedShare,
        'client' => dc_client_tag_identity($line),
    ];
}

function parse_nmdc_operator_count(string $line): ?int
{
    if (preg_match('/^\$OpList(?:\s+(.*))?$/i', $line, $matches) !== 1) {
        return null;
    }
    $operators = [];
    foreach (explode('$', $matches[1] ?? '') as $nick) {
        $nick = trim($nick);
        if ($nick !== '') {
            $operators[strtolower($nick)] = true;
        }
    }
    return count($operators);
}

function parse_nmdc_user_ip(string $line): ?array
{
    if (preg_match('/^\$UserIP ([^ ]+) ([^ ]+)$/i', $line, $matches) !== 1
        || preg_match('/[\x00-\x20\x7F|$]/', $matches[1]) === 1) {
        return null;
    }
    $ip = normalize_ip_address($matches[2]);
    if ($ip === null) {
        return null;
    }
    return ['nick' => $matches[1], 'ip' => $ip];
}

function parse_nmdc_hub_info(string $payload): ?array
{
    $delimiter = strpos($payload, '$') !== false ? '$' : '|';
    $fields = explode($delimiter, $payload);
    if (count($fields) < 8) {
        return null;
    }

    $value = static function (int $index) use ($fields): ?string {
        $field = trim($fields[$index] ?? '');
        return $field !== '' ? $field : null;
    };
    $description = $value(2);
    if ($description !== null && strcasecmp(substr($description, -4), '.px.') === 0) {
        $description = substr($description, 0, -4);
    }
    $customSourceData = [];
    foreach (array_slice($fields, 0, 32, true) as $index => $field) {
        $fieldValue = trim((string) $field);
        if ($fieldValue !== '' && strlen($fieldValue) <= 2000 && preg_match('//u', $fieldValue) === 1
            && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $fieldValue)) {
            $customSourceData['hubinfo.' . $index] = $fieldValue;
        }
    }
    $maxUsers = trim($fields[3]);
    $minShare = trim($fields[4]);
    $minSlots = trim($fields[5]);

    return [
        'hub_name' => $value(0),
        'hub_advertised_host' => $value(1),
        'hub_server_description' => $description,
        'hub_max_users' => ctype_digit($maxUsers) ? (int) $maxUsers : null,
        'hub_min_share' => ctype_digit($minShare) ? (int) $minShare : null,
        'hub_min_slots' => ctype_digit($minSlots) ? (int) $minSlots : null,
        'hub_max_hubs' => $value(6),
        'hub_server_version' => $value(7),
        'hub_owner' => $value(8),
        'hub_category' => $value(9),
        'hub_encoding' => $value(10),
        'custom_source_data' => $customSourceData,
    ];
}

function normalize_nmdc_encoding(?string $encoding): ?string
{
    $normalized = strtoupper(str_replace(['_', ' '], '-', trim((string) $encoding)));
    $aliases = [
        'UTF8' => 'UTF-8',
        'UTF-8' => 'UTF-8',
        'CP1251' => 'Windows-1251',
        'WINDOWS-1251' => 'Windows-1251',
        'CP1250' => 'Windows-1250',
        'WINDOWS-1250' => 'Windows-1250',
        'CP866' => 'CP866',
        'IBM866' => 'CP866',
        'KOI8-R' => 'KOI8-R',
        'ISO-8859-5' => 'ISO-8859-5',
        'CP1252' => 'Windows-1252',
        'WINDOWS-1252' => 'Windows-1252',
    ];
    return $aliases[$normalized] ?? null;
}

function decode_nmdc_legacy_frame(string $frame): string
{
    $decoded = [];
    foreach (['Windows-1250', 'Windows-1251', 'Windows-1252'] as $encoding) {
        $candidate = @iconv($encoding, 'UTF-8', $frame);
        if ($candidate !== false && preg_match('//u', $candidate) === 1) {
            $decoded[$encoding] = $candidate;
        }
    }

    if (isset($decoded['Windows-1251'])) {
        preg_match_all('/\p{Cyrillic}/u', $decoded['Windows-1251'], $cyrillicLetters);
        if (count($cyrillicLetters[0]) >= 3) {
            return $decoded['Windows-1251'];
        }
    }
    foreach (['Windows-1250', 'Windows-1251', 'Windows-1252'] as $encoding) {
        if (!isset($decoded[$encoding])) {
            continue;
        }
        preg_match_all('/[ąćęłńóśźżĄĆĘŁŃÓŚŹŻ]/u', $decoded[$encoding], $polishLetters);
        if (count($polishLetters[0]) > 0) {
            return $decoded[$encoding];
        }
    }
    if (isset($decoded['Windows-1252'])) {
        return $decoded['Windows-1252'];
    }
    foreach ($decoded as $candidate) {
        return $candidate;
    }
    throw new RuntimeException('Nie udało się rozpoznać kodowania tekstu odpowiedzi NMDC.');
}

function decode_nmdc_frame(string $frame, ?string $encoding = null): string
{
    $normalizedEncoding = normalize_nmdc_encoding($encoding);
    if ($normalizedEncoding !== null) {
        $decoded = @iconv($normalizedEncoding, 'UTF-8', $frame);
        if ($decoded !== false) {
            return $decoded;
        }
        if ($normalizedEncoding !== 'UTF-8') {
            $decoded = @iconv($normalizedEncoding, 'UTF-8//IGNORE', $frame);
            if ($decoded !== false) {
                return $decoded;
            }
            throw new RuntimeException('Nie udało się odczytać tekstu huba w kodowaniu ' . $normalizedEncoding . '.');
        }
        return decode_nmdc_legacy_frame($frame);
    }

    if (preg_match('//u', $frame) === 1) {
        return $frame;
    }

    return decode_nmdc_legacy_frame($frame);
}

function nmdc_encoding_from_hub_info(string $frame): ?string
{
    $payload = preg_replace('/^\$HubINFO\s*/i', '', $frame, 1);
    if (!is_string($payload)) {
        return null;
    }
    $delimiter = strpos($payload, '$') !== false ? '$' : '|';
    $fields = explode($delimiter, $payload);
    return normalize_nmdc_encoding($fields[10] ?? null);
}

function ping_nmdc(
    $stream,
    string $nick,
    float $started,
    array $profile,
    int $sessionTimeoutMs,
    ?bool &$handshakeComplete = null
): array
{
    if ($handshakeComplete !== null) {
        $handshakeComplete = false;
    }
    $sessionDeadline = microtime(true) + ($sessionTimeoutMs / 1000);
    $deadline = $sessionDeadline;
    $hubName = '';
    $hubTopic = '';
    $rawHubName = null;
    $rawHubTopic = null;
    $users = [];
    $usersWithShare = [];
    $observedUsers = [];
    $observedClientByNick = [];
    $observedUserIpsByNick = [];
    $operatorsOnline = null;
    $infoRequested = [];
    $ownNickSeen = false;
    $authenticatedAt = null;
    $lockResponseSent = false;
    $nickValidationSent = false;
    $sentInfo = false;
    $botInfoRequested = false;
    $nickListReceived = false;
    $hubInfoSeen = false;
    $noGetInfoSupport = false;
    $requirementNote = null;
    $stats = [];
    $customSourceData = [];
    $wireEncoding = normalize_nmdc_encoding($profile['hub_encoding'] ?? null);
    $reportedShareBytes = (int) ($profile['reported_share_bytes'] ?? 0);

    while (microtime(true) < $deadline) {
        try {
            $rawLine = read_frame($stream, '|', $deadline, PING_NMDC_MAX_FRAME_SIZE);
        } catch (HubPingStatus $exception) {
            if ($exception->status === 'offline' && $handshakeComplete === true) {
                $requirementNote = 'Handshake NMDC potwierdzony; pełne statystyki niedostępne: '
                    . $exception->getMessage();
                break;
            }
            if ($exception->status !== 'offline' || !$nickListReceived
                || !$ownNickSeen || (!$hubInfoSeen && $hubName === '')) {
                throw $exception;
            }
            break;
        }
        if ($rawLine === null) {
            break;
        }
        $previousEncoding = $wireEncoding;
        if ($wireEncoding === null && stripos($rawLine, '$HubINFO') === 0) {
            $wireEncoding = nmdc_encoding_from_hub_info($rawLine);
        }
        if ($previousEncoding === null && $wireEncoding !== null) {
            if ($rawHubName !== null) {
                $hubName = trim(decode_nmdc_frame($rawHubName, $wireEncoding));
            }
            if ($rawHubTopic !== null) {
                $hubTopic = trim(decode_nmdc_frame($rawHubTopic, $wireEncoding));
            }
        }
        $line = decode_nmdc_frame($rawLine, $wireEncoding);
        if (stripos($line, '$Lock ') === 0) {
            $lock = preg_split('/\s+/', substr($line, 6), 2)[0] ?? '';
            if ($lock === '') {
                throw new RuntimeException('Pusta odpowiedź Lock.');
            }
            if ($handshakeComplete !== null) {
                $handshakeComplete = true;
            }
            send_all($stream, '$Supports UserCommand UserIP2 TTHSearch BotINFO|$Key ' . escape_nmdc_key($lock) . '|');
            $lockResponseSent = true;
            continue;
        }
        if (stripos($line, '$Supports ') === 0) {
            foreach (preg_split('/\s+/', trim(substr($line, 10))) ?: [] as $feature) {
                if (strcasecmp($feature, 'NoGetINFO') === 0) {
                    $noGetInfoSupport = true;
                    break;
                }
            }
            if ($lockResponseSent && !$nickValidationSent) {
                send_all($stream, '$ValidateNick ' . $nick . '|');
                $nickValidationSent = true;
            }
            continue;
        }
        if (stripos($line, '$GetPass') === 0) {
            if (($profile['password'] ?? '') === '') {
                throw new HubPingStatus('auth_required');
            }
            send_all($stream, '$MyPass ' . $profile['password'] . '|');
            continue;
        }
        if (stripos($line, '$Hello ') === 0) {
            $helloNick = trim(substr($line, 7));
            if (strcasecmp($helloNick, $nick) === 0) {
                $ownNickSeen = true;
                $authenticatedAt ??= microtime(true);
                if (!$sentInfo) {
                    $statsUrl = (string) ($profile['stats_url'] ?? '');
                    $botInfo = '$BotINFO ' . $nick;
                    $metadataVersion = (string) ($profile['metadata_version'] ?? '');
                    if (preg_match('/^[A-Za-z0-9._+-]{1,24}$/', $metadataVersion)) {
                        $botInfo .= ' HUBLIST_VERSION=' . $metadataVersion;
                    }
                    if (preg_match('~^https://hublist\.pl/hub\.php\?id=[1-9][0-9]*$~', $statsUrl)) {
                        $botInfo .= ' HUBLIST_STATS=' . $statsUrl;
                    }
                    send_all($stream, '$Version ' . $profile['version'] . '|$GetNickList|$MyINFO $ALL ' . $nick . ' ' . nmdc_pinger_description($profile['description']) . ' ' . $profile['nmdc_tag'] . '$ $'
                        . $profile['connection'] . '$' . $profile['email'] . '$' . $reportedShareBytes . '$|' . $botInfo . '|');
                    $sentInfo = true;
                    $botInfoRequested = true;
                }
            } else {
                $normalizedNick = strtolower($helloNick);
                $users[$normalizedNick] ??= 0;
                $observedUsers[$normalizedNick] ??= ['nick' => $helloNick, 'share_bytes' => null];
            }
            continue;
        }
        if (stripos($line, '$MyINFO $ALL ') === 0) {
            $myInfo = nmdc_myinfo_share($line);
            if ($myInfo !== null && strcasecmp($myInfo['nick'], $nick) !== 0) {
                $myInfoNick = strtolower($myInfo['nick']);
                $users[$myInfoNick] = $myInfo['share_bytes'];
                $usersWithShare[$myInfoNick] = true;
                $observedUsers[$myInfoNick] = [
                    'nick' => $myInfo['nick'],
                    'share_bytes' => $myInfo['share_bytes'],
                ];
                if ($myInfo['client'] !== null) {
                    $observedClientByNick[$myInfoNick] = $myInfo['client'];
                }
                if ($nickListReceived && $hubInfoSeen && $operatorsOnline !== null
                    && count($usersWithShare) >= count($users)) {
                    break;
                }
            }
            continue;
        }
        if (stripos($line, '$OpList') === 0) {
            $operatorCount = parse_nmdc_operator_count($line);
            if ($operatorCount !== null) {
                $operatorsOnline = $operatorCount;
            }
            continue;
        }
        if (stripos($line, '$UserIP ') === 0) {
            $userIp = parse_nmdc_user_ip($line);
            if ($userIp !== null && count($observedUserIpsByNick) < 50000
                && strcasecmp($userIp['nick'], $nick) !== 0) {
                $observedUserIpsByNick[strtolower($userIp['nick'])] = $userIp['ip'];
            }
            continue;
        }
        if (stripos($line, '$Quit ') === 0) {
            $departedNick = strtolower(trim(substr($line, 6)));
            unset($users[$departedNick], $usersWithShare[$departedNick], $observedUsers[$departedNick],
                $observedClientByNick[$departedNick], $observedUserIpsByNick[$departedNick]);
            continue;
        }
        if (stripos($line, '$HubName ') === 0) {
            $rawHubName = substr($rawLine, 9);
            $hubName = trim(decode_nmdc_frame($rawHubName, $wireEncoding));
            continue;
        }
        if (stripos($line, '$HubTopic ') === 0) {
            $rawHubTopic = substr($rawLine, 10);
            $hubTopic = trim(decode_nmdc_frame($rawHubTopic, $wireEncoding));
            continue;
        }
        if (stripos($line, '$HubINFO ') === 0 || stripos($line, '$HubINFO|') === 0) {
            $hubInfoSeen = true;
            $payload = ltrim(substr($line, 8), ' ');
            $hubInfo = parse_nmdc_hub_info($payload);
            if ($hubInfo !== null) {
                $stats = $hubInfo;
                $customSourceData = $hubInfo['custom_source_data'] ?? [];
            }
            if ($nickListReceived && $operatorsOnline !== null && count($usersWithShare) >= count($users)) {
                break;
            }
            continue;
        }
        if (strcasecmp($line, '$NickList') === 0 || stripos($line, '$NickList ') === 0) {
            $infoRequests = '';
            $requestedInfoCount = 0;
            $nickListPayload = strlen($line) > 10 ? substr($line, 10) : '';
            foreach (explode('$$', $nickListPayload) as $listedNick) {
                $listedNick = trim($listedNick);
                if ($listedNick !== '' && strcasecmp($listedNick, $nick) !== 0) {
                    $normalizedNick = strtolower($listedNick);
                    $users[$normalizedNick] ??= 0;
                    $observedUsers[$normalizedNick] ??= ['nick' => $listedNick, 'share_bytes' => null];
                    if (!$noGetInfoSupport && !isset($usersWithShare[$normalizedNick])
                        && !isset($infoRequested[$normalizedNick])
                        && $requestedInfoCount < PING_NMDC_MAX_INFO_REQUESTS) {
                        $safeListedNick = sanitize_nmdc_profile_field($listedNick);
                        $safeOwnNick = sanitize_nmdc_profile_field($nick);
                        $infoRequests .= '$GetINFO ' . $safeListedNick . ' ' . $safeOwnNick . '|';
                        $infoRequested[$normalizedNick] = true;
                        $requestedInfoCount++;
                    }
                }
            }
            if ($infoRequests !== '') {
                send_all($stream, $infoRequests);
            }
            $nickListReceived = true;
            if (!$botInfoRequested) {
                break;
            }
            $deadline = min($sessionDeadline, microtime(true) + PING_NMDC_SHARE_WAIT);
            if ($hubInfoSeen && $operatorsOnline !== null && count($usersWithShare) >= count($users)) {
                break;
            }
            continue;
        }
        if (stripos($line, '$ValidateDenide') === 0 || stripos($line, '$BadPass') === 0) {
            $reason = trim(substr($line, strpos($line, ' ') !== false ? strpos($line, ' ') + 1 : strlen($line)));
            if ($ownNickSeen && ($nickListReceived || $hubInfoSeen)) {
                $requirementNote = 'Hub odrzucił dalsze żądanie pingera po odczytaniu danych'
                    . ($reason !== '' ? ': ' . $reason : '.');
                break;
            }
            throw new HubPingStatus('rejected', $reason);
        }
        if (stripos($line, '$ForceMove ') === 0) {
            throw new HubPingStatus('redirected');
        }
    }

    if (!$ownNickSeen) {
        throw new RuntimeException('Hub nie zakończył logowania pingera.');
    }
    if ($hubName === '' && $users === [] && !$hubInfoSeen && !$nickListReceived) {
        throw new RuntimeException('Brak odpowiedzi z informacjami huba.');
    }
    $pingMs = (int) round((microtime(true) - $started) * 1000);
    if ($requirementNote === null) {
        wait_for_pinger_presence($authenticatedAt, $profile);
        send_all($stream, '$Quit ' . $nick . '|');
    }
    $observed = [];
    foreach ($observedUsers as $user) {
        $identity = $observedClientByNick[strtolower($user['nick'])] ?? null;
        $observed[$user['nick']] = $identity === null
            ? $user['share_bytes']
            : [
                'share_bytes' => $user['share_bytes'],
                'client_name' => $identity['client'],
                'client_version' => $identity['version'],
            ];
    }
    $observedUserIps = null;
    if ($observedUserIpsByNick !== []) {
        $observedUserIps = [];
        foreach ($observedUserIpsByNick as $userNick => $ip) {
            if (array_key_exists($userNick, $users)) {
                $observedUserIps[] = $ip;
            }
        }
        if ($observedUserIps === []) {
            $observedUserIps = null;
        }
    }
    $observedClients = [];
    foreach ($observedClientByNick as $identity) {
        $key = $identity['client'] . "\0" . $identity['version'];
        $observedClients[$key] ??= [
            'client' => $identity['client'],
            'version' => $identity['version'],
            'count' => 0,
        ];
        $observedClients[$key]['count']++;
    }
    return [
        'ping_ms' => $pingMs,
        'hub_name' => $stats['hub_name'] ?? ($hubName ?: null),
        'hub_topic' => $hubTopic ?: null,
        'online_users' => $nickListReceived ? count($users) : null,
        'shared_bytes' => $nickListReceived && ($users === [] || $usersWithShare !== [])
            ? array_sum($users) : null,
        'operators_online' => $operatorsOnline,
        'observed_users' => $nickListReceived ? $observed : null,
        'observed_user_ips' => $observedUserIps,
        'observed_clients' => $nickListReceived && ($observedClients !== [] || $users === [])
            ? array_values($observedClients) : null,
        'custom_source_data' => $customSourceData,
        'requirement_note' => $requirementNote === null ? null : substr($requirementNote, 0, 255),
    ] + $stats;
}

function base32_encode_bytes(string $bytes): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $buffer = 0;
    $bits = 0;
    $result = '';
    for ($index = 0, $length = strlen($bytes); $index < $length; $index++) {
        $buffer = ($buffer << 8) | ord($bytes[$index]);
        $bits += 8;
        while ($bits >= 5) {
            $bits -= 5;
            $result .= $alphabet[($buffer >> $bits) & 31];
        }
    }
    if ($bits > 0) {
        $result .= $alphabet[($buffer << (5 - $bits)) & 31];
    }
    return $result;
}

function base32_decode_bytes(string $value): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $buffer = 0;
    $bits = 0;
    $result = '';
    for ($index = 0, $length = strlen($value); $index < $length; $index++) {
        $digit = strpos($alphabet, strtoupper($value[$index]));
        if ($digit === false) {
            throw new RuntimeException('Hub ADC zwrócił nieprawidłowy salt hasła.');
        }
        $buffer = ($buffer << 5) | $digit;
        $bits += 5;
        if ($bits >= 8) {
            $bits -= 8;
            $result .= chr(($buffer >> $bits) & 255);
            $buffer &= (1 << $bits) - 1;
        }
    }
    if ($bits >= 5) {
        throw new RuntimeException('Hub ADC zwrócił nieprawidłowy salt hasła.');
    }
    return $result;
}

function decode_adc_text(string $value): string
{
    return str_replace(['\\\\', '\\s', '\\n'], ["\\", ' ', "\n"], $value);
}

function ping_adc(
    $stream,
    string $nick,
    float $started,
    array $profile,
    int $sessionTimeoutMs,
    ?bool &$handshakeComplete = null
): array
{
    if ($handshakeComplete !== null) {
        $handshakeComplete = false;
    }
    if (!in_array('tiger192,3', hash_algos(), true)) {
        throw new RuntimeException('Serwer PHP nie obsługuje Tiger/192-3 potrzebnego do ADC.');
    }

    send_all($stream, "HSUP ADBASE ADTIGR\n");
    $deadline = microtime(true) + ($sessionTimeoutMs / 1000);
    $hubSid = '';
    $supported = false;
    $ownSid = '';
    $pid = hash('tiger192,3', random_bytes(24), true);
    $cid = base32_encode_bytes(hash('tiger192,3', $pid, true));
    $sentInfo = false;
    $hubName = '';
    $hubTopic = '';
    $users = [];
    $sharedBySid = [];
    $hubShared = null;
    $hubInfoSeen = false;
    $ownInfoSeen = false;
    $authenticatedAt = null;
    $hubServerVersion = null;
    $observedUsers = [];
    $nicksBySid = [];
    $observedClientBySid = [];
    $observedClientByNick = [];
    $customSourceData = [];
    $requirementNote = null;
    $reportedShareBytes = (int) ($profile['reported_share_bytes'] ?? 0);

    while (microtime(true) < $deadline) {
        try {
            $line = read_frame($stream, "\n", $deadline);
        } catch (HubPingStatus $exception) {
            if ($exception->status !== 'offline' || (!$hubInfoSeen && !$ownInfoSeen && $users === [])) {
                throw $exception;
            }
            $requirementNote = 'Hub ADC nie zakończył wysyłania danych przed limitem czasu; pomiar może być częściowy.';
            break;
        }
        if ($line === null) {
            break;
        }
        if (str_starts_with($line, 'ISUP ')) {
            $supported = true;
            continue;
        }
        if (str_starts_with($line, 'ISID ')) {
            $hubSid = substr($line, 5, 4);
            if (!preg_match('/^[A-Z2-7]{4}$/', $hubSid)) {
                throw new RuntimeException('Hub ADC zwrócił nieprawidłowy identyfikator sesji.');
            }
            if ($supported && $handshakeComplete !== null) {
                $handshakeComplete = true;
            }
            $ownSid = $hubSid;
            if (!$sentInfo) {
                send_all($stream, 'BINF ' . $ownSid . ' PD' . base32_encode_bytes($pid) . ' ID' . $cid
                    . ' NI' . $nick . ' DE' . escape_adc_profile_field($profile['description'])
                    . ' VE' . escape_adc_profile_field($profile['version'])
                    . ($profile['email'] !== '' ? ' EM' . escape_adc_profile_field($profile['email']) : '')
                    . ' APHublist\\sPHP SS' . $reportedShareBytes . ' SF0 SL1 HN1' . "\n");
                $sentInfo = true;
                $authenticatedAt ??= microtime(true);
            }
            continue;
        }
        if (str_starts_with($line, 'ISTA ')) {
            $parts = explode(' ', $line, 4);
            $code = (int) ($parts[1] ?? 0);
            if (($code >= 200 && $code < 300) || $code >= 400) {
                $reason = decode_adc_text($parts[2] ?? '');
                if ($ownInfoSeen) {
                    $requirementNote = $reason;
                    $requirementNote = 'Hub odrzucił dalsze żądanie pingera po odczytaniu danych'
                        . ($requirementNote !== '' ? ': ' . $requirementNote : '.');
                    break;
                }
                throw new HubPingStatus('rejected', $reason !== '' ? $reason : 'Hub ADC odrzucił logowanie.');
            }
            continue;
        }
        if (str_starts_with($line, 'IGPA ')) {
            $parts = explode(' ', $line);
            if (($profile['password'] ?? '') === '') {
                throw new HubPingStatus('auth_required');
            }
            if (count($parts) !== 2 || $parts[1] === '') {
                throw new RuntimeException('Hub ADC wysłał nieprawidłowe żądanie hasła.');
            }
            $salt = base32_decode_bytes($parts[1]);
            $passwordHash = hash('tiger192,3', $profile['password'] . $salt, true);
            send_all($stream, 'HPAS ' . base32_encode_bytes($passwordHash) . "\n");
            continue;
        }
        if (str_starts_with($line, 'HPAS ')) {
            throw new RuntimeException('Hub ADC wysłał nieoczekiwaną odpowiedź hasła.');
        }
        if (str_starts_with($line, 'IINF ')) {
            $parts = explode(' ', $line);
            $firstField = $parts[1] ?? '';
            if ($firstField === $hubSid) {
                $fields = array_slice($parts, 2);
            } elseif (preg_match('/^[A-Z]{2}/', $firstField) === 1) {
                $fields = array_slice($parts, 1);
            } else {
                continue;
            }
            $hubInfoSeen = true;
            foreach ($fields as $field) {
                if (strlen($field) < 2) {
                    continue;
                }
                $key = substr($field, 0, 2);
                $value = decode_adc_text(substr($field, 2));
                if (preg_match('/^[A-Z]{2}$/', $key) === 1 && $value !== ''
                    && strlen($value) <= 2000 && preg_match('//u', $value) === 1
                    && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
                    && count($customSourceData) < 64) {
                    $customSourceData['iinf.' . $key] = $value;
                }
                if ($key === 'NI') {
                    $hubName = $value;
                } elseif ($key === 'DE') {
                    $hubTopic = $value;
                } elseif ($key === 'VE') {
                    $hubServerVersion = $value;
                } elseif ($key === 'SS' && ctype_digit($value)) {
                    $hubShared = (int) $value;
                }
            }
            continue;
        }
        if (str_starts_with($line, 'BINF ')) {
            $parts = explode(' ', $line);
            $sid = substr($parts[1] ?? '', 0, 4);
            if ($sid !== '' && $sid !== $ownSid) {
                $users[$sid] = true;
                $userNick = null;
                $clientName = null;
                $clientVersion = '';
                foreach (array_slice($parts, 2) as $field) {
                    if (str_starts_with($field, 'NI')) {
                        $userNick = decode_adc_text(substr($field, 2));
                    } elseif (str_starts_with($field, 'SS') && ctype_digit(substr($field, 2))) {
                        $sharedBySid[$sid] = (int) substr($field, 2);
                    } elseif (str_starts_with($field, 'AP')) {
                        $clientName = decode_adc_text(substr($field, 2));
                    } elseif (str_starts_with($field, 'VE')) {
                        $clientVersion = decode_adc_text(substr($field, 2));
                    }
                }
                if ($clientName !== null && $clientName !== '') {
                    $identity = dc_client_identity($clientName, $clientVersion);
                    if ($identity !== null) {
                        $observedClientBySid[$sid] = $identity;
                        if ($userNick !== null && $userNick !== '') {
                            $observedClientByNick[strtolower($userNick)] = $identity;
                        }
                    }
                }
                if ($userNick !== null && $userNick !== '') {
                    $previousNick = $nicksBySid[$sid] ?? null;
                    if ($previousNick !== null && $previousNick !== $userNick) {
                        unset($observedUsers[$previousNick], $observedClientByNick[strtolower($previousNick)]);
                    }
                    $nicksBySid[$sid] = $userNick;
                } else {
                    $userNick = $nicksBySid[$sid] ?? null;
                }
                if ($userNick !== null && $userNick !== '') {
                    $observedUsers[$userNick] = $sharedBySid[$sid] ?? null;
                    if (isset($observedClientBySid[$sid])) {
                        $observedClientByNick[strtolower($userNick)] = $observedClientBySid[$sid];
                    }
                }
            } elseif ($sid === $ownSid) {
                $ownInfoSeen = true;
                $authenticatedAt ??= microtime(true);
            }
            continue;
        }
        if (str_starts_with($line, 'IQUI ')) {
            $departedSid = explode(' ', $line)[1] ?? '';
            if ($departedSid !== $ownSid) {
                if (isset($nicksBySid[$departedSid])) {
                    $departedNick = $nicksBySid[$departedSid];
                    unset($observedUsers[$departedNick], $observedClientByNick[strtolower($departedNick)]);
                }
                unset($users[$departedSid], $sharedBySid[$departedSid],
                    $nicksBySid[$departedSid], $observedClientBySid[$departedSid]);
                continue;
            }
        }
        if (str_starts_with($line, 'IQUI ')) {
            if ($ownInfoSeen) {
                $requirementNote = 'Hub odrzucił dalsze żądanie pingera po odczytaniu danych: '
                    . substr($line, 0, 180);
                break;
            }
            throw new HubPingStatus('rejected');
        }
    }

    if (!$supported || !$sentInfo) {
        throw new RuntimeException('Hub nie zakończył uzgadniania ADC.');
    }
    $pingMs = (int) round((microtime(true) - $started) * 1000);
    if ($requirementNote === null) {
        wait_for_pinger_presence($authenticatedAt, $profile);
    }
    $observedClients = [];
    foreach ($observedClientBySid as $identity) {
        $key = $identity['client'] . "\0" . $identity['version'];
        $observedClients[$key] ??= [
            'client' => $identity['client'],
            'version' => $identity['version'],
            'count' => 0,
        ];
        $observedClients[$key]['count']++;
    }
    foreach ($observedUsers as $userNick => $shareBytes) {
        $identity = $observedClientByNick[strtolower($userNick)] ?? null;
        if ($identity !== null) {
            $observedUsers[$userNick] = [
                'share_bytes' => $shareBytes,
                'client_name' => $identity['client'],
                'client_version' => $identity['version'],
            ];
        }
    }
    return [
        'ping_ms' => $pingMs,
        'hub_name' => $hubName ?: null,
        'hub_topic' => $hubTopic ?: null,
        'online_users' => $users !== [] ? count($users) : null,
        'shared_bytes' => $hubShared ?? ($ownInfoSeen && $sharedBySid !== []
            ? array_sum($sharedBySid) : null),
        'operators_online' => null,
        'observed_users' => $observedUsers !== [] ? $observedUsers : null,
        'observed_clients' => $observedClients !== [] ? array_values($observedClients) : null,
        'hub_server_version' => $hubServerVersion ?? null,
        'custom_source_data' => $customSourceData,
        'requirement_note' => $requirementNote === null ? null : substr($requirementNote, 0, 255),
    ];
}

function ping_one_hub_with_protocol(array $hub, string $nick, array $profile): array
{
    $stream = null;
    $tlsVerifiedBySystem = false;
    $connectMs = null;
    $certificateWarning = null;
    $handshakeComplete = false;
    try {
        [$stream, $started, $cert, $tlsVerifiedBySystem, $connectMs, $sessionTimeoutMs] = connect_hub($hub);
        $secure = in_array($hub['protocol'], ['ADCS', 'NMDCS'], true);
        if ($secure) {
            [$cert, $fingerprint] = current_certificate($stream);
            $certificateWarning = hub_certificate_pin_warning($hub, $fingerprint);
        }
        if (in_array($hub['protocol'], ['ADC', 'ADCS'], true)) {
            $stats = ping_adc($stream, $nick, $started, $profile, $sessionTimeoutMs, $handshakeComplete);
        } else {
            $stats = ping_nmdc($stream, $nick, $started, $profile, $sessionTimeoutMs, $handshakeComplete);
        }
        [$cert, $fingerprint] = current_certificate($stream);
        return $stats + certificate_metadata($cert, $fingerprint, $hub, $tlsVerifiedBySystem) + [
            'status' => 'online',
            'error' => $certificateWarning ?? ($stats['requirement_note'] ?? null),
            'connect_ms' => $connectMs,
        ];
    } catch (HubPingStatus $exception) {
        $secure = in_array($hub['protocol'], ['ADCS', 'NMDCS'], true);
        $cert = is_resource($stream) && $secure ? current_certificate($stream) : [null, null];
        $result = [
            'status' => $exception->status,
            'error' => $exception->getMessage(),
            'ping_ms' => null,
            'connect_ms' => $connectMs,
            'hub_name' => null,
            'hub_topic' => null,
            'online_users' => null,
            'shared_bytes' => null,
            'operators_online' => null,
        ] + certificate_metadata($cert[0], $cert[1], $hub, $tlsVerifiedBySystem);
        if ($handshakeComplete) {
            return hub_ping_failure_after_handshake(
                $result,
                true,
                $exception->getMessage(),
                $certificateWarning
            );
        }
        if ($exception->retryableNoResponse) {
            $result['_retryable_no_response'] = true;
        }
        return $result;
    } catch (Throwable $exception) {
        $secure = in_array($hub['protocol'], ['ADCS', 'NMDCS'], true);
        $cert = is_resource($stream) && $secure ? current_certificate($stream) : [null, null];
        $result = [
            'status' => $secure && str_contains(strtolower($exception->getMessage()), 'ssl') ? 'tls_error' : 'protocol_error',
            'error' => substr($exception->getMessage(), 0, 255),
            'ping_ms' => null,
            'connect_ms' => $connectMs,
            'hub_name' => null,
            'hub_topic' => null,
            'online_users' => null,
            'shared_bytes' => null,
            'operators_online' => null,
        ] + certificate_metadata($cert[0], $cert[1], $hub, $tlsVerifiedBySystem);
        if ($handshakeComplete) {
            return hub_ping_failure_after_handshake(
                $result,
                true,
                $exception->getMessage(),
                $certificateWarning
            );
        }
        if (pinned_hub_certificate_sha256($hub) !== null) {
            return $result;
        }
        return $result;
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }
}

function ping_one_hub(array $hub, string $nick, array $profile): array
{
    $result = ping_one_hub_with_protocol($hub, $nick, $profile);
    if ($result['status'] === 'online'
        || (($result['connect_ms'] ?? null) === null && $result['status'] !== 'tls_error')) {
        return $result;
    }

    foreach (['NMDC', 'NMDCS', 'ADC', 'ADCS'] as $protocol) {
        if (strcasecmp((string) $hub['protocol'], $protocol) === 0) {
            continue;
        }
        $candidate = $hub;
        $candidate['protocol'] = $protocol;
        $candidateResult = ping_one_hub_with_protocol($candidate, $nick, $profile);
        if ($candidateResult['status'] === 'online') {
            $note = 'Automatycznie dopasowano protokół ' . $protocol
                . ' na zgłoszonym hoście i porcie.';
            $candidateResult['error'] = substr(
                trim((string) ($candidateResult['error'] ?? '') . ' ' . $note),
                0,
                255
            );
            return $candidateResult;
        }
    }
    return $result;
}

function ping_one_hub_with_timeout_retries(array $hub, string $nick, array $profile, float $deadline): array
{
    $result = ping_one_hub($hub, $nick, $profile);
    foreach (PING_TIMEOUT_RETRY_DELAYS as $delayIndex => $delaySeconds) {
        if (empty($result['_retryable_no_response'])) {
            break;
        }
        $remaining = $deadline - microtime(true);
        $connectTimeoutSeconds = adaptive_ping_timeout_ms($hub, PING_CONNECT_TIMEOUT * 1000, 20000, 3) / 1000;
        $sessionTimeoutSeconds = adaptive_ping_timeout_ms($hub, PING_SESSION_TIMEOUT * 1000, 60000, 4) / 1000;
        $minimumAttemptBudget = $delaySeconds + $connectTimeoutSeconds + $sessionTimeoutSeconds;
        if ($remaining < $minimumAttemptBudget) {
            break;
        }

        fwrite(STDOUT, 'Hub ' . (string) ($hub['host'] ?? 'unknown') . ': brak odpowiedzi, ponowienie '
            . ($delayIndex + 1) . '/' . count(PING_TIMEOUT_RETRY_DELAYS)
            . ' za ' . $delaySeconds . " s.\n");
        sleep($delaySeconds);
        $result = ping_one_hub($hub, $nick, $profile);
    }
    unset($result['_retryable_no_response']);
    return $result;
}

function run_pinger(): void
{
    $lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'hublist-pinger-' . hash('sha256', __DIR__) . '.lock';
    $lock = fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Inny pinger jest już uruchomiony.');
    }

    $pdo = db();
    if (!website_pinger_enabled($pdo)) {
        fwrite(STDOUT, "Pinger WWW jest wyłączony w ustawieniach administratora.\n");
        return;
    }
    $measurementsEnabled = $pdo->query(
        "SELECT setting_value FROM app_settings WHERE setting_key='local_hub_measurements_enabled'"
    )->fetchColumn();
    if ($measurementsEnabled !== false && (string) $measurementsEnabled === '0') {
        fwrite(STDOUT, "Pomiary lokalnych hubów są wyłączone w ustawieniach administratora.\n");
        return;
    }

    $storedSettings = $pdo->query("SELECT setting_key,setting_value FROM app_settings WHERE setting_key IN
        ('pinger_nick','pinger_description','pinger_password','pinger_version','pinger_email','pinger_connection','pinger_interval','pinger_reconnect_seconds','pinger_presence_seconds',
         'pinger_tag_client','pinger_tag_version','pinger_tag_mode','pinger_tag_hubs','pinger_tag_slots')")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $nick = sanitize_nmdc_nick((string) ($storedSettings['pinger_nick'] ?? 'Hublist-Pinger'));
    if (strlen($nick) < 3) {
        $nick = 'Hublist-Pinger';
    }
    $interval = filter_var($storedSettings['pinger_interval'] ?? '48', FILTER_VALIDATE_INT);
    if ($interval === false || $interval < 5 || $interval > 10080) {
        throw new RuntimeException('Nieprawidłowy odstęp pingowania w ustawieniach.');
    }
    $reconnectDelay = (int) ($storedSettings['pinger_reconnect_seconds'] ?? 90);
    if ($reconnectDelay < 10 || $reconnectDelay > 600) {
        $reconnectDelay = 90;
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
        'presence_seconds' => $presenceSeconds,
    ];
    if ($profile['version'] === '') {
        $profile['version'] = '1,0091';
    }
    $limit = 100;
    global $argv;
    foreach ($argv as $argument) {
        if (preg_match('/^--limit=([0-9]+)$/', $argument, $match)) {
            $limit = min(500, max(1, (int) $match[1]));
        }
    }

    $hubs = $pdo->query(
        "SELECT h.* FROM hubs h
         WHERE h.status='approved' AND h.local_only=0
           AND NOT EXISTS (SELECT 1 FROM remote_pinger_leases l WHERE l.hub_id=h.id)
           AND NOT EXISTS (SELECT 1 FROM global_hubs other WHERE LOWER(TRIM(other.host))=LOWER(TRIM(h.host))
               AND other.last_ping_at >= UTC_TIMESTAMP() - INTERVAL $reconnectDelay SECOND)
           AND NOT EXISTS (SELECT 1 FROM hubs recent
               WHERE recent.id<>h.id AND recent.status IN ('approved','pending')
                 AND recent.last_ping_at >= UTC_TIMESTAMP() - INTERVAL $reconnectDelay SECOND
                 AND (LOWER(TRIM(recent.host))=LOWER(TRIM(h.host))
                   OR (h.country_ip IS NOT NULL AND recent.country_ip=h.country_ip)))
           AND (h.last_ping_at IS NULL OR h.last_ping_at <= UTC_TIMESTAMP() - INTERVAL $interval MINUTE)
         ORDER BY h.last_ping_at IS NULL DESC, h.last_ping_at ASC LIMIT $limit"
    )->fetchAll();
    $hubProfileRows = $pdo->query('SELECT hub_id,pinger_nick,pinger_description,pinger_password,pinger_version,pinger_email,
        pinger_connection,pinger_tag_client,pinger_tag_version,pinger_tag_mode,pinger_tag_hubs,pinger_tag_slots
        FROM remote_pinger_hubs WHERE is_owned=1')->fetchAll();
    $hubProfiles = [];
    foreach ($hubProfileRows as $hubProfileRow) {
        $hubProfiles[(int) $hubProfileRow['hub_id']] = $hubProfileRow;
    }
    $update = $pdo->prepare(
        'UPDATE hubs SET pinger_status=?, pinger_error=?, ping_ms=?, connect_ms=COALESCE(?,connect_ms), last_ping_at=UTC_TIMESTAMP(), last_ping_source="website_cron",
            tls_cert_valid=?, tls_cert_expires=?, tls_cert_issuer=?, tls_fingerprint=?,
            name=COALESCE(NULLIF(TRIM(?),""),name),
            hub_name=COALESCE(?,hub_name), hub_topic=COALESCE(?,hub_topic),
            online_users=IF(?="online",COALESCE(?,online_users),online_users),
            shared_bytes=IF(?="online",COALESCE(?,shared_bytes),shared_bytes),
            operators_online=IF(?="online",COALESCE(?,operators_online),operators_online),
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
    $updateCountry = $pdo->prepare(
        "UPDATE hubs SET country=?,country_source='ip',country_ip=?
         WHERE id=? AND (country_source IS NULL OR country_source <> 'manual')"
    );
    $history = $pdo->prepare(
        'INSERT INTO ping_history (hub_id,source,is_online,ping_ms,connect_ms,tls_cert_valid,tls_cert_expires,online_users,shared_bytes,operators_online)
         VALUES (?,"website_cron",?,?,?,?,?,?,?,?)'
    );
    $deadline = microtime(true) + PING_RUN_TIME_LIMIT;
    $checked = 0;
    foreach ($hubs as $hub) {
        if (microtime(true) >= $deadline) {
            fwrite(STDOUT, "Osiągnięto limit czasu jednego przebiegu; pozostałe huby sprawdzi następny cron.\n");
            break;
        }
        $hubNick = $nick;
        $hubProfile = $profile;
        $hubProfile['reported_share_bytes'] = random_pinger_share_bytes();
        $hubProfile['hub_encoding'] = $hub['hub_encoding'] ?? null;
        if (isset($hub['pinger_nick']) && $hub['pinger_nick'] !== '') {
            $hubNick = sanitize_nmdc_nick((string) $hub['pinger_nick']);
        }
        if (isset($hubProfiles[(int) $hub['id']])) {
            $override = $hubProfiles[(int) $hub['id']];
            $hubSettings = $storedSettings;
            $hubNickValue = $override['pinger_nick'] ?? null;
            if ($hubNickValue !== null) {
                $hubNick = sanitize_nmdc_nick((string) $hubNickValue);
            }
            foreach ([
                'pinger_description' => 'description',
                'pinger_password' => 'password',
                'pinger_version' => 'version',
                'pinger_email' => 'email',
                'pinger_connection' => 'connection',
            ] as $storedKey => $profileKey) {
                if ($override[$storedKey] !== null && $override[$storedKey] !== '') {
                    $hubProfile[$profileKey] = $storedKey === 'pinger_password'
                        ? decrypt_secret_value((string) $override[$storedKey])
                        : sanitize_nmdc_profile_field((string) $override[$storedKey]);
                }
            }
            $tagFields = [
                'pinger_tag_client' => 'pinger_tag_client',
                'pinger_tag_version' => 'pinger_tag_version',
                'pinger_tag_mode' => 'pinger_tag_mode',
                'pinger_tag_hubs' => 'pinger_tag_hubs',
                'pinger_tag_slots' => 'pinger_tag_slots',
            ];
            foreach ($tagFields as $storedKey => $settingKey) {
                if ($override[$storedKey] !== null && $override[$storedKey] !== '') {
                    $hubSettings[$settingKey] = (string) $override[$storedKey];
                }
            }
            $hubProfile['nmdc_tag'] = nmdc_client_tag($hubSettings);
            $hubProfile['metadata_version'] = (string) ($hubSettings['pinger_tag_version'] ?? '1.0');
        }
        if (strlen($hubNick) < 3) {
            $hubNick = $nick;
        }
        $hubProfile['stats_url'] = site_base_url() . '/hub.php?id=' . (int) $hub['id'];
        $result = ping_one_hub_with_timeout_retries($hub, $hubNick, $hubProfile, $deadline);
        if (($hub['country_source'] ?? null) !== 'manual') {
            try {
                $ip = public_hub_ip((string) $hub['host']);
                if (($hub['country_ip'] ?? null) !== $ip) {
                    $country = country_for_public_ip($ip);
                    $updateCountry->execute([$country, $ip, $hub['id']]);
                }
            } catch (Throwable $exception) {
                error_log('Hublist country lookup failed for hub ' . (int) $hub['id'] . ': ' . $exception->getMessage());
            }
        }
        $checked++;
        $measurementValues = pinger_measurement_values(
            (string) $result['status'],
            $result['online_users'],
            $result['shared_bytes'],
            $result['operators_online'] ?? null
        );
        $update->execute([
            $result['status'], $result['error'], $result['ping_ms'], $result['connect_ms'] ?? null,
            $result['tls_cert_valid'],
            $result['tls_cert_expires'], $result['tls_cert_issuer'], $result['tls_fingerprint'],
            $result['hub_name'], $result['hub_name'], $result['hub_topic'],
            $result['status'], $measurementValues['online_users'],
            $result['status'], $measurementValues['shared_bytes'],
            $result['status'], $measurementValues['operators_online'],
            $result['hub_server_description'] ?? null, $result['hub_max_users'] ?? null,
            $result['hub_min_share'] ?? null, $result['hub_min_slots'] ?? null,
            $result['hub_max_hubs'] ?? null, $result['hub_server_version'] ?? null,
            $result['hub_owner'] ?? null, $result['hub_category'] ?? null,
            $result['hub_encoding'] ?? null, $result['hub_advertised_host'] ?? null,
            $hub['id'],
        ]);
        $history->execute([
            $hub['id'], $result['status'] === 'online' ? 1 : 0, $result['ping_ms'],
            $result['connect_ms'] ?? null,
            $result['tls_cert_valid'], $result['tls_cert_expires'],
            $measurementValues['online_users'], $measurementValues['shared_bytes'],
            $measurementValues['operators_online'],
        ]);
        save_observed_hub_users(
            $pdo,
            $hub,
            $result['status'],
            $result['observed_users'] ?? null,
            $measurementValues['online_users']
        );
        save_observed_hub_ip_stats(
            $pdo,
            $hub,
            $result['status'],
            $result['observed_user_ips'] ?? null
        );
        save_observed_hub_client_stats(
            $pdo,
            $hub,
            $result['status'],
            $result['observed_clients'] ?? null
        );
        if ($result['status'] === 'online' && is_array($result['custom_source_data'] ?? null)) {
            save_hub_info_sources($pdo, (int) $hub['id'], (string) $hub['protocol'], $result['custom_source_data']);
        }
        printf("%s %s://%s:%d %s%s\n", gmdate('c'), strtolower($hub['protocol']), $hub['host'],
            (int) $hub['port'], $result['status'], $result['error'] ? ' (' . $result['error'] . ')' : '');
    }
    prune_hub_metric_history($pdo);
    $pdo->exec('DELETE FROM ping_history WHERE checked_at < UTC_TIMESTAMP() - INTERVAL ' . PING_HISTORY_DAYS . ' DAY');
    printf("Sprawdzone huby: %d z %d (limit czasu: %d s)\n", $checked, count($hubs), PING_RUN_TIME_LIMIT);
    flock($lock, LOCK_UN);
    fclose($lock);
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        run_pinger();
    } catch (Throwable $exception) {
        try {
            log_application_event(db(), 'error', 'pinger_cron', $exception->getMessage(), $exception);
        } catch (Throwable $loggingError) {
            error_log('Hublist could not save a website pinger error: ' . $loggingError->getMessage());
        }
        fwrite(STDERR, 'Hublist pinger error: ' . $exception->getMessage() . PHP_EOL);
        exit(1);
    }
}
