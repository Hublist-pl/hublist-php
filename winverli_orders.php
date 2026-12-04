<?php
declare(strict_types=1);
require __DIR__ . '/common.php';
require __DIR__ . '/winverli_orders_lib.php';
require __DIR__ . '/winverli_orders_secure_lib.php';
require __DIR__ . '/winverli_hosting_lib.php';
start_app_session();
$member = current_member();
if ($member === null) {
    redirect('login.php');
}
header('Cache-Control: no-store');
$error = '';
$notice = '';
$fields = ['hub_desc', 'hub_topic', 'hub_owner', 'hub_category', 'hub_security', 'opchat_name', 'max_users', 'min_share'];
$values = array_fill_keys($fields, '');

function wvo_upload_order_image(string $field, string $baseUrl): ?string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
        || !is_uploaded_file($file['tmp_name']) || !is_int($file['size'] ?? null)
        || $file['size'] < 1 || $file['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('invalid_image');
    }
    $info = @getimagesize($file['tmp_name']);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    if (!is_array($info) || !isset($types[$mime]) || ($info['mime'] ?? null) !== $mime
        || $info[0] < 1 || $info[1] < 1 || $info[0] > 2000 || $info[1] > 2000) {
        throw new InvalidArgumentException('invalid_image');
    }
    if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME)) !== 'https'
        || parse_url($baseUrl, PHP_URL_USER) !== null || parse_url($baseUrl, PHP_URL_QUERY) !== null
        || parse_url($baseUrl, PHP_URL_FRAGMENT) !== null) {
        throw new RuntimeException('invalid_public_base_url');
    }
    $directory = __DIR__ . '/uploads/winverli-hubs';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('image_directory_unavailable');
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $types[$mime];
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
        throw new RuntimeException('image_storage_failed');
    }
    return 'uploads/winverli-hubs/' . $filename;
}

$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : '';
if (!in_array($view, ['', 'mine', 'order'], true)) {
    $view = '';
}
try {
    $config = wvo_config(wvh_config(db(), app_config()));
} catch (Throwable $e) {
    error_log('WinVerliHub orders configuration error');
    $config = null;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_csrf();
    $name = $_POST['name'] ?? null;
    $password = $_POST['master_password'] ?? null;
    $confirmPassword = $_POST['master_password_confirm'] ?? null;
    $requestId = $_POST['order_request_id'] ?? null;
    foreach ($fields as $field) {
        $values[$field] = $_POST[$field] ?? '';
    }
    $uploaded = [];
    $uploadMayBeReferenced = false;
    unset($_POST['master_password'], $_POST['master_password_confirm']);
    try {
        if ($member['status'] !== 'approved') {
            throw new DomainException('not_approved');
        }
        if (!is_array($config) || !is_string($config['worker_id'] ?? null)
            || !is_string($config['hub_server_host'] ?? null)) {
            throw new DomainException('worker_unavailable');
        }
        if (!is_string($name) || !is_string($password) || !is_string($confirmPassword)
            || !is_string($requestId) || !preg_match('/\A[a-f0-9]{64}\z/', $requestId)
            || !hash_equals($password, $confirmPassword)) {
            throw new InvalidArgumentException('invalid_order');
        }
        $configuration = wvo_validate_configuration($values);
        $baseUrl = site_base_url();
        foreach (['hub_icon_url' => 'hub_icon', 'hub_logo_url' => 'hub_logo'] as $key => $field) {
            $path = wvo_upload_order_image($field, $baseUrl);
            if ($path !== null) {
                $uploaded[] = $path;
                $configuration[$key] = $baseUrl . '/' . $path;
            }
        }
        $uploadMayBeReferenced = true;
        $created = wvo_create_protected_order(db(), (int) $member['id'], trim($name),
            $requestId, $config['worker_id'], $password, $configuration);
        $uploaded = [];
        $values = array_fill_keys($fields, '');
        $notice = 'Zamówienie #' . (int) $created['id'] . ' przyjęto do realizacji. '
            . 'Nie zamykaj strony przed zapisaniem numeru zamówienia.';
        $requestId = bin2hex(random_bytes(32));
    } catch (DomainException $e) {
        $uploadMayBeReferenced = false;
        $error = match ($e->getMessage()) {
            'not_approved' => 'Konto musi być zatwierdzone przez administratora.',
            'limit_reached' => 'Osiągnięto limit zamówień dla konta.',
            'request_conflict' => 'To żądanie już wykorzystano w innym zamówieniu. Odśwież formularz.',
            'worker_unavailable' => 'Usługa zamówień jest chwilowo niedostępna.',
            'encryption_unavailable' => 'Nie udało się bezpiecznie przygotować zamówienia.',
            default => 'Nie można przyjąć zamówienia; skontaktuj się z administratorem.',
        };
    } catch (InvalidArgumentException $e) {
        $uploadMayBeReferenced = false;
        $error = 'Sprawdź dane formularza: nazwę, hasło, nazwy botów, limity i obrazki. Bot i OpChat muszą mieć różne nazwy, inne niż HubAdmin. Obrazki: PNG, JPG, GIF lub WebP, do 2 MB i 2000 × 2000 px.';
    } catch (Throwable $e) {
        error_log('WinVerliHub order creation failed');
        $error = 'Nie można przyjąć zamówienia: usługa lub baza jest niedostępna.';
    } finally {
        if (!$uploadMayBeReferenced) {
            foreach ($uploaded as $path) {
                if (is_file(__DIR__ . '/' . $path) && !unlink(__DIR__ . '/' . $path)) {
                    error_log('WinVerliHub order image cleanup failed');
                }
            }
        }
        unset($password, $confirmPassword);
    }
}
$rows = [];
$limit = 1;
$dbAvailable = true;
try {
    $pdo = db();
    $pdo->query('SELECT order_id FROM winverli_order_configuration WHERE 1=0');
    $stmt = $pdo->prepare('SELECT hub_limit FROM winverli_order_limits WHERE user_id=?');
    $stmt->execute([(int) $member['id']]);
    $value = $stmt->fetchColumn();
    $limit = $value === false ? 1 : (int) $value;
    $stmt = $pdo->prepare('SELECT id,name,status,created_at,hub_host,hub_port,
        (lease_until IS NOT NULL AND lease_until <= UTC_TIMESTAMP()) AS lease_expired
        FROM winverli_orders WHERE user_id=? ORDER BY id DESC');
    $stmt->execute([(int) $member['id']]);
    $rows = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('WinVerliHub orders database read error');
    $dbAvailable = false;
}
$labels = [
    'queued' => 'Oczekuje na workera',
    'claimed' => 'W realizacji — bez potwierdzenia',
    'awaiting_access' => 'Worker zgłosił sukces — dostęp i działanie niepotwierdzone',
    'reconciliation_required' => 'Wymaga ręcznej weryfikacji',
];
$orderReady = $member['status'] === 'approved' && $dbAvailable
    && is_array($config) && is_string($config['worker_id'] ?? null)
    && is_string($config['hub_server_host'] ?? null)
    && $limit > count($rows);
$requestId = $requestId ?? bin2hex(random_bytes(32));
page_start('WinVerliHub');
?>
<main><section class="panel"><h1><?= $view === 'mine' ? 'Moje huby WinVerliHub' : 'WinVerliHub' ?></h1>
    <?php if ($view !== 'mine'): ?>
    <p>Zamówienie tworzy osobny hub na skonfigurowanym serwerze Windows. Wybierz hasło master, którego nie używasz nigdzie indziej. Po instalacji sprawdź połączenie z hubem; status nie oznacza zewnętrznego testu dostępności.</p>
    <?php if ($member['status'] !== 'approved'): ?><p>Konto musi być zatwierdzone przez administratora.</p><?php endif; ?>
    <?php if (!$dbAvailable): ?><p>Usługa niedostępna: brak schematu lub połączenia z bazą.</p><?php endif; ?>
    <?php if ($config === null || !is_string($config['worker_id'] ?? null)
        || !is_string($config['hub_server_host'] ?? null)): ?><p>Usługa niedostępna: worker lub adres serwera huba nie jest skonfigurowany.</p><?php endif; ?>
    <?php if ($notice !== ''): ?><p class="success"><?= e($notice) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($dbAvailable): ?><p>Limit: <?= $limit ?>; wykorzystano: <?= count($rows) ?>. Wszystkie zamówienia zajmują limit, również wymagające weryfikacji.</p><?php endif; ?>
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="order_request_id" value="<?= e($requestId) ?>">
        <label class="field">Nazwa huba<input name="name" maxlength="64" required<?= $orderReady ? '' : ' disabled' ?>></label>
        <label class="field">Opis huba<input name="hub_desc" maxlength="500" value="<?= e(is_string($values['hub_desc']) ? $values['hub_desc'] : '') ?>"<?= $orderReady ? '' : ' disabled' ?>></label>
        <label class="field">Temat huba<input name="hub_topic" maxlength="500" value="<?= e(is_string($values['hub_topic']) ? $values['hub_topic'] : '') ?>"<?= $orderReady ? '' : ' disabled' ?>></label>
        <label class="field">Właściciel huba<input name="hub_owner" maxlength="150" value="<?= e(is_string($values['hub_owner']) ? $values['hub_owner'] : '') ?>"<?= $orderReady ? '' : ' disabled' ?>></label>
        <label class="field">Kategoria<input name="hub_category" maxlength="150" value="<?= e(is_string($values['hub_category']) ? $values['hub_category'] : '') ?>"<?= $orderReady ? '' : ' disabled' ?>></label>
        <label class="field">Nazwa bota<input name="hub_security" maxlength="32" placeholder="HubBot" value="<?= e(is_string($values['hub_security']) ? $values['hub_security'] : '') ?>"<?= $orderReady ? '' : ' disabled' ?>></label>
        <label class="field">Nazwa OpChatu<input name="opchat_name" maxlength="32" placeholder="OpChat" value="<?= e(is_string($values['opchat_name']) ? $values['opchat_name'] : '') ?>"<?= $orderReady ? '' : ' disabled' ?>><small>Nazwy botów: litery ASCII, cyfry, _, -, [ i ]; nie mogą być identyczne ani równe HubAdmin.</small></label>
        <label class="field">Ikona huba<input type="file" name="hub_icon" accept="image/png,image/jpeg,image/gif,image/webp"<?= $orderReady ? '' : ' disabled' ?>></label>
        <label class="field">Logo huba<input type="file" name="hub_logo" accept="image/png,image/jpeg,image/gif,image/webp"<?= $orderReady ? '' : ' disabled' ?>><small>Obrazki będą publicznie dostępne. Każdy maks. 2 MB i 2000 × 2000 px.</small></label>
        <details><summary>Ustawienia zaawansowane</summary>
            <label class="field">Maksymalna liczba użytkowników (1–6000)<input type="number" name="max_users" min="1" max="6000" value="<?= e(is_string($values['max_users']) ? $values['max_users'] : '') ?>"<?= $orderReady ? '' : ' disabled' ?>></label>
            <label class="field">Minimalny share w MiB (0–1048576)<input type="number" name="min_share" min="0" max="1048576" value="<?= e(is_string($values['min_share']) ? $values['min_share'] : '') ?>"<?= $orderReady ? '' : ' disabled' ?>></label>
        </details>
        <label class="field">Hasło master (6–256 drukowalnych znaków ASCII, bez | i $)
            <input type="password" name="master_password" minlength="6" maxlength="256" autocomplete="new-password" required<?= $orderReady ? '' : ' disabled' ?>>
        </label>
        <label class="field">Powtórz hasło master
            <input type="password" name="master_password_confirm" minlength="6" maxlength="256" autocomplete="new-password" required<?= $orderReady ? '' : ' disabled' ?>>
        </label>
        <button type="submit"<?= $orderReady ? '' : ' disabled' ?>>Zamów hub</button>
    </form>
    <?php endif; ?>
    <?php if ($view !== 'order' && $dbAvailable && $rows === []): ?><p>Nie masz jeszcze zamówionych hubów.</p><?php endif; ?>
    <?php if ($view !== 'order' && $rows !== []): ?><h2>Twoje zamówienia</h2><ul>
    <?php foreach ($rows as $row):
        $status = $row['status'] === 'claimed' && (int) $row['lease_expired']
            ? 'Lease wygasł — wymagana ręczna weryfikacja' : ($labels[$row['status']] ?? 'Nieznany status — wymagana weryfikacja');
        if ($row['status'] === 'awaiting_access' && is_string($row['hub_host']) && $row['hub_host'] !== ''
            && is_numeric($row['hub_port']) && (int) $row['hub_port'] > 0) {
            $status .= ' — adres: ' . $row['hub_host'] . ':' . (int) $row['hub_port']
                . ' (zweryfikuj połączenie samodzielnie)';
        } ?>
        <li>#<?= (int) $row['id'] ?> <?= e($row['name']) ?> — <?= e($status) ?>
            <a href="winverli_admin.php?id=<?= (int) $row['id'] ?>">Zarządzaj — WinVerliAdmin</a></li>
    <?php endforeach; ?></ul><?php endif; ?>
    <?php if ($view === 'mine' && !$dbAvailable): ?><p>Nie można odczytać Twoich hubów: brak schematu lub połączenia z bazą.</p><?php endif; ?>
</section></main>
<?php page_end(); ?>
