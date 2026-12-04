<?php
declare(strict_types=1);
require __DIR__ . '/common.php';
require __DIR__ . '/winverli_orders_lib.php';
start_app_session();
require_admin();
header('Cache-Control: no-store');
$notice = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_csrf();
    if (!wvo_https($_SERVER)) {
        $error = 'Zmiana limitu wymaga bezpośredniego HTTPS.';
    } else {
        $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $limit = filter_var($_POST['limit'] ?? null, FILTER_VALIDATE_INT);
        try {
            if ($userId === false || $userId === null || $limit === false || $limit === null) {
                throw new InvalidArgumentException();
            }
            wvo_set_limit(db(), $userId, $limit);
            $notice = 'Limit zapisano. Zmniejszenie limitu nie usuwa istniejących zamówień.';
        } catch (InvalidArgumentException $e) {
            $error = 'Podaj poprawne ID konta i limit od 0 do 100.';
        } catch (DomainException $e) {
            $error = 'Nie znaleziono konta.';
        } catch (Throwable $e) {
            error_log('WinVerliHub orders limit update database error');
            $error = 'Nie można zapisać limitu: brak schematu lub połączenia z bazą.';
        }
    }
}
$users = [];
try {
    $users = db()->query('SELECT u.id,u.username,u.status,COALESCE(l.hub_limit,1) AS hub_limit,
        (SELECT COUNT(*) FROM winverli_orders o WHERE o.user_id=u.id) AS used
        FROM users u LEFT JOIN winverli_order_limits l ON l.user_id=u.id ORDER BY u.id DESC LIMIT 200')->fetchAll();
} catch (Throwable $e) {
    error_log('WinVerliHub orders admin database read error');
    $error = 'Lista niedostępna: brak schematu lub połączenia z bazą.';
}
page_start('Limity WinVerliHub');
?>
<main><section class="panel"><h1>Limity WinVerliHub</h1>
    <p>Domyślny limit to 1. Wszystkie zamówienia zajmują limit; zmiana limitu nie usuwa hubów.</p>
    <?php if ($notice !== ''): ?><p class="success"><?= e($notice) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <label class="field">ID konta<input type="number" name="user_id" min="1" required></label>
        <label class="field">Limit<input type="number" name="limit" min="0" max="100" required></label>
        <button type="submit">Zapisz limit</button>
    </form>
    <h2>Ostatnie 200 kont</h2><ul>
    <?php foreach ($users as $user): ?><li>#<?= (int) $user['id'] ?> <?= e($user['username']) ?> — <?= e($user['status']) ?>; <?= (int) $user['used'] ?>/<?= (int) $user['hub_limit'] ?></li><?php endforeach; ?>
    </ul><p><a href="admin.php?tab=hosting&amp;section=winverlihub">Powrót do hostingu</a></p>
</section></main>
<?php page_end(); ?>
