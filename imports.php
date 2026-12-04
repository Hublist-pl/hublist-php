<?php
declare(strict_types=1);

function public_hub_sources(?PDO $pdo = null): array
{
    $builtIn = [
        [
            'id' => 'te-home',
            'name' => 'Team Elite',
            'url' => 'https://www.te-home.net/?do=hublist&get=hublist.xml.bz2',
            'format' => 'bz2',
        ],
        [
            'id' => 'dchublist-org',
            'name' => 'dchublist.org',
            'url' => 'https://dchublist.org/hublist.xml.bz2',
            'format' => 'bz2',
        ],
        [
            'id' => 'pwiam',
            'name' => 'Public DC Hublist (PWiAM)',
            'url' => 'https://hublist.pwiam.com/hublist.xml.bz2',
            'format' => 'bz2',
        ],
        [
            'id' => 'dchublist-biz',
            'name' => 'dchublist.biz',
            'url' => 'https://dchublist.biz/?do=hublist&get=hublist.xml.bz2',
            'format' => 'bz2',
        ],
        [
            'id' => 'dchublists-com',
            'name' => 'dchublists.com',
            'url' => 'https://dchublists.com/?do=hublist&get=hublist.xml.bz2',
            'format' => 'bz2',
        ],
        [
            'id' => 'hublist-pl',
            'name' => 'Hublist.pl',
            'url' => site_base_url() . '/hublist.xml.bz2',
            'format' => 'bz2',
        ],
        [
            'id' => 'dcnf',
            'name' => 'DCNF Hublist',
            'url' => 'https://dcnf.github.io/Hublist/hublist.xml.bz2',
            'format' => 'bz2',
        ],
        [
            'id' => 'adchub-com',
            'name' => 'FulDC++ Hublist (adchub.com)',
            'url' => 'https://adchub.com/hublist.xml',
            'format' => 'xml',
        ],
    ];
    if ($pdo === null) {
        return $builtIn;
    }
    $sources = [];
    foreach ($pdo->query("SELECT source_key,source_name,feed_url,feed_format FROM global_hub_feed_sources
        WHERE is_active=1 ORDER BY is_builtin DESC,source_name")->fetchAll() as $source) {
        $sources[] = [
            'id' => (string) $source['source_key'],
            'name' => (string) $source['source_name'],
            'url' => (string) $source['feed_url'],
            'format' => (string) $source['feed_format'],
        ];
    }
    return $sources;
}

function validate_global_hub_feed_url(string $url): array
{
    if (strlen($url) > 500 || filter_var($url, FILTER_VALIDATE_URL) === false) {
        throw new InvalidArgumentException('Podaj poprawny publiczny adres HTTPS listy hubów.');
    }
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['fragment']) || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
        throw new InvalidArgumentException('Źródło musi używać HTTPS na standardowym porcie 443, bez danych logowania ani fragmentu URL.');
    }
    $host = strtolower(trim((string) $parts['host'], '[]'));
    if (!valid_host($host)) {
        throw new InvalidArgumentException('Adres źródła musi wskazywać publiczną nazwę hosta lub publiczny adres IP.');
    }
    return [$url, $host];
}

function public_source_resolve_entry(string $host): ?string
{
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return null;
    }
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (!is_array($records)) {
        throw new RuntimeException('Nie udało się rozwiązać DNS źródła.');
    }
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    foreach ($records as $record) {
        $address = $record['ip'] ?? $record['ipv6'] ?? null;
        if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP, $flags) !== false) {
            $resolveAddress = str_contains($address, ':') ? '[' . $address . ']' : $address;
            return $host . ':443:' . $resolveAddress;
        }
    }
    throw new RuntimeException('Źródło DNS nie wskazuje publicznego adresu IP.');
}

function add_global_hub_feed_source(PDO $pdo, string $name, string $url, string $format): void
{
    $name = trim($name);
    $length = utf8_length($name);
    if ($length === null || $length < 2 || $length > 100) {
        throw new InvalidArgumentException('Nazwa źródła musi mieć od 2 do 100 znaków.');
    }
    if (!in_array($format, ['xml', 'json', 'bz2'], true)) {
        throw new InvalidArgumentException('Wybierz obsługiwany format XML, JSON lub BZip2 XML.');
    }
    [, $host] = validate_global_hub_feed_url(trim($url));
    public_source_resolve_entry($host);
    $url = trim($url);
    $existing = $pdo->prepare('SELECT source_key FROM global_hub_feed_sources WHERE feed_url=? LIMIT 1');
    $existing->execute([$url]);
    if ($existing->fetchColumn()) {
        throw new InvalidArgumentException('Ten adres listy hubów jest już skonfigurowany.');
    }
    $sourceKey = 'custom-' . substr(hash('sha256', $url), 0, 32);
    try {
        $insert = $pdo->prepare(
            'INSERT INTO global_hub_feed_sources (source_key,source_name,feed_url,feed_format,is_builtin)
             VALUES (?,?,?,?,0)'
        );
        $insert->execute([$sourceKey, $name, $url, $format]);
    } catch (PDOException $exception) {
        if ((string) $exception->getCode() === '23000') {
            throw new InvalidArgumentException('Źródło o takim adresie jest już skonfigurowane.');
        }
        throw $exception;
    }
}

function delete_global_hub_feed_source(PDO $pdo, int $sourceId): void
{
    $pdo->beginTransaction();
    try {
        $select = $pdo->prepare('SELECT source_key,is_builtin FROM global_hub_feed_sources WHERE id=? FOR UPDATE');
        $select->execute([$sourceId]);
        $source = $select->fetch();
        if (!$source) {
            throw new InvalidArgumentException('Nie znaleziono źródła do usunięcia.');
        }
        if ((int) $source['is_builtin'] === 1) {
            throw new InvalidArgumentException('Wbudowanego źródła nie można usunąć.');
        }
        $pdo->prepare('DELETE FROM global_hub_sources WHERE source_id=?')->execute([$source['source_key']]);
        $pdo->prepare('DELETE FROM global_hub_feed_sources WHERE id=?')->execute([$sourceId]);
        $pdo->exec('DELETE FROM global_hubs WHERE NOT EXISTS
            (SELECT 1 FROM global_hub_sources s WHERE s.global_hub_id=global_hubs.id)');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function fetch_public_hub_sources(?PDO $pdo = null): array
{
    if ($pdo === null) {
        $pdo = db();
    }

    $results = [];
    $sources = public_hub_sources($pdo);
    if ($sources === []) {
        return [];
    }
    if (!function_exists('curl_multi_init')) {
        foreach ($sources as $source) {
            $results[$source['id']] = [
                'source' => $source,
                'error' => 'Synchronizacja wymaga włączonego rozszerzenia PHP cURL (także w konfiguracji PHP-FPM).',
            ];
        }
        return $results;
    }

    $multi = curl_multi_init();
    $requests = [];
    $bodies = [];
    foreach ($sources as $source) {
        try {
            [, $host] = validate_global_hub_feed_url($source['url']);
            $resolveEntry = public_source_resolve_entry($host);
        } catch (Throwable $exception) {
            $results[$source['id']] = ['source' => $source, 'error' => $exception->getMessage()];
            continue;
        }
        $handle = curl_init($source['url']);
        if ($handle === false) {
            $bodies[$source['id']] = '';
            $results[$source['id']] = ['source' => $source, 'error' => 'Nie udało się utworzyć zapytania cURL.'];
            continue;
        }
        $bodies[$source['id']] = '';
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Hublist-PHP/1.0 (verified public hublist import)',
            CURLOPT_HTTPHEADER => ['Accept: application/xml, application/json, application/x-bzip2'],
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bodies, $source): int {
                $bodies[$source['id']] .= $chunk;
                return strlen($bodies[$source['id']]) <= 4194304 ? strlen($chunk) : 0;
            },
        ]);
        if ($resolveEntry !== null) {
            curl_setopt($handle, CURLOPT_RESOLVE, [$resolveEntry]);
        }
        curl_multi_add_handle($multi, $handle);
        $requests[$source['id']] = ['handle' => $handle, 'source' => $source];
    }

    $active = 0;
    do {
        do {
            $status = curl_multi_exec($multi, $active);
        } while ($status === CURLM_CALL_MULTI_PERFORM);
        if ($active > 0) {
            $selected = curl_multi_select($multi, 1.0);
            if ($selected === -1) {
                usleep(100000);
            }
        }
    } while ($active > 0 && $status === CURLM_OK);

    foreach ($requests as $id => $request) {
        $handle = $request['handle'];
        $source = $request['source'];
        $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
        if ($status !== CURLM_OK || $error !== '' || $httpCode < 200 || $httpCode >= 300) {
            $results[$id] = ['source' => $source, 'error' => $error ?: 'HTTP ' . $httpCode];
            continue;
        }
        try {
            $hubs = parse_public_hub_feed($bodies[$id], $source);
            $results[$id] = ['source' => $source, 'hubs' => $hubs];
        } catch (Throwable $exception) {
            $results[$id] = ['source' => $source, 'error' => $exception->getMessage()];
        }
    }
    curl_multi_close($multi);
    return $results;
}

function public_hub_feed_adchub_text(string $text): string
{
    if (!function_exists('iconv')
        || !preg_match('/^[\x00-\x{00FF}]*$/u', $text)
        || !preg_match('/[ÐÑ]/u', $text)) {
        return $text;
    }

    $latin1Bytes = iconv('UTF-8', 'ISO-8859-1', $text);
    if ($latin1Bytes === false) {
        return $text;
    }
    $corrected = iconv('Windows-1251', 'UTF-8', $latin1Bytes);
    return $corrected !== false
        && preg_match('/\p{Cyrillic}{3}/u', $corrected)
        && preg_match('/[\x{00C0}-\x{00FF}]{3}/u', $text)
        ? $corrected
        : $text;
}

function parse_public_hub_feed(string $body, array $source): array
{
    if (($source['format'] ?? '') === 'bz2') {
        $body = decompress_public_hub_feed($body);
        $source['format'] = 'xml';
    }
    if (strlen($body) > 4194304) {
        throw new RuntimeException('Lista przekroczyła limit rozmiaru.');
    }
    if ($source['format'] === 'json') {
        $document = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        if (!isset($document['hublist']) || !is_array($document['hublist'])) {
            throw new RuntimeException('W źródle JSON brakuje listy hublist.');
        }
        $items = $document['hublist'];
        $generatedAt = public_hub_feed_datetime($document['about']['update'] ?? null);
    } else {
        if (!class_exists(DOMDocument::class)) {
            throw new RuntimeException('Odczyt listy XML wymaga włączonego rozszerzenia DOM w PHP.');
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($body, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new RuntimeException('Nieprawidłowy dokument XML.');
        }
        $generatedAt = public_hub_feed_datetime($document->documentElement?->getAttribute('Generated'));
        $items = [];
        foreach ($document->getElementsByTagName('Hub') as $element) {
            $item = [];
            foreach ($element->attributes as $attribute) {
                $item[strtolower($attribute->nodeName)] = $attribute->nodeValue;
            }
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $item[strtolower($child->tagName)] = $child->textContent;
                }
            }
            $items[] = $item;
        }
    }

    $hubs = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $fields = [];
        foreach ($item as $key => $value) {
            if (is_scalar($value)) {
                $fields[strtolower((string) $key)] = trim((string) $value);
            }
        }
        if (($source['id'] ?? '') === 'adchub-com') {
            foreach (['name', 'country', 'description', 'software'] as $textField) {
                if (isset($fields[$textField])) {
                    $fields[$textField] = public_hub_feed_adchub_text($fields[$textField]);
                }
            }
        }
        $address = $fields['address'] ?? '';
        $secureAddress = $fields['secure'] ?? '';
        if (preg_match('/^(?:adc|adcs|nmdc|nmdcs|dchub):\/\//i', $secureAddress)) {
            $address = $secureAddress;
        } elseif ($address !== '' && !preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $address)) {
            $address = 'nmdc://' . $address;
        }
        if ($address === '' || stripos($address, 'do not connect') !== false) {
            continue;
        }
        $endpoint = public_hub_endpoint($address);
        if ($endpoint === null) {
            continue;
        }
        $protocol = $endpoint['protocol'];
        $host = $endpoint['host'];
        $port = $endpoint['port'];
        $connectionUrl = $endpoint['connection_url'];
        $failoverEndpoint = null;
        $failover = trim((string) ($fields['failover'] ?? ''));
        if ($failover !== '') {
            $failoverEndpoint = public_hub_endpoint($failover, $protocol);
            if ($failoverEndpoint !== null
                && ($failoverEndpoint['protocol'] !== $protocol
                    || ($failoverEndpoint['host'] === $host && $failoverEndpoint['port'] === $port))) {
                $failoverEndpoint = null;
            }
        }
        $name = trim((string) ($fields['name'] ?? $address));
        if ($name === '') {
            $name = $address;
        }
        $users = public_hub_feed_integer($fields['users'] ?? null);
        $sharedBytes = public_hub_feed_integer($fields['shared'] ?? null);
        $remoteStatus = trim((string) ($fields['status'] ?? ''));

        $hubs[] = [
            'name' => utf8_truncate($name, 150),
            'protocol' => $protocol,
            'host' => substr($host, 0, 253),
            'port' => $port,
            'connection_url' => $connectionUrl,
            'country' => isset($fields['country']) && preg_match('/^[a-z]{2}$/i', $fields['country'])
                ? strtoupper($fields['country'])
                : null,
            'country_name' => isset($fields['country']) ? utf8_truncate($fields['country'], 80) : null,
            'description' => isset($fields['description']) ? utf8_truncate($fields['description'], 5000) : null,
            'software' => isset($fields['software']) ? utf8_truncate($fields['software'], 120) : null,
            'remote_status' => $remoteStatus !== '' ? utf8_truncate($remoteStatus, 40) : null,
            'online_users' => $users,
            'shared_bytes' => $sharedBytes,
            'encoding' => public_hub_feed_text($fields['encoding'] ?? null, 40),
            'website' => public_hub_feed_url($fields['website'] ?? null),
            'contact_email' => public_hub_feed_text($fields['email'] ?? null, 254),
            'asn' => public_hub_feed_text($fields['asn'] ?? null, 160),
            'operators' => public_hub_feed_integer($fields['operators'] ?? null, 4294967295),
            'bots' => public_hub_feed_integer($fields['bots'] ?? null, 4294967295),
            'infected' => public_hub_feed_integer($fields['infected'] ?? null, 4294967295),
            'reliability' => public_hub_feed_decimal($fields['reliability'] ?? null),
            'rating' => public_hub_feed_text($fields['rating'] ?? null, 40),
            'minshare_bytes' => public_hub_feed_integer($fields['minshare'] ?? null),
            'minslots' => public_hub_feed_integer($fields['minslots'] ?? null, 4294967295),
            'maxhubs' => public_hub_feed_integer($fields['maxhubs'] ?? null, 4294967295),
            'maxusers' => public_hub_feed_integer($fields['maxusers'] ?? null, 4294967295),
            'failover_host' => $failoverEndpoint['host'] ?? null,
            'failover_port' => $failoverEndpoint['port'] ?? null,
            'feed_generated_at' => $generatedAt,
        ];
    }
    return $hubs;
}

function public_hub_endpoint(string $address, ?string $defaultProtocol = null): ?array
{
    $address = trim($address);
    if ($address === '' || stripos($address, 'do not connect') !== false) {
        return null;
    }
    if (!preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $address)) {
        $scheme = match ($defaultProtocol) {
            'ADC' => 'adc',
            'ADCS' => 'adcs',
            'NMDCS' => 'nmdcs',
            'DCHUB' => 'dchub',
            default => 'nmdc',
        };
        $address = $scheme . '://' . $address;
    }
    $parts = parse_url($address);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
        || isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }
    $protocol = match (strtolower((string) $parts['scheme'])) {
        'adc' => 'ADC',
        'adcs' => 'ADCS',
        'nmdc' => 'NMDC',
        'nmdcs' => 'NMDCS',
        'dchub' => 'DCHUB',
        default => '',
    };
    $host = strtolower(trim((string) $parts['host'], '[]'));
    if ($protocol === '' || !valid_host($host)) {
        return null;
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : protocol_default_port($protocol);
    if ($port < 1 || $port > 65535) {
        return null;
    }
    $connectHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
    $url = strtolower((string) $parts['scheme']) . '://' . $connectHost . ':' . $port
        . (is_string($parts['path'] ?? null) ? $parts['path'] : '')
        . (is_string($parts['query'] ?? null) ? '?' . $parts['query'] : '');
    if (strlen($url) > 1000) {
        $url = strtolower((string) $parts['scheme']) . '://' . $connectHost . ':' . $port;
    }
    return [
        'protocol' => $protocol,
        'host' => substr($host, 0, 253),
        'port' => $port,
        'connection_url' => $url,
    ];
}

function public_hub_feed_datetime(mixed $value): ?string
{
    if (!is_scalar($value) || trim((string) $value) === '') {
        return null;
    }
    $raw = trim((string) $value);
    try {
        $date = ctype_digit($raw)
            ? (new DateTimeImmutable('@' . $raw))
            : new DateTimeImmutable($raw, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return null;
    }
}

function public_hub_feed_text(mixed $value, int $maximum): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $text = trim((string) $value);
    return $text === '' ? null : utf8_truncate($text, $maximum);
}

function public_hub_feed_url(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $url = trim($value);
    if ($url === '') {
        return null;
    }
    $parts = parse_url($url);
    return strlen($url) <= 500 && is_array($parts)
        && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        && isset($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
        ? $url : null;
}

function public_hub_feed_decimal(mixed $value): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $number = trim((string) $value);
    if (!preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', $number) || (float) $number > 100) {
        return null;
    }
    return number_format((float) $number, 2, '.', '');
}

function decompress_public_hub_feed(string $body): string
{
    if (!function_exists('bzopen') || !function_exists('bzread')) {
        throw new RuntimeException('Odczyt skompresowanej listy hubów (.bz2) wymaga rozszerzenia BZip2 w PHP.');
    }
    if (strlen($body) > 4194304) {
        throw new RuntimeException('Skompresowana lista hubów przekroczyła limit 4 MB.');
    }
    if (!str_starts_with($body, 'BZh')) {
        throw new RuntimeException('Serwer źródła nie zwrócił pliku BZip2 (brak sygnatury BZh).');
    }

    $temporaryFile = tempnam(sys_get_temp_dir(), 'hublist-feed-');
    if ($temporaryFile === false) {
        throw new RuntimeException('Nie udało się utworzyć pliku tymczasowego do rozpakowania listy hubów.');
    }

    try {
        $written = file_put_contents($temporaryFile, $body, LOCK_EX);
        if ($written !== strlen($body)) {
            throw new RuntimeException('Nie udało się zapisać tymczasowego pliku skompresowanej listy hubów.');
        }
        $compressed = bzopen($temporaryFile, 'r');
        if ($compressed === false) {
            throw new RuntimeException('Rozszerzenie BZip2 w PHP odrzuciło plik źródła mimo poprawnej sygnatury BZh.');
        }
        $output = '';
        try {
            while (true) {
                $chunk = bzread($compressed, 8192);
                if ($chunk === false) {
                    throw new RuntimeException('Nie udało się rozpakować skompresowanej listy hubów (BZip2).');
                }
                if ($chunk === '') {
                    break;
                }
                $output .= $chunk;
                if (strlen($output) > 4194304) {
                    throw new RuntimeException('Rozpakowana lista hubów przekroczyła limit 4 MB.');
                }
            }
        } finally {
            bzclose($compressed);
        }
        return $output;
    } finally {
        if (!unlink($temporaryFile)) {
            error_log('Hublist feed temporary file could not be removed.');
        }
    }
}

function public_hub_feed_integer(mixed $value, int $maximum = PHP_INT_MAX): ?int
{
    if (!is_scalar($value)) {
        return null;
    }
    $digits = trim((string) $value);
    if (!preg_match('/^\d+(?:\.\d+)?$/', $digits)) {
        return null;
    }
    $integerPart = ltrim(explode('.', $digits, 2)[0], '0');
    $integerPart = $integerPart !== '' ? $integerPart : '0';
    $maximumValue = (string) $maximum;
    if (strlen($integerPart) > strlen($maximumValue)
        || (strlen($integerPart) === strlen($maximumValue) && strcmp($integerPart, $maximumValue) > 0)) {
        return null;
    }
    return (int) $integerPart;
}

function sync_global_hublist(PDO $pdo, ?array $providedFeeds = null): array
{
    $feeds = $providedFeeds ?? fetch_public_hub_sources($pdo);

    $insertHub = $pdo->prepare(
        'INSERT INTO global_hubs
            (protocol,host,port,name,country,description,software,remote_status,online_users,shared_bytes,
             encoding,website,contact_email,asn,operators,bots,infected,reliability,rating,minshare_bytes,
             minslots,maxhubs,maxusers,failover_host,failover_port,last_seen_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())'
    );
    $updateHub = $pdo->prepare(
        'UPDATE global_hubs SET name=?,country=COALESCE(?,country),description=COALESCE(?,description),
            software=COALESCE(?,software),remote_status=COALESCE(?,remote_status),
            online_users=COALESCE(?,online_users),shared_bytes=COALESCE(?,shared_bytes),
            encoding=COALESCE(?,encoding),website=COALESCE(?,website),contact_email=COALESCE(?,contact_email),
            asn=COALESCE(?,asn),operators=COALESCE(?,operators),bots=COALESCE(?,bots),
            infected=COALESCE(?,infected),reliability=COALESCE(?,reliability),rating=COALESCE(?,rating),
            minshare_bytes=COALESCE(?,minshare_bytes),minslots=COALESCE(?,minslots),
            maxhubs=COALESCE(?,maxhubs),maxusers=COALESCE(?,maxusers),
            failover_host=COALESCE(?,failover_host),failover_port=COALESCE(?,failover_port),
            last_seen_at=UTC_TIMESTAMP() WHERE id=?'
    );
    $findHub = $pdo->prepare(
        'SELECT id FROM global_hubs WHERE protocol=? AND
            ((host=? AND port=?) OR (failover_host=? AND failover_port=?)) LIMIT 1'
    );
    $linkSource = $pdo->prepare(
        'INSERT INTO global_hub_sources
            (global_hub_id,source_id,source_name,feed_url,connection_url,feed_generated_at,last_seen_at)
         VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())'
            . ' ON DUPLICATE KEY UPDATE source_name=VALUES(source_name),feed_url=VALUES(feed_url),'
            . 'connection_url=VALUES(connection_url),feed_generated_at=VALUES(feed_generated_at),last_seen_at=UTC_TIMESTAMP()'
    );
    $updateSourceState = $pdo->prepare(
        'UPDATE global_hub_feed_sources
         SET last_checked_at=UTC_TIMESTAMP(),last_feed_generated_at=?,last_error=? WHERE source_key=?'
    );

    $seenHubs = 0;
    $sourceLinks = 0;
    $synchronizedFeeds = 0;
    $errors = [];
    $pdo->beginTransaction();
    try {
        foreach ($feeds as $feed) {
            $source = $feed['source'];
            if (isset($feed['error'])) {
                $errors[] = $source['name'] . ': ' . $feed['error'];
                $updateSourceState->execute([null, substr($feed['error'], 0, 255), $source['id']]);
                continue;
            }
            if ($feed['hubs'] === []) {
                $errors[] = $source['name'] . ': lista hubów nie zawiera poprawnych wpisów; zachowano poprzedni stan.';
                $updateSourceState->execute([null, 'Lista hubów nie zawiera poprawnych wpisów.', $source['id']]);
                continue;
            }
            $removeOldLinks = $pdo->prepare('DELETE FROM global_hub_sources WHERE source_id=?');
            $removeOldLinks->execute([$source['id']]);
            $feedGeneratedAt = null;
            foreach ($feed['hubs'] as $hub) {
                $feedGeneratedAt ??= $hub['feed_generated_at'];
                $hubId = false;
                $candidateEndpoints = [
                    [$hub['host'], $hub['port']],
                    [$hub['failover_host'], $hub['failover_port']],
                ];
                foreach ($candidateEndpoints as [$candidateHost, $candidatePort]) {
                    if ($candidateHost === null || $candidatePort === null) {
                        continue;
                    }
                    $findHub->execute([
                        $hub['protocol'], $candidateHost, $candidatePort, $candidateHost, $candidatePort,
                    ]);
                    $hubId = $findHub->fetchColumn();
                    if ($hubId !== false) {
                        break;
                    }
                }
                $hubValues = [
                    $hub['name'], $hub['country_name'], $hub['description'], $hub['software'],
                    $hub['remote_status'], $hub['online_users'], $hub['shared_bytes'], $hub['encoding'],
                    $hub['website'], $hub['contact_email'], $hub['asn'], $hub['operators'], $hub['bots'],
                    $hub['infected'], $hub['reliability'], $hub['rating'], $hub['minshare_bytes'],
                    $hub['minslots'], $hub['maxhubs'], $hub['maxusers'], $hub['failover_host'],
                    $hub['failover_port'],
                ];
                if ($hubId === false) {
                    $insertHub->execute([
                        $hub['protocol'], $hub['host'], $hub['port'], ...$hubValues,
                    ]);
                    $hubId = (int) $pdo->lastInsertId();
                } else {
                    $updateHub->execute([...$hubValues, (int) $hubId]);
                    $hubId = (int) $hubId;
                }
                $linkSource->execute([
                    $hubId, $source['id'], $source['name'], $source['url'], $hub['connection_url'],
                    $hub['feed_generated_at'],
                ]);
                $seenHubs++;
                $sourceLinks++;
            }
            $synchronizedFeeds++;
            $updateSourceState->execute([$feedGeneratedAt, null, $source['id']]);
        }
        if ($synchronizedFeeds > 0) {
            $pdo->exec('DELETE FROM global_hubs WHERE NOT EXISTS
                (SELECT 1 FROM global_hub_sources s WHERE s.global_hub_id=global_hubs.id)');
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    foreach ($errors as $message) {
        try {
            log_application_event($pdo, 'error', 'global_hublist_sync', $message);
        } catch (Throwable $loggingException) {
            error_log('Hublist could not save a global hublist sync error: ' . $loggingException->getMessage());
        }
    }
    if ($synchronizedFeeds > 0) {
        try {
            log_application_event(
                $pdo,
                'info',
                'global_hublist_sync',
                sprintf('Synchronizacja zakończona: źródła=%d, huby źródłowe=%d, powiązania=%d.', $synchronizedFeeds, $seenHubs, $sourceLinks)
            );
        } catch (Throwable $loggingException) {
            error_log('Hublist could not save a global hublist sync summary: ' . $loggingException->getMessage());
        }
    }

    if ($synchronizedFeeds === 0) {
        throw new RuntimeException('Nie znaleziono źródła z poprawnymi wpisami. Zachowano poprzednią globalną listę. '
            . ($errors !== [] ? implode('; ', $errors) : 'Brak skonfigurowanych aktywnych źródeł.'));
    }

    return [
        'feeds' => $synchronizedFeeds,
        'hubs_seen' => $seenHubs,
        'source_links' => $sourceLinks,
        'errors' => $errors,
    ];
}

function import_public_hubs(PDO $pdo): array
{
    $feeds = fetch_public_hub_sources($pdo);
    $available = 0;
    $newHubs = 0;
    $sourceLinks = 0;
    $errors = [];
    $findHub = $pdo->prepare("SELECT id,status FROM hubs WHERE host=? AND port=? AND protocol=? AND status <> 'rejected' LIMIT 1");
    $insertHub = $pdo->prepare(
        "INSERT INTO hubs (name,protocol,host,port,country,country_source,description,software,submission_source,status)
         VALUES (?,?,?,?,?,IF(? IS NULL,NULL,'feed'),?,?,'feed','pending')"
    );
    $insertSource = $pdo->prepare(
        'INSERT IGNORE INTO hub_sources (hub_id,source_id,source_name,feed_url) VALUES (?,?,?,?)'
    );

    $pdo->beginTransaction();
    try {
        foreach ($feeds as $feed) {
            if (isset($feed['error'])) {
                $errors[] = $feed['source']['name'] . ': ' . $feed['error'];
                continue;
            }
            $available++;
            $source = $feed['source'];
            foreach ($feed['hubs'] as $hub) {
                $findHub->execute([$hub['host'], $hub['port'], $hub['protocol']]);
                $existing = $findHub->fetch();
                if ($existing) {
                    $hubId = (int) $existing['id'];
                } else {
                    $insertHub->execute([
                        $hub['name'], $hub['protocol'], $hub['host'], $hub['port'],
                        $hub['country'], $hub['country'], $hub['description'], $hub['software'],
                    ]);
                    $hubId = (int) $pdo->lastInsertId();
                    $newHubs++;
                }
                $insertSource->execute([$hubId, $source['id'], $source['name'], $source['url']]);
                $sourceLinks += $insertSource->rowCount();
            }
        }
        if ($available === 0) {
            throw new RuntimeException('Żadne publiczne źródło nie odpowiedziało; nie dodano hubów. Spróbuj ponownie później.');
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return [
        'feeds' => $available,
        'new_hubs' => $newHubs,
        'source_links' => $sourceLinks,
        'errors' => $errors,
    ];
}
