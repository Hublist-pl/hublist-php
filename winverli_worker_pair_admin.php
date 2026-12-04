<?php
declare(strict_types=1);
require __DIR__ . '/common.php';
require __DIR__ . '/winverli_worker_pairing_lib.php';
require __DIR__ . '/winverli_orders_lib.php';
require __DIR__ . '/winverli_hosting_lib.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if (!wvo_https($_SERVER)) {
    http_response_code(403);
    exit('Parowanie wymaga HTTPS.');
}
start_app_session();
require_admin();
// Ensure a session token exists before checking POST; an empty token is never valid.
csrf_token();
$message = '';
$error = '';
$available = true;
$requests = [];
$keys = [];
try {
    $pdo = db();
    $config = wvp_config(wvh_config($pdo, app_config()));
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        require_csrf();
        $adminId = filter_var($_SESSION['admin_id'] ?? null, FILTER_VALIDATE_INT);
        if ($adminId !== false && $adminId !== null && $adminId > 0) {
            $principal = 'admin:' . $adminId;
        } else {
            $member = current_member();
            if ($member === null || $member['status'] !== 'approved' || $member['role'] !== 'admin') {
                http_response_code(403);
                exit('Brak uprawnień.');
            }
            $principal = 'member:' . (int) $member['id'];
        }
        if ($config === null) {
            throw new DomainException('not_configured');
        }
        if (!wvp_rate_limit($pdo, $config['bearer_secret'], [['admin', $principal, 600, 30]])) {
            http_response_code(429);
            throw new DomainException('rate_limited');
        }
        if (post_string($_POST, 'action') !== 'approve' || post_string($_POST, 'compared') !== '1') {
            throw new InvalidArgumentException('invalid_confirmation');
        }
        $result = wvp_approve($pdo, post_string($_POST, 'request_id'),
            post_string($_POST, 'worker_id'), post_string($_POST, 'fingerprint'), $principal);
        $message = 'Zatwierdzono klucz workera, wersja ' . (int) $result['key_version'] . '. Ustawienia zamówień nie zostały zmienione.';
    }
    $requests = $pdo->query("SELECT id,worker_id,fingerprint,expires_at FROM winverli_worker_pair_requests
        WHERE status='proved' AND expires_at>UTC_TIMESTAMP() ORDER BY created_at DESC LIMIT 50")->fetchAll();
    $keys = $pdo->query('SELECT worker_id,key_version,fingerprint,status,approved_at
        FROM winverli_worker_keys ORDER BY approved_at DESC,worker_id,key_version DESC LIMIT 100')->fetchAll();
} catch (InvalidArgumentException $e) {
    $error = 'Podaj poprawny identyfikator i odcisk oraz potwierdź ich porównanie.';
} catch (DomainException $e) {
    $error = 'Nie zatwierdzono: żądanie wygasło, zostało już użyte, dane nie pasują lub usługa jest niedostępna.';
} catch (Throwable $e) {
    error_log('WinVerliHub worker pairing admin unavailable');
    $error = 'Parowanie niedostępne: brak konfiguracji, schematu lub połączenia z bazą.';
    $available = false;
}
page_start('Parowanie workera WinVerliHub');
?>
<main><section class="panel"><h1>Parowanie workera WinVerliHub</h1>
    <p>Porównaj identyfikator instancji i pełny odcisk klucza z danymi pokazanymi bezpośrednio na zaufanym serwerze Windows. Nie zatwierdzaj wartości przekazanych tylko przez witrynę. Zatwierdzenie nie włącza zamawiania.</p>
    <?php if ($message !== ''): ?><p class="success"><?= e($message) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($available && $config === null): ?><p>Brak konfiguracji parowania — zatwierdzenie niedostępne.</p><?php endif; ?>
    <h2>Żądania z potwierdzonym dowodem posiadania</h2>
    <?php if ($requests === []): ?><p>Brak żądań gotowych do zatwierdzenia.</p><?php endif; ?>
    <?php foreach ($requests as $request): ?>
        <section class="panel"><p>Identyfikator workera: <code><?= e($request['worker_id']) ?></code><br>
            Odcisk SHA-256: <code><?= e($request['fingerprint']) ?></code><br>
            Wygasa (UTC): <?= e($request['expires_at']) ?></p>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="approve">
                <input type="hidden" name="request_id" value="<?= e($request['id']) ?>">
                <label class="field">Przepisz identyfikator z serwera Windows<input name="worker_id" minlength="32" maxlength="32" required autocomplete="off"></label>
                <label class="field">Przepisz pełny odcisk z serwera Windows<input name="fingerprint" minlength="64" maxlength="64" required autocomplete="off"></label>
                <label><input type="checkbox" name="compared" value="1" required> Porównałem obie wartości niezależnie z właściwym serwerem.</label>
                <button type="submit"<?= $config === null ? ' disabled' : '' ?>>Zatwierdź klucz</button>
            </form>
        </section>
    <?php endforeach; ?>
    <h2>Klucze</h2><ul><?php foreach ($keys as $key): ?>
        <li><code><?= e($key['worker_id']) ?></code> · wersja <?= (int) $key['key_version'] ?> · <?= e($key['status']) ?> · <code><?= e($key['fingerprint']) ?></code></li>
    <?php endforeach; ?></ul><p><a href="admin.php?tab=hosting&amp;section=winverlihub">Powrót do hostingu</a></p>
</section></main>
<?php page_end(); ?>
