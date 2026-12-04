<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();
$member = require_approved_member();
$pdo = db();
$error = '';
$notice = is_string($_SESSION['member_flash'] ?? null) ? $_SESSION['member_flash'] : '';
unset($_SESSION['member_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_csrf();
    if (post_string($_POST, 'action') === 'claim_hub') {
        $token = strtolower(trim(post_string($_POST, 'owner_token')));
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            $error = 'Wpisz poprawny, 64-znakowy kod właściciela.';
        } else {
            $stmt = $pdo->prepare("SELECT id FROM hubs WHERE owner_token_hash=? AND owner_user_id IS NULL
                AND status IN ('pending','approved') LIMIT 1");
            $stmt->execute([hash('sha256', $token)]);
            $hubId = $stmt->fetchColumn();
            if (!$hubId) {
                $error = 'Nie znaleziono wolnego huba dla tego kodu. Mógł już zostać przypisany do konta.';
            } else {
                $claim = $pdo->prepare("UPDATE hubs SET owner_user_id=? WHERE id=? AND owner_user_id IS NULL");
                $claim->execute([(int) $member['id'], (int) $hubId]);
                if ($claim->rowCount() !== 1) {
                    $error = 'Nie udało się przypisać huba. Odśwież stronę i spróbuj ponownie.';
                } else {
                    $_SESSION['owner_hub_tokens'][(int) $hubId] = $token;
                    $_SESSION['member_flash'] = 'Hub został przypisany do Twojego konta.';
                    redirect('my_hubs.php');
                }
            }
        }
    }
}

$hubStmt = $pdo->prepare('SELECT id,name,status,protocol,host,port,pinger_status,created_at
    FROM hubs WHERE owner_user_id=? ORDER BY created_at DESC,id DESC');
$hubStmt->execute([(int) $member['id']]);
$ownedHubs = $hubStmt->fetchAll();

page_start('Moje huby');
?>
<main>
    <section class="hero home-hero">
        <span class="hero-kicker">Konto użytkownika</span>
        <h1>Moje huby</h1>
        <p>Huby zgłoszone z tego konta oraz huby przypisane prywatnym kodem właściciela.</p>
    </section>
    <?php if ($notice !== ''): ?><p class="success"><?= e($notice) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <section class="panel">
        <?php if ($ownedHubs === []): ?>
            <p class="empty">Nie masz jeszcze przypisanych hubów.</p>
        <?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Hub</th><th>Adres</th><th>Status listy</th><th>Ping</th><th>Akcje</th></tr></thead>
                <tbody>
                    <?php foreach ($ownedHubs as $hub): ?><tr>
                        <td><?= e($hub['name']) ?></td>
                        <td class="address"><?= e($hub['host']) ?>:<?= (int) $hub['port'] ?> · <?= e($hub['protocol']) ?></td>
                        <td><?= e(match ($hub['status']) {
                            'pending' => 'Oczekuje na weryfikację',
                            'approved' => 'Zatwierdzony',
                            'rejected' => 'Odrzucony',
                            default => 'Nieznany status',
                        }) ?></td>
                        <td><?= e(match ($hub['pinger_status']) {
                            'online' => 'Działa',
                            'offline' => 'Nie działa',
                            default => ping_status_text($hub['pinger_status']),
                        }) ?></td>
                        <td>
                            <?php if ($hub['status'] === 'approved'): ?><a href="hub.php?id=<?= (int) $hub['id'] ?>">Szczegóły</a> · <?php endif; ?>
                            <?php if ($hub['status'] !== 'rejected'): ?><a href="hub_owner.php?id=<?= (int) $hub['id'] ?>">Panel pingowania</a><?php else: ?>Zgłoszenie odrzucone<?php endif; ?>
                        </td>
                    </tr><?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        <form method="post" class="grid" id="recover-hub" style="margin-top:16px">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="claim_hub">
            <label class="field full">Przypisz istniejący hub kodem właściciela
                <input name="owner_token" pattern="[a-fA-F0-9]{64}" minlength="64" maxlength="64" autocomplete="off" required>
            </label>
            <div class="field full"><button type="submit">Przypisz hub do konta</button></div>
        </form>
        <p><a class="button secondary" href="add_hub.php">Zgłoś nowy hub</a></p>
    </section>
</main>
<?php page_end(); ?>
