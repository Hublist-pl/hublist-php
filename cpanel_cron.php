<?php
declare(strict_types=1);

function cpanel_cron_settings(PDO $pdo): array
{
    $statement = $pdo->query("SELECT setting_key,setting_value FROM app_settings
        WHERE setting_key IN ('cpanel_cron_host','cpanel_cron_username','cpanel_cron_token','cpanel_cron_php')");
    $settings = $statement->fetchAll(PDO::FETCH_KEY_PAIR);

    return [
        'host' => (string) ($settings['cpanel_cron_host'] ?? ''),
        'username' => (string) ($settings['cpanel_cron_username'] ?? ''),
        'token' => isset($settings['cpanel_cron_token'])
            ? decrypt_secret_value((string) $settings['cpanel_cron_token'])
            : '',
        'php' => (string) ($settings['cpanel_cron_php'] ?? ''),
    ];
}

function cpanel_cron_api_call(array $settings, string $function, array $parameters = []): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Rozszerzenie cURL jest wymagane do komunikacji z Cron API cPanel.');
    }

    $query = [
        'cpanel_jsonapi_user' => $settings['username'],
        'cpanel_jsonapi_apiversion' => '2',
        'cpanel_jsonapi_module' => 'Cron',
        'cpanel_jsonapi_func' => $function,
    ];
    $url = 'https://' . $settings['host'] . ':2083/json-api/cpanel?'
        . http_build_query($query + $parameters, '', '&', PHP_QUERY_RFC3986);
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Nie udało się przygotować połączenia z Cron API cPanel.');
    }

    curl_setopt_array($curl, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: cpanel ' . $settings['username'] . ':' . $settings['token'],
            'Accept: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $body = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);

    if (!is_string($body)) {
        throw new RuntimeException('Błąd połączenia z Cron API cPanel: ' . ($curlError !== '' ? $curlError : 'brak odpowiedzi.'));
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        throw new RuntimeException('Cron API cPanel zwróciło HTTP ' . $httpStatus . '. Sprawdź host, token i uprawnienia API.');
    }

    $response = json_decode($body, true);
    $result = is_array($response) ? ($response['cpanelresult'] ?? null) : null;
    if (!is_array($result) || !is_array($result['event'] ?? null) || !is_array($result['data'] ?? null)) {
        throw new RuntimeException('Cron API cPanel zwróciło odpowiedź w nieoczekiwanym formacie.');
    }

    $data = $result['data'];
    $operation = is_array($data[0] ?? null) ? $data[0] : [];
    if ((int) ($result['event']['result'] ?? 0) !== 1
        || ($function !== 'listcron' && (int) ($operation['status'] ?? 0) !== 1)) {
        $messages = array_filter(
            array_map('strval', [
                $operation['reason'] ?? '',
                $operation['statusmsg'] ?? '',
                $result['event']['reason'] ?? '',
            ]),
            static fn(string $message): bool => $message !== ''
        );
        throw new RuntimeException('Cron API cPanel nie wykonało operacji.'
            . ($messages !== [] ? ' ' . implode(' ', $messages) : ' Sprawdź uprawnienia tokenu.'));
    }

    if ($function !== 'listcron') {
        return $data;
    }

    $cronLines = [];
    foreach ($data as $line) {
        if (!is_array($line)) {
            throw new RuntimeException('Cron API cPanel zwróciło nieprawidłowy wpis cron.');
        }
        if (array_key_exists('command', $line)) {
            $cronLines[] = $line;
        } elseif (count($line) !== 1 || !array_key_exists('count', $line)) {
            throw new RuntimeException('Cron API cPanel zwróciło nieprawidłowy wpis cron.');
        }
    }

    return $cronLines;
}

function set_website_pinger_cpanel_cron(PDO $pdo, bool $enabled): void
{
    $settings = cpanel_cron_settings($pdo);
    $validHost = filter_var($settings['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        || preg_match('/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))+$/', $settings['host']);
    if (!$validHost
        || !preg_match('/^[A-Za-z0-9_]{1,32}$/', $settings['username'])
        || $settings['token'] === ''
        || !preg_match('~^/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+$~', $settings['php'])
        || preg_match('~(?:^|/)\.\.(?:/|$)~', $settings['php'])
        || !preg_match('~/(?:php|ea-php)[0-9.]*$~', $settings['php'])) {
        throw new RuntimeException('Najpierw zapisz prawidłowy host, nazwę użytkownika, token API i ścieżkę PHP CLI w ustawieniach crona.');
    }

    $scriptPath = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'pinger.php');
    if (!is_string($scriptPath)) {
        throw new RuntimeException('Nie można ustalić bezwzględnej ścieżki do pinger.php.');
    }

    $marker = 'hublist-website-pinger-managed';
    $command = escapeshellarg($settings['php']) . ' ' . escapeshellarg($scriptPath) . ' --limit=500 # ' . $marker;
    $lines = cpanel_cron_api_call($settings, 'listcron');
    $managedLines = $lines;
    if (!array_is_list($managedLines)) {
        throw new RuntimeException('Cron API cPanel zwróciło listę cronów w nieoczekiwanym formacie.');
    }
    foreach ($managedLines as $line) {
        if (!is_array($line) || !array_key_exists('command', $line)) {
            throw new RuntimeException('Cron API cPanel zwróciło nieprawidłowy wpis cron.');
        }
    }
    if ($enabled) {
        foreach ($managedLines as $line) {
            $lineCommand = (string) ($line['command'] ?? '');
            if (str_contains($lineCommand, 'pinger.php') && !str_contains($lineCommand, $marker)) {
                throw new RuntimeException('W cPanel istnieje już inny cron uruchamiający pinger.php. Usuń go ręcznie przed włączeniem zarządzanego harmonogramu, aby uniknąć podwójnych uruchomień.');
            }
        }
    }
    $managedLines = array_values(array_filter(
        $managedLines,
        static fn(array $line): bool => str_contains((string) ($line['command'] ?? ''), $marker)
    ));

    $targetLineKey = null;
    if ($enabled) {
        foreach ($managedLines as $line) {
            $isHourly = (string) ($line['minute'] ?? '') === '0'
                && (string) ($line['hour'] ?? '') === '*'
                && (string) ($line['day'] ?? '') === '*'
                && (string) ($line['month'] ?? '') === '*'
                && (string) ($line['weekday'] ?? '') === '*'
                && (string) ($line['command'] ?? '') === $command;
            if ($isHourly) {
                $targetLineKey = $line['linekey'] ?? null;
                break;
            }
        }

        if (!is_string($targetLineKey) && !is_int($targetLineKey)) {
            cpanel_cron_api_call($settings, 'add_line', [
                'command' => $command,
                'minute' => '0',
                'hour' => '*',
                'day' => '*',
                'month' => '*',
                'weekday' => '*',
            ]);
            $freshLines = cpanel_cron_api_call($settings, 'listcron');
            if (!array_is_list($freshLines)) {
                throw new RuntimeException('Cron API cPanel zwróciło listę cronów w nieoczekiwanym formacie.');
            }
            $managedLines = [];
            foreach ($freshLines as $line) {
                if (!is_array($line) || !array_key_exists('command', $line)) {
                    throw new RuntimeException('Cron API cPanel zwróciło nieprawidłowy wpis cron.');
                }
                if (str_contains((string) $line['command'], $marker)) {
                    $managedLines[] = $line;
                }
                $isHourly = (string) ($line['minute'] ?? '') === '0'
                    && (string) ($line['hour'] ?? '') === '*'
                    && (string) ($line['day'] ?? '') === '*'
                    && (string) ($line['month'] ?? '') === '*'
                    && (string) ($line['weekday'] ?? '') === '*'
                    && (string) ($line['command'] ?? '') === $command;
                if ($isHourly && (is_string($line['linekey'] ?? null) || is_int($line['linekey'] ?? null))) {
                    $targetLineKey = $line['linekey'];
                    break;
                }
            }
            if (!is_string($targetLineKey) && !is_int($targetLineKey)) {
                throw new RuntimeException('Nie udało się potwierdzić utworzenia godzinowego crona w cPanel; nie zmieniono dotychczasowych wpisów.');
            }
        }
    }

    usort(
        $managedLines,
        static fn(array $left, array $right): int => (int) ($right['count'] ?? 0) <=> (int) ($left['count'] ?? 0)
    );
    foreach ($managedLines as $line) {
        $lineKey = $line['linekey'] ?? null;
        if (!is_string($lineKey) && !is_int($lineKey)) {
            throw new RuntimeException('cPanel nie zwrócił identyfikatora istniejącego zadania cron; nie zmieniono harmonogramu.');
        }
        if ($enabled && hash_equals((string) $targetLineKey, (string) $lineKey)) {
            continue;
        }
        $lineNumber = $line['count'] ?? null;
        if (!is_int($lineNumber) && (!is_string($lineNumber) || !ctype_digit($lineNumber))) {
            throw new RuntimeException('Cron API cPanel nie zwróciło numeru wiersza do usunięcia.');
        }
        cpanel_cron_api_call($settings, 'remove_line', ['line' => (string) $lineNumber]);
    }

    if ($enabled) {
        $pdo->exec("INSERT INTO app_settings (setting_key,setting_value) VALUES ('pinger_interval','60')
            ON DUPLICATE KEY UPDATE setting_value='60'");
    }
}
