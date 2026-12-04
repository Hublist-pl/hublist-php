<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();
$pdo = db();
$error = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $avatarPath = null;
    try {
        if (post_string($_POST, 'privacy_notice_ack') !== '1') {
            throw new InvalidArgumentException('Przed utworzeniem konta zapoznaj się z informacją o prywatności.');
        }
        if (trim(post_string($_POST, 'website_check')) !== '') {
            throw new InvalidArgumentException('Nie udało się utworzyć konta.');
        }
        $remoteIp = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remoteIp === null) {
            throw new InvalidArgumentException('Nie można zweryfikować adresu sieciowego.');
        }
        $ipHash = hash_hmac('sha256', $remoteIp, app_secret());
        $attempts = $pdo->prepare('SELECT COUNT(*) FROM user_registration_attempts
            WHERE ip_hash=? AND attempted_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        $attempts->execute([$ipHash]);
        if ((int) $attempts->fetchColumn() >= 5) {
            throw new InvalidArgumentException('Z tego adresu można utworzyć maksymalnie 5 kont na godzinę.');
        }
        $email = strtolower(trim(post_string($_POST, 'email')));
        $username = strtolower(trim(post_string($_POST, 'username')));
        $displayName = trim(post_string($_POST, 'display_name'));
        $password = post_string($_POST, 'password');
        $nameLength = utf8_length($displayName);
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || !valid_member_username($username)
            || $nameLength === null || $nameLength < 2 || $nameLength > 60
            || strlen($password) < 12 || strlen($password) > 4096) {
            throw new InvalidArgumentException('Podaj poprawny e-mail, login (3–32 znaki: litery, cyfry, kropka, myślnik lub podkreślenie), nazwę (2–60 znaków) i hasło o długości co najmniej 12 znaków.');
        }
        $avatarPath = save_member_avatar_upload('avatar');
        $encryptedHubRegistration = encrypt_hub_account_sync_registration($username, $password);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO users
            (email,username,display_name,password_hash,status,role,avatar_path,approved_at)
            VALUES (?,?,?,?,'approved','user',?,UTC_TIMESTAMP())");
        try {
            $stmt->execute([$email, $username, $displayName, password_hash($password, PASSWORD_DEFAULT), $avatarPath]);
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new InvalidArgumentException('Ten adres e-mail lub login jest już używany.');
            }
            throw $exception;
        }
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO hub_account_sync_events (user_id,encrypted_payload) VALUES (?,?)')
            ->execute([$userId, $encryptedHubRegistration]);
        $pdo->prepare('INSERT INTO user_registration_attempts (ip_hash) VALUES (?)')->execute([$ipHash]);
        $pdo->commit();
        $avatarPath = null;
        $_SESSION['member_flash'] = 'Konto utworzono i aktywowano. Dostęp do huba zostanie włączony po synchronizacji.';
        redirect('login.php');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Hublist member registration failed: ' . $exception->getMessage());
        $error = 'Nie udało się utworzyć konta. Spróbuj ponownie później.';
    } finally {
        delete_member_avatar($avatarPath);
    }
}

page_start('Rejestracja użytkownika');
?>
<main>
    <section class="hero home-hero"><span class="hero-kicker">Społeczność Hublist.pl</span><h1>Utwórz konto użytkownika</h1>
        <p>Konto pozwoli oceniać i komentować huby, zarządzać swoimi hubami oraz zgłaszać programy do Pobieralni.</p>
    </section>
    <section class="panel" style="max-width:700px;margin-inline:auto">
        <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <p class="note">Nowe konto jest aktywne od razu. Tego samego loginu i hasła użyjesz na stronie oraz hubie; hasło do synchronizacji huba jest przekazywane wyłącznie w postaci zaszyfrowanej. Serwis nie wysyła hasła e-mailem.</p>
        <form method="post" enctype="multipart/form-data" class="grid">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <label class="field full">Adres e-mail<input type="email" name="email" maxlength="254" autocomplete="email" required></label>
            <label class="field full">Login<input name="username" minlength="3" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9_.-]{2,31}" autocomplete="username" required><small>3–32 znaki: litery łacińskie, cyfry, kropka, myślnik lub podkreślenie.</small></label>
            <label class="field full">Nazwa wyświetlana<input name="display_name" minlength="2" maxlength="60" autocomplete="nickname" required></label>
            <label class="field full">Hasło (minimum 12 znaków)<input type="password" name="password" minlength="12" maxlength="4096" autocomplete="new-password" required></label>
            <label class="field full">Awatar (opcjonalnie; PNG/JPG/GIF/WebP, maks. 2 MB, 1000 × 1000 px)<input type="file" name="avatar" accept="image/png,image/jpeg,image/gif,image/webp"></label>
            <label class="field full"><span><input type="checkbox" name="privacy_notice_ack" value="1" required> Zapoznałem(-am) się z <a href="privacy.php" target="_blank" rel="noopener noreferrer">informacją o prywatności</a> i <a href="rules.php" target="_blank" rel="noopener noreferrer">regulaminem</a>.</span></label>
            <label class="field" style="position:absolute;left:-10000px" aria-hidden="true">Pozostaw puste<input name="website_check" tabindex="-1" autocomplete="off"></label>
            <div class="field full"><button type="submit">Utwórz konto</button> <a class="button secondary" href="login.php">Mam już konto</a></div>
        </form>
    </section>
</main>
<?php page_end(); ?>
