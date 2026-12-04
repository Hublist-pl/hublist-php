<?php
declare(strict_types=1);

require_once __DIR__ . '/winverli_orders_lib.php';
require_once __DIR__ . '/winverli_worker_pairing_lib.php';

function wvh_config(PDO $pdo, #[\SensitiveParameter] array $config): array
{
    $stmt = $pdo->query("SELECT setting_key,setting_value FROM app_settings WHERE setting_key IN
        ('winverli_hosting_config','winverli_hosting_orders_enabled','winverli_hosting_pairing_enabled',
         'winverli_hosting_worker_id','winverli_hosting_host','winverli_hosting_orders_bearer',
         'winverli_hosting_pairing_bearer')");
    $values = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $values[$row['setting_key']] = $row['setting_value'];
    }
    if ($values === []) {
        return $config;
    }
    if (($values['winverli_hosting_config'] ?? null) !== '1'
        || !in_array($values['winverli_hosting_orders_enabled'] ?? null, ['0', '1'], true)
        || !in_array($values['winverli_hosting_pairing_enabled'] ?? null, ['0', '1'], true)
        || !is_string($values['winverli_hosting_worker_id'] ?? null)
        || !is_string($values['winverli_hosting_host'] ?? null)
        || !is_string($values['winverli_hosting_orders_bearer'] ?? null)
        || !str_starts_with($values['winverli_hosting_orders_bearer'], 'enc:v1:')
        || !is_string($values['winverli_hosting_pairing_bearer'] ?? null)
        || !str_starts_with($values['winverli_hosting_pairing_bearer'], 'enc:v1:')) {
        throw new RuntimeException('Nieprawidłowa konfiguracja hostingu.');
    }
    $config['winverli_orders'] = [
        'enabled' => $values['winverli_hosting_orders_enabled'] === '1',
        'worker_id' => $values['winverli_hosting_worker_id'],
        'hub_server_host' => $values['winverli_hosting_host'],
        'bearer_secret' => decrypt_secret_value($values['winverli_hosting_orders_bearer']),
    ];
    $config['winverli_worker_pairing'] = [
        'enabled' => $values['winverli_hosting_pairing_enabled'] === '1',
        'bearer_secret' => decrypt_secret_value($values['winverli_hosting_pairing_bearer']),
    ];
    if (!wvp_valid_hex($config['winverli_orders']['worker_id'], 32)
        || !wvo_valid_hub_host($config['winverli_orders']['hub_server_host'])
        || !wvp_valid_hex($config['winverli_orders']['bearer_secret'], 64)
        || !wvp_valid_hex($config['winverli_worker_pairing']['bearer_secret'], 64)) {
        throw new RuntimeException('Nieprawidłowa konfiguracja hostingu.');
    }
    return $config;
}

function wvh_save_config(PDO $pdo, #[\SensitiveParameter] array $fileConfig, #[\SensitiveParameter] array $input): void
{
    $pdo->beginTransaction();
    try {
        $pdo->query("SELECT setting_key FROM app_settings WHERE setting_key='winverli_hosting_config' FOR UPDATE");
        $current = wvh_config($pdo, $fileConfig);
        $orders = $current['winverli_orders'] ?? [];
        $pairing = $current['winverli_worker_pairing'] ?? [];
        $worker = $input['worker_id'] ?? '';
        $host = $input['hub_server_host'] ?? '';
        $ordersBearer = ($input['orders_bearer'] ?? '') !== ''
            ? $input['orders_bearer'] : ($orders['bearer_secret'] ?? '');
        $pairingBearer = ($input['pairing_bearer'] ?? '') !== ''
            ? $input['pairing_bearer'] : ($pairing['bearer_secret'] ?? '');
        if (!is_string($worker) || !wvp_valid_hex($worker, 32)
            || !is_string($host) || !wvo_valid_hub_host($host)
            || !is_string($ordersBearer) || !wvp_valid_hex($ordersBearer, 64)
            || !is_string($pairingBearer) || !wvp_valid_hex($pairingBearer, 64)
            || !is_bool($input['orders_enabled'] ?? null)
            || !is_bool($input['pairing_enabled'] ?? null)) {
            throw new InvalidArgumentException('Podaj poprawny identyfikator, adres i tokeny.');
        }
        $ordersChanged = $worker !== ($orders['worker_id'] ?? '')
            || $ordersBearer !== ($orders['bearer_secret'] ?? '');
        if ($ordersChanged) {
            if (($orders['enabled'] ?? false) === true || $input['orders_enabled']
                || (int) $pdo->query("SELECT COUNT(*) FROM winverli_orders WHERE status IN
                    ('queued','claimed','reconciliation_required')")->fetchColumn() !== 0) {
                throw new DomainException('Przed zmianą workera lub tokenu wyłącz zamówienia, zatrzymaj panel Windows i rozlicz oczekujące zamówienia.');
            }
        }
        if ($pairingBearer !== ($pairing['bearer_secret'] ?? '')
            && (($pairing['enabled'] ?? false) === true || $input['pairing_enabled']
                || (int) $pdo->query("SELECT COUNT(*) FROM winverli_worker_pair_requests
                    WHERE status IN ('pending','proved') AND expires_at>UTC_TIMESTAMP()")->fetchColumn() !== 0)) {
            throw new DomainException('Przed zmianą tokenu parowania wyłącz parowanie i rozlicz oczekujące prośby.');
        }
        $values = [
            'winverli_hosting_config' => '1',
            'winverli_hosting_orders_enabled' => $input['orders_enabled'] ? '1' : '0',
            'winverli_hosting_pairing_enabled' => $input['pairing_enabled'] ? '1' : '0',
            'winverli_hosting_worker_id' => $worker,
            'winverli_hosting_host' => $host,
            'winverli_hosting_orders_bearer' => encrypt_secret_value($ordersBearer),
            'winverli_hosting_pairing_bearer' => encrypt_secret_value($pairingBearer),
        ];
        $stmt = $pdo->prepare("INSERT INTO app_settings (setting_key,setting_value)
            VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        foreach ($values as $key => $value) {
            $stmt->execute([$key, $value]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function wvh_set_port_confirmation(PDO $pdo, int $orderId, int $port, bool $confirmed): void
{
    if ($orderId < 1 || $port < 1 || $port > 65535) {
        throw new InvalidArgumentException('Nieprawidłowe zamówienie lub port.');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT hub_port,status FROM winverli_orders WHERE id=? FOR UPDATE");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($order) || $order['status'] !== 'awaiting_access'
            || (int) $order['hub_port'] !== $port) {
            throw new DomainException('Port zamówienia zmienił się lub hub nie ma potwierdzonego wyniku instalacji.');
        }
        $stmt = $pdo->prepare('INSERT INTO winverli_port_forwarding (order_id,port,confirmed,updated_at)
            VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE port=VALUES(port),
            confirmed=VALUES(confirmed),updated_at=VALUES(updated_at)');
        $stmt->execute([$orderId, $port, $confirmed ? 1 : 0]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function wvh_create_recovery_request(PDO $pdo, int $userId, int $orderId, #[\SensitiveParameter] string $message): int
{
    $message = trim($message);
    if ($userId < 1 || $orderId < 1 || !preg_match('/\A[\s\S]{1,1000}\z/u', $message)) {
        throw new InvalidArgumentException('Wybierz hub i wpisz opis do 1000 znaków.');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM winverli_orders WHERE id=? AND user_id=? FOR UPDATE');
        $stmt->execute([$orderId, $userId]);
        if ($stmt->fetchColumn() === false) {
            throw new DomainException('Wybrany hub nie należy do Twojego konta.');
        }
        $stmt = $pdo->prepare("SELECT id FROM winverli_recovery_requests WHERE order_id=? AND status='open'");
        $stmt->execute([$orderId]);
        if ($stmt->fetchColumn() !== false) {
            throw new DomainException('Dla tego huba istnieje już otwarte zgłoszenie.');
        }
        $stmt = $pdo->prepare("INSERT INTO winverli_recovery_requests (order_id,user_id,message,status)
            VALUES (?,?,?,'open')");
        $stmt->execute([$orderId, $userId, $message]);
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

function wvh_close_recovery_request(PDO $pdo, int $requestId): void
{
    if ($requestId < 1) {
        throw new InvalidArgumentException('Nieprawidłowe zgłoszenie.');
    }
    $stmt = $pdo->prepare("UPDATE winverli_recovery_requests SET status='closed',closed_at=UTC_TIMESTAMP()
        WHERE id=? AND status='open'");
    $stmt->execute([$requestId]);
    if ($stmt->rowCount() !== 1) {
        throw new DomainException('Zgłoszenie nie istnieje lub jest już zamknięte.');
    }
}
