<?php
declare(strict_types=1);

if (!isset($pdo) || !function_exists('admin_logged_in') || !admin_logged_in()) {
    http_response_code(403);
    exit('Brak uprawnień.');
}

$hostingSection = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
$hostingView = is_string($_GET['hosting_view'] ?? null) ? $_GET['hosting_view'] : '';
if ($hostingView === '' && isset($_GET['hosting_filter'])) {
    $hostingSection = 'winverlihub';
    $hostingView = 'hubs';
}
if ($hostingSection !== 'winverlihub') {
    ?>
    <section class="panel"><h2>Hosting</h2>
        <p>Wybierz usługę hostingu.</p>
        <p><a class="button" href="?tab=hosting&amp;section=winverlihub">WinVerliHub</a></p>
    </section>
    <?php
    return;
}
if (!in_array($hostingView, ['add', 'hubs', 'settings', 'requests'], true)) {
    ?>
    <section class="panel"><h2>Hosting — WinVerliHub</h2>
        <p>Wybierz dział w menu po lewej stronie.</p>
    </section>
    <?php
    return;
}
$hostingError = '';
$hostingOrdersError = '';
$hostingOrders = [];
$hostingConfig = [];
$recoveryError = '';
$recoveryRequests = [];
$recoveryPage = filter_var($_GET['recovery_page'] ?? '1', FILTER_VALIDATE_INT);
$recoveryPage = $recoveryPage === false ? 1 : max(1, $recoveryPage);
$recoveryPages = 1;
$hostingPage = filter_var($_GET['hosting_page'] ?? '1', FILTER_VALIDATE_INT);
$hostingPage = $hostingPage === false ? 1 : max(1, $hostingPage);
$hostingPages = 1;
$hostingFilter = is_string($_GET['hosting_filter'] ?? null) ? $_GET['hosting_filter'] : 'all';
if (!in_array($hostingFilter, ['all', 'waiting_port', 'forwarding'], true)) {
    $hostingFilter = 'all';
}
if ($hostingView === 'settings') try {
    $effective = wvh_config($pdo, app_config());
    $ordersConfig = $effective['winverli_orders'] ?? [];
    $pairingConfig = $effective['winverli_worker_pairing'] ?? [];
    $hostingConfig = [
        'orders_enabled' => ($ordersConfig['enabled'] ?? false) === true,
        'pairing_enabled' => ($pairingConfig['enabled'] ?? false) === true,
        'worker_id' => is_string($ordersConfig['worker_id'] ?? null) ? $ordersConfig['worker_id'] : '',
        'hub_server_host' => is_string($ordersConfig['hub_server_host'] ?? null) ? $ordersConfig['hub_server_host'] : '',
        'orders_token_set' => is_string($ordersConfig['bearer_secret'] ?? null) && $ordersConfig['bearer_secret'] !== '',
        'pairing_token_set' => is_string($pairingConfig['bearer_secret'] ?? null) && $pairingConfig['bearer_secret'] !== '',
    ];
    unset($effective, $ordersConfig, $pairingConfig);
} catch (Throwable $exception) {
    error_log('WinVerliHub hosting configuration unavailable');
    $hostingError = 'Nie można odczytać ustawień hostingu. Sprawdź konfigurację i połączenie z bazą.';
}
if ($hostingView === 'hubs') try {
    $where = match ($hostingFilter) {
        'waiting_port' => " WHERE o.hub_port IS NULL AND o.status IN ('queued','claimed')",
        'forwarding' => " WHERE o.status='awaiting_access' AND o.hub_port IS NOT NULL
            AND (p.order_id IS NULL OR p.confirmed=0 OR p.port<>o.hub_port)",
        default => '',
    };
    $join = ' FROM winverli_orders o LEFT JOIN winverli_port_forwarding p ON p.order_id=o.id';
    $count = (int) $pdo->query('SELECT COUNT(*)' . $join . $where)->fetchColumn();
    $hostingPages = max(1, (int) ceil($count / 50));
    $hostingPage = min($hostingPage, $hostingPages);
    $offset = ($hostingPage - 1) * 50;
    $hostingOrders = $pdo->query("SELECT o.id,o.user_id,o.username,o.name,o.status,o.hub_host,o.hub_port,
        o.created_at,o.completed_at,p.port AS confirmed_port,p.confirmed,p.updated_at AS port_updated_at
        " . $join . $where . " ORDER BY o.id DESC LIMIT 50 OFFSET " . $offset)->fetchAll();
} catch (Throwable $exception) {
    error_log('WinVerliHub hosting orders unavailable');
    $hostingOrdersError = 'Nie można odczytać zamówień lub potwierdzeń portów. Sprawdź schemat i połączenie z bazą.';
}
if ($hostingView === 'requests') try {
    $recoveryCount = (int) $pdo->query('SELECT COUNT(*) FROM winverli_recovery_requests')->fetchColumn();
    $recoveryPages = max(1, (int) ceil($recoveryCount / 50));
    $recoveryPage = min($recoveryPage, $recoveryPages);
    $recoveryOffset = ($recoveryPage - 1) * 50;
    $recoveryRequests = $pdo->query("SELECT r.id,r.status,r.message,r.created_at,r.order_id,
        o.name,o.username FROM winverli_recovery_requests r JOIN winverli_orders o ON o.id=r.order_id
        ORDER BY (r.status='open') DESC,r.id DESC LIMIT 50 OFFSET " . $recoveryOffset)->fetchAll();
} catch (Throwable $exception) {
    error_log('WinVerliHub recovery requests admin unavailable');
    $recoveryError = 'Nie można odczytać zgłoszeń odzyskania. Sprawdź schemat i połączenie z bazą.';
}
$hostingLabels = [
    'queued' => 'Oczekuje na workera i port',
    'claimed' => 'W realizacji — wynik niepotwierdzony',
    'awaiting_access' => 'Instalacja zgłoszona — dostęp niepotwierdzony',
    'reconciliation_required' => 'Wymaga ręcznej weryfikacji',
];
$hostingUsers = [];
$hostingUsersError = '';
if ($hostingView === 'add') {
    try {
        $hostingUsers = $pdo->query("SELECT id,username FROM users WHERE status='approved' ORDER BY username,id")->fetchAll();
    } catch (Throwable $exception) {
        error_log('WinVerliHub administrator user list unavailable');
        $hostingUsersError = 'Nie można odczytać użytkowników. Sprawdź połączenie z bazą.';
    }
}
?>
<section class="panel">
    <?php if ($hostingView === 'add'): ?>
    <h2>WinVerliHub — Dodaj hub</h2>
    <p>Hub zostanie przypisany wybranemu użytkownikowi i dodany do kolejki workera. Obowiązuje jego limit zamówień. Worker musi być uruchomiony; samo złożenie zamówienia nie potwierdza instalacji ani dostępności.</p>
    <p>Hasło master przekaż właścicielowi bezpiecznym kanałem, nie przez nieszyfrowane połączenie z hubem.</p>
    <?php if ($hostingUsersError !== ''): ?><p class="error"><?= e($hostingUsersError) ?></p>
    <?php elseif ($hostingUsers === []): ?><p>Brak zatwierdzonych użytkowników.</p>
    <?php else: ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="create_winverli_hub">
            <input type="hidden" name="order_request_id" value="<?= e(bin2hex(random_bytes(32))) ?>">
            <label class="field">Właściciel
                <select name="user_id" required>
                    <option value="">Wybierz użytkownika</option>
                    <?php foreach ($hostingUsers as $user): ?><option value="<?= (int) $user['id'] ?>"><?= e($user['username']) ?> (#<?= (int) $user['id'] ?>)</option><?php endforeach; ?>
                </select>
            </label>
            <label class="field">Nazwa huba<input name="name" maxlength="64" required></label>
            <label class="field">Hasło master (6–256 drukowalnych znaków ASCII, bez | i $)
                <input type="password" name="master_password" minlength="6" maxlength="256" autocomplete="new-password" required>
            </label>
            <label class="field">Powtórz hasło master
                <input type="password" name="master_password_confirm" minlength="6" maxlength="256" autocomplete="new-password" required>
            </label>
            <button type="submit">Dodaj hub</button>
        </form>
    <?php endif; ?>
    <?php elseif ($hostingView === 'settings'): ?>
    <h2>WinVerliHub — Ustawienia</h2>
    <p>Worker działa w panelu Windows. Adres karty i zakres portów ustawia się w tym panelu.</p>
    <p><a class="button secondary" href="winverli_worker_pair_admin.php">Parowanie workera</a>
        <a class="button secondary" href="winverli_orders_admin.php">Limity zamówień</a></p>
    <h3>Ustawienia strony</h3>
    <?php if ($hostingError !== ''): ?><p class="error"><?= e($hostingError) ?></p><?php else: ?>
        <p>Tokeny nie są wyświetlane. Puste pole pozostawia obecny token. Przed zmianą tokenu zamówień lub workera wyłącz zamówienia, zatrzymaj panel Windows i rozlicz oczekujące zamówienia. Token trzeba również zmienić w panelu Windows.</p>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_winverli_hosting">
            <label><input type="checkbox" name="orders_enabled" value="1"<?= $hostingConfig['orders_enabled'] ? ' checked' : '' ?>> Zamówienia włączone</label>
            <label><input type="checkbox" name="pairing_enabled" value="1"<?= $hostingConfig['pairing_enabled'] ? ' checked' : '' ?>> Parowanie włączone</label>
            <label class="field">Identyfikator workera<input name="worker_id" maxlength="32" value="<?= e($hostingConfig['worker_id']) ?>" required></label>
            <label class="field">Publiczny DNS lub IP bez portu<input name="hub_server_host" maxlength="253" value="<?= e($hostingConfig['hub_server_host']) ?>" required></label>
            <label class="field">Nowy token zamówień (<?= $hostingConfig['orders_token_set'] ? 'ustawiony' : 'brak' ?>)
                <input type="password" name="orders_bearer" maxlength="64" autocomplete="new-password"></label>
            <label class="field">Nowy token parowania (<?= $hostingConfig['pairing_token_set'] ? 'ustawiony' : 'brak' ?>)
                <input type="password" name="pairing_bearer" maxlength="64" autocomplete="new-password"></label>
            <button type="submit">Zapisz ustawienia</button>
        </form>
    <?php endif; ?>
    <?php elseif ($hostingView === 'requests'): ?>
    <h2>WinVerliHub — Zgłoszenia odzyskania</h2>
    <?php if ($recoveryError !== ''): ?><p class="error"><?= e($recoveryError) ?></p>
    <?php elseif ($recoveryRequests === []): ?><p>Brak zgłoszeń odzyskania.</p>
    <?php else: ?>
        <div class="table-wrap"><table><thead><tr><th>Zgłoszenie</th><th>Hub i użytkownik</th><th>Opis</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($recoveryRequests as $request): ?><tr>
            <td>#<?= (int) $request['id'] ?><br><?= e($request['created_at']) ?> UTC</td>
            <td>#<?= (int) $request['order_id'] ?> <?= e($request['name']) ?><br><?= e($request['username']) ?></td>
            <td><?= nl2br(e($request['message'])) ?></td>
            <td><?= $request['status'] === 'open' ? 'Otwarte' : 'Zamknięte' ?>
                <?php if ($request['status'] === 'open'): ?><form method="post">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="close_winverli_recovery">
                    <input type="hidden" name="id" value="<?= (int) $request['id'] ?>">
                    <button class="secondary" type="submit">Zamknij zgłoszenie</button>
                </form><?php endif; ?>
            </td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php if ($recoveryPages > 1): ?><nav class="pager" aria-label="Strony zgłoszeń">
            <?php if ($recoveryPage > 1): ?><a href="?tab=hosting&amp;section=winverlihub&amp;hosting_view=requests&amp;recovery_page=<?= $recoveryPage - 1 ?>">← Nowsze</a><?php endif; ?>
            <span>Strona <?= $recoveryPage ?> z <?= $recoveryPages ?></span>
            <?php if ($recoveryPage < $recoveryPages): ?><a href="?tab=hosting&amp;section=winverlihub&amp;hosting_view=requests&amp;recovery_page=<?= $recoveryPage + 1 ?>">Starsze →</a><?php endif; ?>
        </nav><?php endif; ?>
    <?php endif; ?>
    <?php elseif ($hostingView === 'hubs'): ?>
    <h2>WinVerliHub — Huby</h2>
    <h3>Zamówienia i przekierowania</h3>
    <p>Lista obejmuje również zamówienia oczekujące i wymagające weryfikacji. Zgłoszona instalacja nie potwierdza działania ani dostępności z internetu.</p>
    <p>Potwierdzenie jest ręczną adnotacją administratora. Nie ustawia routera, nie sprawdza zapory ani nie potwierdza dostępu z internetu.</p>
    <nav class="admin-settings-nav" aria-label="Filtry zamówień">
        <a href="?tab=hosting&amp;section=winverlihub&amp;hosting_view=hubs&amp;hosting_filter=all"<?= $hostingFilter === 'all' ? ' aria-current="page"' : '' ?>>Wszystkie zamówienia</a>
        <a href="?tab=hosting&amp;section=winverlihub&amp;hosting_view=hubs&amp;hosting_filter=waiting_port"<?= $hostingFilter === 'waiting_port' ? ' aria-current="page"' : '' ?>>Oczekujące na port</a>
        <a href="?tab=hosting&amp;section=winverlihub&amp;hosting_view=hubs&amp;hosting_filter=forwarding"<?= $hostingFilter === 'forwarding' ? ' aria-current="page"' : '' ?>>Niepotwierdzone przekierowania</a>
    </nav>
    <?php if ($hostingOrdersError !== ''): ?><p class="error"><?= e($hostingOrdersError) ?></p>
    <?php elseif ($hostingOrders === []): ?><p>Brak zamówień dla wybranego filtra.</p>
    <?php else: ?>
        <div class="table-wrap"><table><thead><tr><th>Zamówienie</th><th>Użytkownik</th><th>Hub</th><th>Status</th><th>Adres / port</th><th>Przekierowanie</th></tr></thead><tbody>
        <?php foreach ($hostingOrders as $order):
            $hasPort = $order['status'] === 'awaiting_access' && $order['hub_port'] !== null;
            $confirmed = $hasPort && (int) $order['confirmed'] === 1
                && (int) $order['confirmed_port'] === (int) $order['hub_port'];
        ?>
            <tr><td>#<?= (int) $order['id'] ?><br><?= e($order['created_at']) ?> UTC</td>
                <td>#<?= (int) $order['user_id'] ?> <?= e($order['username']) ?></td>
                <td><?= e($order['name']) ?></td>
                <td><?= e($hostingLabels[$order['status']] ?? $order['status']) ?></td>
                <td><?= $hasPort ? e($order['hub_host']) . ':' . (int) $order['hub_port'] : 'Brak przydzielonego portu' ?></td>
                <td><?php if (!$hasPort): ?>Bez portu / wymaga weryfikacji
                    <?php else: ?>
                        <?= $confirmed ? 'Ręcznie potwierdzone' : 'Niepotwierdzone' ?>
                        <form method="post">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="save_winverli_port">
                            <input type="hidden" name="id" value="<?= (int) $order['id'] ?>">
                            <input type="hidden" name="port" value="<?= (int) $order['hub_port'] ?>">
                            <input type="hidden" name="confirmation" value="<?= $confirmed ? 'pending' : 'confirmed' ?>">
                            <button type="submit" class="secondary"><?= $confirmed ? 'Cofnij potwierdzenie' : 'Potwierdź ręcznie' ?></button>
                        </form>
                    <?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php if ($hostingPages > 1): ?><nav class="pager">
            <?php if ($hostingPage > 1): ?><a href="?tab=hosting&amp;section=winverlihub&amp;hosting_view=hubs&amp;hosting_filter=<?= e($hostingFilter) ?>&amp;hosting_page=<?= $hostingPage - 1 ?>">← Nowsze</a><?php endif; ?>
            <span>Strona <?= $hostingPage ?> z <?= $hostingPages ?></span>
            <?php if ($hostingPage < $hostingPages): ?><a href="?tab=hosting&amp;section=winverlihub&amp;hosting_view=hubs&amp;hosting_filter=<?= e($hostingFilter) ?>&amp;hosting_page=<?= $hostingPage + 1 ?>">Starsze →</a><?php endif; ?>
        </nav><?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</section>
