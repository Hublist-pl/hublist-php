<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();
$member = current_member();
if ($member === null) {
    redirect('login.php');
}
$pdo = db();
$error = '';
$notice = is_string($_SESSION['member_flash'] ?? null) ? $_SESSION['member_flash'] : '';
unset($_SESSION['member_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = post_string($_POST, 'action');
    if ($action === 'logout') {
        if (is_array($_SESSION['admin_impersonation'] ?? null)
            && stop_admin_impersonation($pdo)) {
            $_SESSION['admin_flash'] = [
                'kind' => 'success',
                'message' => 'Zakończono impersonację i przywrócono konto administratora.',
            ];
            redirect('admin.php?tab=members');
        }
        unset($_SESSION['member_id'], $_SESSION['member_last_activity']);
        session_regenerate_id(true);
        $_SESSION['member_flash'] = 'Wylogowano.';
        redirect('login.php');
    }
    if ($action === 'complete_email' && $member['email'] === null) {
        $email = strtolower(trim(post_string($_POST, 'email')));
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $error = 'Podaj poprawny adres e-mail.';
        } else {
            try {
                $stmt = $pdo->prepare('UPDATE users SET email=? WHERE id=? AND email IS NULL');
                $stmt->execute([$email, (int) $member['id']]);
                if ($stmt->rowCount() !== 1) {
                    $error = 'Nie udało się zapisać e-maila. Odśwież stronę i spróbuj ponownie.';
                } else {
                    $_SESSION['member_flash'] = 'Adres e-mail został zapisany. Konto oczekuje na zatwierdzenie administratora.';
                    redirect('account.php');
                }
            } catch (PDOException $exception) {
                if ((string) $exception->getCode() === '23000') {
                    $error = 'Ten adres e-mail jest już używany.';
                } else {
                    error_log('Hublist member email completion failed: ' . $exception->getMessage());
                    $error = 'Nie udało się zapisać adresu e-mail.';
                }
            }
        }
    } elseif ($member['status'] !== 'approved') {
        $error = 'Ta czynność wymaga zatwierdzonego konta.';
    } elseif ($action === 'save_profile') {
        $newAvatar = null;
        try {
            $name = trim(post_string($_POST, 'display_name'));
            $username = strtolower(trim(post_string($_POST, 'username')));
            $nameLength = utf8_length($name);
            if (!valid_member_username($username)) {
                throw new InvalidArgumentException('Login musi mieć od 3 do 32 znaków i zawierać tylko litery łacińskie, cyfry, kropkę, myślnik lub podkreślenie.');
            }
            if ($nameLength === null || $nameLength < 2 || $nameLength > 60) {
                throw new InvalidArgumentException('Nazwa wyświetlana musi mieć od 2 do 60 znaków.');
            }
            $newAvatar = save_member_avatar_upload('avatar');
            $removeAvatar = post_string($_POST, 'remove_avatar') === '1';
            if ($removeAvatar && $newAvatar !== null) {
                throw new InvalidArgumentException('Wybierz nowy awatar albo zaznacz usunięcie obecnego.');
            }
            $avatar = $removeAvatar ? null : ($newAvatar ?? member_avatar_path($member['avatar_path']));
            $stmt = $pdo->prepare('UPDATE users SET username=?,display_name=?,avatar_path=? WHERE id=? AND status=\'approved\'');
            try {
                $stmt->execute([$username, $name, $avatar, (int) $member['id']]);
            } catch (PDOException $exception) {
                if ((string) $exception->getCode() === '23000') {
                    throw new InvalidArgumentException('Ten login jest już zajęty. Wybierz inny.');
                }
                throw $exception;
            }
            if ($member['avatar_path'] !== $avatar) {
                delete_member_avatar($member['avatar_path']);
            }
            $newAvatar = null;
            $_SESSION['member_flash'] = 'Profil został zapisany.';
            redirect('account.php');
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Hublist member profile update failed: ' . $exception->getMessage());
            $error = 'Nie udało się zapisać profilu.';
        } finally {
            delete_member_avatar($newAvatar);
        }
    } elseif ($action === 'change_password') {
        $currentPassword = post_string($_POST, 'current_password');
        $newPassword = post_string($_POST, 'new_password');
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id=?');
        $stmt->execute([(int) $member['id']]);
        $passwordHash = $stmt->fetchColumn();
        if (!is_string($passwordHash) || !password_verify($currentPassword, $passwordHash)
            || strlen($newPassword) < 12 || strlen($newPassword) > 4096) {
            $error = 'Podaj poprawne obecne hasło i nowe hasło o długości co najmniej 12 znaków.';
        } else {
            $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int) $member['id']]);
            session_regenerate_id(true);
            $_SESSION['member_flash'] = 'Hasło zostało zmienione.';
            redirect('account.php');
        }
    } elseif ($action === 'sync_hub_account') {
        $currentPassword = post_string($_POST, 'current_password');
        if (strlen($currentPassword) < 12 || strlen($currentPassword) > 64
            || strpbrk($currentPassword, "|\r\n") !== false
            || strpos($currentPassword, "\0") !== false) {
            $error = 'Hasło używane na hubie musi mieć od 12 do 64 bajtów i nie może zawierać znaków | ani znaków końca linii.';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT username,password_hash,status FROM users
                    WHERE id=? FOR UPDATE");
                $stmt->execute([(int) $member['id']]);
                $account = $stmt->fetch();
                if (!is_array($account) || (string) $account['status'] !== 'approved'
                    || !password_verify($currentPassword, (string) $account['password_hash'])) {
                    $pdo->rollBack();
                    $error = 'Podane obecne hasło jest nieprawidłowe.';
                } else {
                    $pending = $pdo->prepare('SELECT id FROM hub_account_sync_events
                        WHERE user_id=? AND delivered_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE');
                    $pending->execute([(int) $member['id']]);
                    if ($pending->fetchColumn() !== false) {
                        $pdo->rollBack();
                        $_SESSION['member_flash'] = 'Synchronizacja konta jest już oczekująca. Panel dokończy ją automatycznie.';
                        redirect('account.php');
                    }

                    $encryptedPayload = encrypt_hub_account_sync_registration(
                        (string) $account['username'],
                        $currentPassword
                    );
                    $pdo->prepare('INSERT INTO hub_account_sync_events (user_id,encrypted_payload) VALUES (?,?)')
                        ->execute([(int) $member['id'], $encryptedPayload]);
                    $pdo->commit();
                    $_SESSION['member_flash'] = 'Hasło zostało bezpiecznie przekazane do synchronizacji. Panel utworzy lub zaktualizuje konto huba automatycznie.';
                    redirect('account.php');
                }
            } catch (InvalidArgumentException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $exception->getMessage();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Hublist member hub-account synchronization failed: ' . $exception->getMessage());
                $error = 'Nie udało się dodać synchronizacji konta. Spróbuj ponownie później.';
            }
        }
    } elseif ($action === 'save_public_contact') {
        $bio = trim(post_string($_POST, 'public_bio'));
        $label = trim(post_string($_POST, 'contact_label'));
        $url = trim(post_string($_POST, 'contact_url'));
        $bioLength = utf8_length($bio);
        if ($bioLength === null || $bioLength > 2000) {
            $error = 'Opis publiczny może mieć maksymalnie 2000 znaków.';
        } elseif (($label === '') !== ($url === '') || ($url !== '' && !valid_public_contact_url($url))) {
            $error = 'Podaj jednocześnie nazwę i prawidłowy bezpieczny adres HTTPS kontaktu.';
        } else {
            $stmt = $pdo->prepare('INSERT INTO member_public_profiles
                (user_id,public_bio,public_email,contact_label,contact_url,contact_public,public_avatar)
                VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE public_bio=VALUES(public_bio),
                public_email=VALUES(public_email),contact_label=VALUES(contact_label),
                contact_url=VALUES(contact_url),contact_public=VALUES(contact_public),
                public_avatar=VALUES(public_avatar)');
            $stmt->execute([
                (int) $member['id'],
                $bio !== '' ? $bio : null,
                post_string($_POST, 'public_email') === '1' ? 1 : 0,
                $label !== '' ? $label : null,
                $url !== '' ? $url : null,
                post_string($_POST, 'contact_public') === '1' ? 1 : 0,
                post_string($_POST, 'public_avatar') === '1' ? 1 : 0,
            ]);
            $_SESSION['member_flash'] = 'Ustawienia publicznego kontaktu zostały zapisane.';
            redirect('account.php');
        }
    }
}

$member = current_member() ?? $member;
$memberReviews = [];
if ($member['status'] === 'approved') {
    $reviewStmt = $pdo->prepare('SELECT r.hub_id,r.rating,r.comment,r.updated_at,h.name AS hub_name
        FROM hub_reviews r JOIN hubs h ON h.id=r.hub_id WHERE r.user_id=? ORDER BY r.updated_at DESC LIMIT 50');
    $reviewStmt->execute([(int) $member['id']]);
    $memberReviews = $reviewStmt->fetchAll();
}
$avatar = member_avatar_path($member['avatar_path']);
$publicProfileStmt = $pdo->prepare('SELECT public_bio,public_email,contact_label,contact_url,contact_public,public_avatar
    FROM member_public_profiles WHERE user_id=?');
$publicProfileStmt->execute([(int) $member['id']]);
$publicProfile = $publicProfileStmt->fetch() ?: [
    'public_bio' => '', 'public_email' => 0, 'contact_label' => '', 'contact_url' => '', 'contact_public' => 0, 'public_avatar' => 0,
];
page_start('Moje konto');
?>
<main>
    <section class="hero home-hero"><span class="hero-kicker">Konto użytkownika</span><h1>Witaj, <?= e($member['display_name']) ?></h1>
        <p>Login: <?= e($member['username']) ?> · <?= e($member['email'] ?? 'brak e-maila') ?> · <?= e(member_status_label($member['status'])) ?></p>
    </section>
    <?php if ($notice !== ''): ?><p class="success"><?= e($notice) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($member['status'] !== 'approved'): ?>
        <?php if ($member['email'] === null): ?>
            <section class="panel"><h2>Uzupełnij adres e-mail</h2><p class="note">Konto utworzone na hubie wymaga adresu e-mail na Hublist.pl. Po jego zapisaniu administrator będzie mógł zatwierdzić konto.</p>
                <form method="post" class="grid">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="complete_email">
                    <label class="field full">Adres e-mail<input type="email" name="email" maxlength="254" autocomplete="email" required></label>
                    <div class="field full"><button type="submit">Zapisz adres e-mail</button></div>
                </form>
            </section>
        <?php endif; ?>
        <section class="panel"><h2>Konto oczekuje na zatwierdzenie</h2><p class="note">Administrator sprawdzi i zatwierdzi konto. Do tego czasu nie można oceniać hubów, przypisywać ich do konta ani wysyłać programów do Pobieralni.</p></section>
    <?php else: ?>
        <section class="panel"><h2>WinVerliHub</h2><p><a href="winverli_orders.php">Zamawianie i status hubów</a></p></section>
        <section class="panel"><h2>Twój profil</h2>
            <p class="muted">Po dodaniu zdjęcia możesz zezwolić na jego publiczne wyświetlanie w ustawieniach publicznego kontaktu poniżej.</p>
            <form method="post" enctype="multipart/form-data" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_profile">
                <label class="field">Login<input name="username" pattern="[A-Za-z0-9][A-Za-z0-9_.-]{2,31}" minlength="3" maxlength="32" value="<?= e($member['username']) ?>" autocomplete="username" required></label>
                <label class="field">Nazwa wyświetlana<input name="display_name" maxlength="60" minlength="2" value="<?= e($member['display_name']) ?>" required></label>
                <label class="field">Adres e-mail<input value="<?= e($member['email']) ?>" disabled></label>
                <label class="field full">Dodaj lub zmień zdjęcie (PNG/JPG/GIF/WebP; maks. 2 MB; do 1000 × 1000 px)<input type="file" name="avatar" accept="image/png,image/jpeg,image/gif,image/webp"></label>
                <?php if ($avatar !== null): ?><span class="field"><img src="member_avatar.php?id=<?= (int) $member['id'] ?>" alt="Twoje zdjęcie" width="96" height="96" style="object-fit:cover;border-radius:50%"></span><label class="field"><span><input type="checkbox" name="remove_avatar" value="1"> Usuń obecne zdjęcie</span></label><?php endif; ?>
                <div class="field full"><button type="submit">Zapisz profil</button></div>
            </form>
        </section>
        <section class="panel"><h2>Publiczny profil i kontakt</h2>
            <p class="muted">Tylko dane oznaczone jako publiczne będą widoczne po kliknięciu Twojego loginu. E-mail nie jest publikowany bez zaznaczenia.</p>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_public_contact">
                <label class="field full"><span><input type="checkbox" name="public_avatar" value="1" <?= (int) $publicProfile['public_avatar'] === 1 ? 'checked' : '' ?>> Zgadzam się na publiczne wyświetlanie mojego zdjęcia na profilu i przy opiniach hubów</span></label>
                <label class="field full">Opis publiczny<textarea name="public_bio" maxlength="2000" rows="3"><?= e($publicProfile['public_bio'] ?? '') ?></textarea></label>
                <label class="field"><span><input type="checkbox" name="public_email" value="1" <?= (int) $publicProfile['public_email'] === 1 ? 'checked' : '' ?>> Pokaż mój adres e-mail</span></label>
                <label class="field">Nazwa linku<input name="contact_label" maxlength="60" value="<?= e($publicProfile['contact_label'] ?? '') ?>" placeholder="Strona lub profil"></label>
                <label class="field">Adres HTTPS<input name="contact_url" type="url" maxlength="500" value="<?= e($publicProfile['contact_url'] ?? '') ?>" placeholder="https://example.org"></label>
                <label class="field"><span><input type="checkbox" name="contact_public" value="1" <?= (int) $publicProfile['contact_public'] === 1 ? 'checked' : '' ?>> Pokaż link publicznie</span></label>
                <div class="field full"><button type="submit">Zapisz publiczny kontakt</button></div>
            </form>
        </section>
        <section class="panel"><h2>Zmień hasło</h2>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="change_password">
                <label class="field">Obecne hasło<input type="password" name="current_password" autocomplete="current-password" required></label>
                <label class="field">Nowe hasło (minimum 12 znaków)<input type="password" name="new_password" minlength="12" autocomplete="new-password" required></label>
                <div class="field full"><button type="submit">Zmień hasło</button></div>
            </form>
        </section>
        <section class="panel"><h2>Połącz konto z hubem</h2>
            <p class="muted">Potwierdź obecne hasło, aby utworzyć konto PtokaX z profilem Reg albo ustawić to hasło na istniejącym koncie o tym samym loginie. Istniejąca rola i status konta na hubie pozostaną bez zmian. Hasło jest weryfikowane i przekazywane panelowi wyłącznie w zaszyfrowanym zdarzeniu; nie jest zapisywane jawnie.</p>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="sync_hub_account">
                <label class="field">Obecne hasło (12–64 bajty)<input type="password" name="current_password" minlength="12" maxlength="64" autocomplete="current-password" required></label>
                <div class="field full"><button type="submit">Utwórz / zsynchronizuj konto huba</button></div>
            </form>
        </section>
        <section class="panel"><h2>Moje oceny i komentarze</h2>
            <?php if ($memberReviews === []): ?><p class="empty">Nie dodałeś jeszcze żadnych ocen.</p><?php else: ?>
                <?php foreach ($memberReviews as $review): ?><article class="hub-detail" style="margin:10px 0"><strong><a href="hub.php?id=<?= (int) $review['hub_id'] ?>"><?= e($review['hub_name']) ?></a> · <?= str_repeat('★', (int) $review['rating']) . str_repeat('☆', 5 - (int) $review['rating']) ?></strong><span><?= e($review['comment']) ?></span><small>Aktualizacja: <?= e(utc_datetime($review['updated_at'])) ?></small></article><?php endforeach; ?>
            <?php endif; ?>
        </section>
        <p><a class="button" href="submit_download.php">Zaproponuj program do Pobieralni</a></p>
    <?php endif; ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="logout"><button class="secondary" type="submit">Wyloguj</button></form>
</main>
<?php page_end(); ?>
