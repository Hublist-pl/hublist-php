<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();
$pdo = db();
header('Cache-Control: no-store, max-age=0');

$requestId = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? post_string($_POST, 'request_id')
    : (is_string($_GET['request_id'] ?? null) ? $_GET['request_id'] : '');
$approvalCode = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? post_string($_POST, 'code')
    : '';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $requestId !== ''
    && is_array($_SESSION['hub_account_pairing_return'] ?? null)) {
    $pairingReturn = $_SESSION['hub_account_pairing_return'];
    if (($pairingReturn['request_id'] ?? null) === $requestId
        && is_string($pairingReturn['code'] ?? null)) {
        $approvalCode = $pairingReturn['code'];
        unset($_SESSION['hub_account_pairing_return']);
    }
}

if (!preg_match('/^[a-f0-9]{32}$/', $requestId)) {
    http_response_code(404);
    exit('Żądanie parowania jest nieprawidłowe lub wygasło.');
}

if ($approvalCode === '' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    security_headers();
    ?>
    <!doctype html>
    <html lang="pl">
    <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="referrer" content="no-referrer"><title>Parowanie panelu Direct Connect</title></head>
    <body>
        <p>Trwa bezpieczne otwieranie prośby o parowanie…</p>
        <p id="pairing-error" hidden>Nie udało się odczytać kodu parowania. Wróć do panelu i rozpocznij parowanie ponownie.</p>
        <form id="pairing-form" method="post" action="hub_account_pairing.php">
            <input type="hidden" name="request_id" value="<?= e($requestId) ?>">
            <input id="pairing-code" type="hidden" name="code" value="">
        </form>
        <script>
            var match = location.hash.match(/(?:^#|&)code=([a-f0-9]{64})(?:&|$)/);
            if (match) {
                document.getElementById('pairing-code').value = match[1];
                history.replaceState(null, '', location.pathname + location.search);
                document.getElementById('pairing-form').submit();
            } else {
                document.getElementById('pairing-error').hidden = false;
            }
        </script>
    </body>
    </html>
    <?php
    exit;
}

if (!preg_match('/^[a-f0-9]{64}$/', $approvalCode)) {
    http_response_code(404);
    exit('Żądanie parowania jest nieprawidłowe lub wygasło.');
}

$pairingStmt = $pdo->prepare('SELECT id,status,expires_at,approval_code_hash
    FROM hub_account_sync_pairings WHERE id=? LIMIT 1');
$pairingStmt->execute([$requestId]);
$pairing = $pairingStmt->fetch();
if (!is_array($pairing)
    || !hash_equals((string) $pairing['approval_code_hash'], hash('sha256', $approvalCode))) {
    http_response_code(404);
    exit('Żądanie parowania jest nieprawidłowe lub wygasło.');
}

if (!admin_logged_in()) {
    $_SESSION['hub_account_pairing_return'] = [
        'request_id' => $requestId,
        'code' => $approvalCode,
    ];
    redirect('admin.php');
}
require_admin();

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_string($_POST, 'decision') !== '') {
    require_csrf();
    $decision = post_string($_POST, 'decision');
    if (!in_array($decision, ['approve', 'reject'], true)) {
        $error = 'Nieznana decyzja parowania.';
    } elseif ((string) $pairing['status'] !== 'pending'
        || strtotime((string) $pairing['expires_at'] . ' UTC') <= time()) {
        $error = 'To żądanie parowania wygasło albo zostało już rozpatrzone.';
    } else {
        try {
            $pdo->beginTransaction();
            if ($decision === 'approve') {
                $pdo->exec("UPDATE hub_account_sync_pairings SET status='revoked'
                    WHERE status='approved'");
            }
            $update = $pdo->prepare('UPDATE hub_account_sync_pairings
                SET status=?,approved_at=? WHERE id=? AND approval_code_hash=?
                AND status=\'pending\' AND expires_at>UTC_TIMESTAMP()');
            $update->execute([
                $decision === 'approve' ? 'approved' : 'rejected',
                $decision === 'approve' ? gmdate('Y-m-d H:i:s') : null,
                $requestId,
                hash('sha256', $approvalCode),
            ]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Żądanie parowania wygasło lub zostało już rozpatrzone.');
            }
            $pdo->commit();
            $pairing['status'] = $decision === 'approve' ? 'approved' : 'rejected';
            $_SESSION['hub_account_pairing_return'] = [
                'request_id' => $requestId,
                'code' => $approvalCode,
            ];
            redirect('hub_account_pairing.php?' . http_build_query([
                'request_id' => $requestId,
            ], '', '&', PHP_QUERY_RFC3986));
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Hub account pairing decision failed: ' . $exception->getMessage());
            $error = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Nie udało się zapisać decyzji parowania.';
        }
    }
}

page_start('Parowanie panelu Direct Connect');
?>
<main>
    <section class="hero home-hero">
        <span class="hero-kicker">Bezpieczne połączenie</span>
        <h1>Parowanie panelu Direct Connect</h1>
    </section>
    <section class="panel" style="max-width:760px;margin-inline:auto">
        <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <?php if ((string) $pairing['status'] === 'approved'): ?>
            <p class="success">Połączenie zostało zatwierdzone. Możesz zamknąć tę kartę.</p>
        <?php elseif ((string) $pairing['status'] === 'rejected' || (string) $pairing['status'] === 'revoked'): ?>
            <p class="error">Żądanie parowania zostało odrzucone lub unieważnione.</p>
        <?php elseif (strtotime((string) $pairing['expires_at'] . ' UTC') <= time()): ?>
            <p class="error">Żądanie parowania wygasło. Rozpocznij je ponownie z panelu Direct Connect.</p>
        <?php else: ?>
            <p>Panel Direct Connect prosi o dostęp do synchronizacji kont Hublist.pl oraz tworzenia kont hubowych dla nowych rejestracji.</p>
            <p class="note">Zatwierdź tylko wtedy, gdy tę prośbę rozpocząłeś(-aś) w swoim panelu. Zatwierdzenie unieważni poprzednie sparowanie panelu.</p>
            <form method="post" action="hub_account_pairing.php">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="request_id" value="<?= e($requestId) ?>">
                <input type="hidden" name="code" value="<?= e($approvalCode) ?>">
                <button type="submit" name="decision" value="approve">Zatwierdź parowanie</button>
                <button type="submit" name="decision" value="reject" class="secondary">Odrzuć</button>
            </form>
        <?php endif; ?>
    </section>
</main>
<?php page_end(); ?>
