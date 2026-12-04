<?php
declare(strict_types=1);
require __DIR__ . '/common.php';
require __DIR__ . '/winverli_admin_lib.php';
start_app_session();
$member = current_member();
if ($member === null) redirect('login.php');
header('Cache-Control: no-store');
if ($member['status'] !== 'approved') {
    http_response_code(403);
    page_start('WinVerliAdmin');
    echo '<main><section class="panel"><h1>WinVerliAdmin</h1><p>Konto musi być zatwierdzone.</p></section></main>';
    page_end();
    exit;
}
$id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT);
$tab = is_string($_GET['tab'] ?? null) ? $_GET['tab'] : 'overview';
if (!in_array($tab, ['overview', 'configuration', 'settings', 'history'], true)) $tab = 'overview';
$groups = ['identity' => 'Hub, boty i komunikaty', 'limits' => 'Limity użytkowników i share',
    'permissions' => 'Klasy i uprawnienia', 'protection' => 'Ochrona i antyflood',
    'communication' => 'Czat, wyszukiwanie i nicki', 'clients' => 'Klienty i tagi',
    'zones' => 'Strefy IP i kraje', 'advanced' => 'Zaawansowane', 'hosting' => 'Sieć i TLS (hosting)'];
$group = is_string($_GET['group'] ?? null) ? $_GET['group'] : 'identity';
if (!isset($groups[$group])) $group = 'identity';
$error = '';
$hub = null;
$hubs = [];
$jobs = [];
$state = null;
$stateRow = false;
$enabled = (app_config()['winverli_admin']['enabled'] ?? false) === true;
$labels = ['refresh' => 'Odczyt stanu', 'start' => 'Uruchomienie', 'stop' => 'Zatrzymanie',
    'restart' => 'Restart', 'configure' => 'Zmiana konfiguracji', 'settings' => 'Zmiana ustawień rozszerzonych'];
$statuses = ['queued' => 'Oczekuje (maks. 10 minut)', 'claimed' => 'W realizacji lub wynik nieznany — nie ponawiaj',
    'succeeded' => 'Worker potwierdził wykonanie', 'failed' => 'Błąd — wymagana weryfikacja administratora',
    'expired' => 'Wygasło bez pobrania', 'reconciled' => 'Administrator sprawdził i rozliczył operację — odczytaj nowy stan'];
try {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id,name,hub_host,hub_port,status FROM winverli_orders WHERE user_id=? ORDER BY id DESC');
    $stmt->execute([(int) $member['id']]);
    $hubs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($id === false && !isset($_GET['id']) && $hubs !== []) $id = (int) $hubs[0]['id'];
    if ($id !== false && $id > 0) $hub = wva_owned_hub($pdo, (int) $member['id'], $id);
    elseif (isset($_GET['id'])) throw new DomainException('hub_unavailable');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        require_csrf();
        if (!$enabled) throw new DomainException('management_disabled');
        if ($hub === null || (string) ($_POST['order_id'] ?? '') !== (string) $hub['id']
            || ($_POST['confirm'] ?? null) !== '1') throw new InvalidArgumentException('confirmation_required');
        $action = $_POST['action'] ?? null;
        $requestId = $_POST['request_id'] ?? null;
        if (!is_string($action) || !is_string($requestId)) throw new InvalidArgumentException('invalid_command');
        $input = [];
        if ($action === 'configure') {
            $input = ['configuration' => $_POST['configuration'] ?? null, 'revision' => $_POST['revision'] ?? null];
        } elseif ($action === 'settings') {
            $input = ['settings' => $_POST['settings'] ?? null, 'revision' => $_POST['revision'] ?? null,
                'schema' => $_POST['schema'] ?? null];
        }
        $jobId = wva_enqueue($pdo, (int) $member['id'], (int) $hub['id'], $requestId, $action, $input);
        redirect('winverli_admin.php?id=' . (int) $hub['id'] . '&tab=history&accepted=' . $jobId);
    }
    if ($hub !== null) {
        $stmt = $pdo->prepare('SELECT snapshot,reported_at,
            (reported_at>UTC_TIMESTAMP()-INTERVAL 10 MINUTE) AS fresh FROM winverli_admin_state WHERE order_id=?');
        $stmt->execute([$hub['id']]);
        $stateRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($stateRow)) $state = wva_snapshot(json_decode($stateRow['snapshot'], true, 16, JSON_THROW_ON_ERROR));
        $stmt = $pdo->prepare("SELECT id,action,IF(status='queued' AND created_at<UTC_TIMESTAMP()-INTERVAL 10 MINUTE,
            'expired',status) AS status,created_at,claimed_at,completed_at FROM winverli_admin_jobs
            WHERE order_id=? ORDER BY id DESC LIMIT 50");
        $stmt->execute([$hub['id']]);
        $jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (DomainException $e) {
    $error = match ($e->getMessage()) {
        'hub_unavailable' => 'Nie znaleziono Twojego huba.',
        'installation_unresolved' => 'Instalacja huba nie została rozliczona — skontaktuj się z administratorem.',
        'hub_busy' => 'Hub ma już oczekującą lub nierozstrzygniętą operację. Sprawdź historię.',
        'refresh_stopped_hub' => 'Zatrzymaj hub i odczytaj aktualny stan przed edycją konfiguracji.',
        'management_disabled' => 'WinVerliAdmin nie został jeszcze włączony przez administratora.',
        'settings_worker_required' => 'Odczytaj stan z nowego workera obsługującego rozszerzone ustawienia.',
        'settings_unchanged' => 'Nie zmieniono żadnej wartości. Polecenie nie zostało dodane.',
        default => 'Konflikt żądania. Sprawdź historię przed ponowieniem.',
    };
    if ($e->getMessage() === 'hub_unavailable') http_response_code(404);
} catch (InvalidArgumentException $e) {
    $error = 'Sprawdź wartości i potwierdzenie operacji. Liczby muszą mieścić się w typie pola, tekst w CP1250; limit użytkowników wynosi 1–6000. Ustawień hostingu nie można zmieniać.';
} catch (Throwable $e) {
    error_log('WinVerliAdmin owner panel read or operation failed.');
    $error = 'WinVerliAdmin jest niedostępny: sprawdź migrację bazy i konfigurację. Nie ponawiaj operacji bez sprawdzenia historii.';
}
$ready = $enabled && $hub !== null && $hub['status'] === 'awaiting_access' && $error === '';
$requestId = bin2hex(random_bytes(32));
page_start('WinVerliAdmin');
?>
<main><section class="panel"><h1>WinVerliAdmin</h1>
<p><a href="winverli_orders.php?view=mine">Moje huby WinVerliHub</a> · Zarządzanie własnymi instancjami</p>
<?php if ($error !== ''): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
<?php if (!$enabled): ?><p>Panel zarządzania nie został jeszcze włączony. Polecenia nie są wysyłane.</p><?php endif; ?>
<?php if ($hubs !== []): ?>
<form method="get"><label class="field">Wybierz swój hub
<select name="id"><?php foreach ($hubs as $item): ?>
<option value="<?= (int) $item['id'] ?>"<?= (int) $item['id'] === $id ? ' selected' : '' ?>>#<?= (int) $item['id'] ?> <?= e($item['name']) ?> — <?= e((string) $item['hub_host']) ?>:<?= (int) $item['hub_port'] ?></option>
<?php endforeach; ?></select></label><button type="submit">Przejdź do huba (niezapisane zmiany zostaną pominięte)</button></form>
<?php else: ?><p>Nie masz jeszcze zamówionych hubów.</p><?php endif; ?>
<?php if ($hub !== null): ?>
<h2>Zarządzasz: <?= e($hub['name']) ?> · <?= e((string) $hub['hub_host']) ?>:<?= (int) $hub['hub_port'] ?> · ID #<?= (int) $hub['id'] ?></h2>
<?php if (is_string($_GET['accepted'] ?? null) && ctype_digit($_GET['accepted'])
    && in_array((int) $_GET['accepted'], array_map(static fn(array $job): int => (int) $job['id'], $jobs), true)): ?>
<p role="status">Polecenie #<?= (int) $_GET['accepted'] ?> jest w historii poniżej. Samo przyjęcie do kolejki nie oznacza wykonania.</p>
<?php endif; ?>
<nav aria-label="WinVerliAdmin"><?php foreach (['overview' => 'Podsumowanie', 'configuration' => 'Dane podstawowe', 'settings' => 'Pełna konfiguracja', 'history' => 'Historia operacji'] as $key => $title): ?>
<a href="winverli_admin.php?id=<?= (int) $hub['id'] ?>&amp;tab=<?= e($key) ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= e($title) ?></a> ·
<?php endforeach; ?></nav>
<p>Stan instalacji: <?= e($hub['status']) ?>. Nie jest to stan procesu ani test dostępności z Internetu.</p>
<?php if ($state === null): ?><p>Stan procesu nieznany — zleć odczyt stanu.</p>
<?php else: ?><p>Nazwa w ostatnim raporcie: <strong><?= e($state['configuration']['hub_name']) ?></strong>.
Ostatni potwierdzony stan: <strong><?= $state['running'] ? 'Uruchomiony' : 'Zatrzymany' ?></strong>,
raport <?= e($stateRow['reported_at']) ?> UTC<?= (int) $stateRow['fresh'] === 1 ? '' : ' — raport nieaktualny' ?>.
Nie jest to monitoring na żywo; odświeżenie strony nie zleca nowego odczytu.</p><?php endif; ?>
<?php if ($tab === 'overview'): ?>
<p>Polecenia wykonuje otwarty panel Windows z włączonym WinVerliAdmin. Wynik może pojawić się z opóźnieniem.
Nie ponawiaj operacji o nieznanym wyniku. Dodatki i upload plików nie należą do tej wersji.</p>
<?php foreach (['refresh', 'start', 'stop', 'restart'] as $action): ?>
<form method="post" action="winverli_admin.php?id=<?= (int) $hub['id'] ?>&amp;tab=overview">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= (int) $hub['id'] ?>">
<input type="hidden" name="request_id" value="<?= e(bin2hex(random_bytes(32))) ?>">
<input type="hidden" name="action" value="<?= e($action) ?>">
<label><input type="checkbox" name="confirm" value="1" required<?= $ready ? '' : ' disabled' ?>> Potwierdzam: <?= e($labels[$action]) ?> — <?= e($hub['name']) ?> #<?= (int) $hub['id'] ?></label>
<button type="submit"<?= $ready ? '' : ' disabled' ?>><?= e($labels[$action]) ?></button></form>
<?php endforeach; ?>
<?php elseif ($tab === 'configuration'): ?>
<p>Zmiany wymagają zatrzymanego huba i świeżego odczytu konfiguracji. Zapis nie uruchamia go automatycznie.
Porty, dane bazy, ścieżki, hasła i wykonywanie kodu pozostają poza tym panelem.</p>
<?php $editable = $ready && $state !== null && !$state['running'] && (int) $stateRow['fresh'] === 1; ?>
<?php if (!$editable): ?><p>Najpierw zatrzymaj hub i zleć odczyt stanu w Podsumowaniu.</p><?php endif; ?>
<form class="grid" method="post" action="winverli_admin.php?id=<?= (int) $hub['id'] ?>&amp;tab=configuration">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= (int) $hub['id'] ?>">
<input type="hidden" name="request_id" value="<?= e($requestId) ?>">
<input type="hidden" name="action" value="configure">
<input type="hidden" name="revision" value="<?= e($state['revision'] ?? '') ?>">
<?php foreach (['hub_name' => 'Nazwa huba', 'hub_desc' => 'Opis', 'hub_topic' => 'Temat', 'hub_owner' => 'Właściciel', 'hub_category' => 'Kategoria', 'hub_security' => 'Bot', 'opchat_name' => 'OpChat'] as $key => $title): ?>
<label class="field"><?= e($title) ?><input name="configuration[<?= e($key) ?>]" value="<?= e($state['configuration'][$key] ?? '') ?>"<?= $editable ? '' : ' disabled' ?>></label>
<?php endforeach; ?>
<label class="field full"><span><input type="checkbox" name="confirm" value="1" required<?= $editable ? '' : ' disabled' ?>> Potwierdzam zapis konfiguracji huba #<?= (int) $hub['id'] ?></span></label>
<button type="submit"<?= $editable ? '' : ' disabled' ?>>Zleć zapis</button></form>
<?php elseif ($tab === 'settings'): ?>
<h3>Konfiguracja silnika</h3>
<p>Katalog obejmuje <?= count(wva_settings_catalog()) ?> ustawień. Wyświetlane są wartości faktycznie odczytane z tego huba, bez zgadywania domyślnych.
Zapis wymaga zatrzymanego huba i raportu młodszego niż 10 minut. Zmiany zaczną obowiązywać po uruchomieniu.
Ustawienia wspólnego hostingu są tylko do odczytu. Nie jest to jeszcze panel kont, banów ani skryptów Lua.</p>
<nav aria-label="Kategorie konfiguracji"><?php foreach ($groups as $key => $title): ?>
<a href="winverli_admin.php?id=<?= (int) $hub['id'] ?>&amp;tab=settings&amp;group=<?= e($key) ?>"<?= $group === $key ? ' aria-current="page"' : '' ?>><?= e($title) ?></a> ·
<?php endforeach; ?></nav>
<?php if (!isset($state['settings'])): ?>
<p>Ten raport pochodzi ze starszego workera. Zaktualizuj program Windows i zleć odczyt stanu. Dotychczasowe zarządzanie pozostaje dostępne.</p>
<?php else:
    $editable = $ready && !$state['running'] && (int) $stateRow['fresh'] === 1;
    $submitted = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? null) === 'settings'
        && is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
    $fields = array_filter(wva_settings_catalog(), static fn(array $field): bool => $field['group'] === $group);
?>
<?php if (!$editable): ?><p>Najpierw zatrzymaj hub i zleć aktualny odczyt stanu.</p><?php endif; ?>
<h4><?= e($groups[$group]) ?></h4>
<form class="grid" method="post" action="winverli_admin.php?id=<?= (int) $hub['id'] ?>&amp;tab=settings&amp;group=<?= e($group) ?>">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
<input type="hidden" name="order_id" value="<?= (int) $hub['id'] ?>">
<input type="hidden" name="request_id" value="<?= e($requestId) ?>">
<input type="hidden" name="action" value="settings">
<input type="hidden" name="revision" value="<?= e($state['settings_revision']) ?>">
<input type="hidden" name="schema" value="<?= e($state['settings_schema']) ?>">
<?php $hasEditable = false; foreach ($fields as $name => $field):
    $present = array_key_exists($name, $state['settings']);
    $canEdit = $editable && $field['editable'] && $present;
    $hasEditable = $hasEditable || $canEdit;
    $value = $canEdit && is_string($submitted[$name] ?? null) ? $submitted[$name] : ($state['settings'][$name] ?? '');
?>
<label class="field"><?= e($name) ?> <small>(<?= e($field['type']) ?><?= $field['editable'] ? '' : ', zarządza hosting' ?><?= $present ? '' : ', brak w raporcie' ?>)</small>
<?php if ($field['type'] === 'bool'): ?>
<select name="settings[<?= e($name) ?>]"<?= $canEdit ? '' : ' disabled' ?>>
<option value="0"<?= $value === '0' ? ' selected' : '' ?>>0 — wyłączone</option>
<option value="1"<?= $value === '1' ? ' selected' : '' ?>>1 — włączone</option>
</select>
<?php elseif ($field['type'] === 'text'): ?>
<textarea name="settings[<?= e($name) ?>]" rows="2"<?= $canEdit ? '' : ' disabled' ?>><?= e($value) ?></textarea>
<?php else: ?>
<input name="settings[<?= e($name) ?>]" value="<?= e($value) ?>" inputmode="decimal"<?= $canEdit ? '' : ' disabled' ?>>
<?php endif; ?></label>
<?php endforeach; ?>
<label class="field full"><span><input type="checkbox" name="confirm" value="1" required<?= $hasEditable ? '' : ' disabled' ?>> Potwierdzam zapis tej kategorii dla huba #<?= (int) $hub['id'] ?>. Pozostałe kategorie nie zostaną nadpisane.</span></label>
<button type="submit"<?= $hasEditable ? '' : ' disabled' ?>>Zleć zapis kategorii</button>
</form>
<?php endif; ?>
<?php else: ?>
<p>Ostatnie 50 operacji. „W realizacji” po przerwaniu workera może oznaczać nieznany wynik.
Błąd lub nieznany wynik blokuje dalsze polecenia tego huba do ręcznej weryfikacji; nie blokuje innych hubów.</p>
<ul><?php foreach ($jobs as $job): ?><li>#<?= (int) $job['id'] ?> <?= e($labels[$job['action']] ?? $job['action']) ?> —
<?= e($statuses[$job['status']] ?? 'Nieznany status') ?>; zlecono <?= e($job['created_at']) ?> UTC<?php if ($job['completed_at'] !== null): ?>,
zakończono <?= e($job['completed_at']) ?> UTC<?php endif; ?></li><?php endforeach; ?></ul>
<?php if ($jobs === []): ?><p>Brak operacji.</p><?php endif; ?>
<?php endif; endif; ?>
</section></main>
<?php page_end(); ?>
