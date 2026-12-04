<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
require __DIR__ . '/winverli_hosting_lib.php';
start_app_session();
$member = current_member();
if ($member === null) {
    redirect('login.php');
}
header('Cache-Control: no-store');
csrf_token();
$notice = is_string($_SESSION['winverli_recovery_notice'] ?? null) ? $_SESSION['winverli_recovery_notice'] : '';
unset($_SESSION['winverli_recovery_notice']);
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_csrf();
    $message = is_string($_POST['message'] ?? null) ? $_POST['message'] : '';
    unset($_POST['message']);
    try {
        if (!wvo_https($_SERVER)) {
            throw new DomainException('Wysłanie zgłoszenia wymaga HTTPS.');
        }
        if ($member['status'] !== 'approved') {
            throw new DomainException('Konto musi być zatwierdzone przez administratora.');
        }
        $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
        if ($orderId === false || $orderId === null) {
            throw new InvalidArgumentException('Wybierz hub.');
        }
        $requestId = wvh_create_recovery_request(db(), (int) $member['id'], $orderId, $message);
        $_SESSION['winverli_recovery_notice'] = 'Zgłoszenie #' . $requestId . ' przekazano administratorowi.';
        redirect('winverli_recovery.php');
    } catch (DomainException|InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('WinVerliHub recovery request creation failed');
        $error = 'Nie można wysłać zgłoszenia. Skontaktuj się z administratorem.';
    } finally {
        unset($message);
    }
}
$orders = [];
$requests = [];
$available = true;
try {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id,name FROM winverli_orders WHERE user_id=? ORDER BY id DESC');
    $stmt->execute([(int) $member['id']]);
    $orders = $stmt->fetchAll();
    $stmt = $pdo->prepare('SELECT r.id,r.order_id,r.status,r.created_at,o.name
        FROM winverli_recovery_requests r JOIN winverli_orders o ON o.id=r.order_id
        WHERE r.user_id=? ORDER BY r.id DESC LIMIT 100');
    $stmt->execute([(int) $member['id']]);
    $requests = $stmt->fetchAll();
} catch (Throwable $exception) {
    error_log('WinVerliHub recovery requests unavailable');
    $available = false;
}
page_start('Odzyskaj hub WinVerliHub');
?>
<main><section class="panel"><h1>Odzyskaj hub WinVerliHub</h1>
    <p>Wyślij administratorowi prośbę o pomoc z zamówionym hubem. Zgłoszenie nie przywraca huba automatycznie.</p>
    <p><strong>Nie podawaj hasła master, tokenów ani innych danych logowania.</strong></p>
    <?php if ($notice !== ''): ?><p class="success"><?= e($notice) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if (!$available): ?><p class="error">Zgłoszenia są niedostępne. Skontaktuj się z administratorem.</p>
    <?php elseif ($member['status'] !== 'approved'): ?><p>Konto musi być zatwierdzone przez administratora.</p>
    <?php elseif ($orders === []): ?><p>Nie masz zamówionych hubów.</p>
    <?php else: ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <label class="field">Hub
                <select name="order_id" required>
                    <?php foreach ($orders as $order): ?><option value="<?= (int) $order['id'] ?>">#<?= (int) $order['id'] ?> <?= e($order['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="field">Opisz problem bez podawania haseł
                <textarea name="message" maxlength="1000" required></textarea>
            </label>
            <button type="submit">Wyślij zgłoszenie</button>
        </form>
    <?php endif; ?>
    <?php if ($available && $requests !== []): ?><h2>Twoje zgłoszenia</h2><ul>
        <?php foreach ($requests as $request): ?><li>#<?= (int) $request['id'] ?> — <?= e($request['name']) ?>:
            <?= $request['status'] === 'open' ? 'Oczekuje na administratora' : 'Zamknięte przez administratora' ?>
            (<?= e($request['created_at']) ?> UTC)</li><?php endforeach; ?>
    </ul><?php endif; ?>
    <p><a href="winverli_orders.php?view=mine">Moje huby WinVerliHub</a></p>
</section></main>
<?php page_end(); ?>
