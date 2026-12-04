<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();
$pdo = db();
$error = '';
$notice = is_string($_SESSION['member_flash'] ?? null) ? $_SESSION['member_flash'] : '';
unset($_SESSION['member_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (post_string($_POST, 'action') === 'logout') {
        unset($_SESSION['member_id'], $_SESSION['member_last_activity']);
        session_regenerate_id(true);
        $_SESSION['member_flash'] = 'Wylogowano.';
        redirect('login.php');
    }
    $remoteIp = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remoteIp === null) {
        $error = 'Nie można zweryfikować adresu sieciowego.';
    } else {
        $ipHash = hash_hmac('sha256', $remoteIp, app_secret());
        $attempts = $pdo->prepare('SELECT COUNT(*) FROM user_login_attempts
            WHERE ip_hash=? AND attempted_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE');
        $attempts->execute([$ipHash]);
        if ((int) $attempts->fetchColumn() >= 8) {
            $error = 'Za dużo prób logowania. Odczekaj 15 minut.';
        } else {
            $identity = trim(post_string($_POST, 'identity'));
            $email = strtolower($identity);
            $username = strtolower($identity);
            $stmt = $pdo->prepare('SELECT id,email,password_hash FROM users WHERE email=? OR username=? LIMIT 1');
            $stmt->execute([$email, $username]);
            $user = $stmt->fetch();
            $password = post_string($_POST, 'password');
            $valid = is_array($user) && password_verify($password, $user['password_hash']);
            $pdo->prepare('INSERT INTO user_login_attempts (ip_hash) VALUES (?)')->execute([$ipHash]);
            if ($valid) {
                session_regenerate_id(true);
                unset($_SESSION['admin_impersonation']);
                $_SESSION['member_id'] = (int) $user['id'];
                $_SESSION['member_last_activity'] = time();
                $pdo->prepare('DELETE FROM user_login_attempts WHERE ip_hash=?')->execute([$ipHash]);
                redirect('index.php');
            }
            $error = 'Nieprawidłowy login/e-mail lub hasło.';
        }
    }
}

$member = current_member();
page_start('Logowanie użytkownika');
?>
<main>
    <section class="hero home-hero"><span class="hero-kicker">Społeczność Hublist.pl</span><h1>Zaloguj się</h1>
        <p>Zaloguj się, używając swojego loginu albo adresu e-mail oraz hasła. Nowe konta wymagają zatwierdzenia administratora.</p>
    </section>
    <section class="panel" style="max-width:600px;margin-inline:auto">
        <?php if ($notice !== ''): ?><p class="success"><?= e($notice) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <?php if ($member !== null): ?>
            <p>Jesteś zalogowany jako <?= e($member['display_name']) ?>.</p><p><a class="button" href="account.php">Przejdź do mojego konta</a></p>
        <?php else: ?>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <label class="field full">Login lub adres e-mail<input name="identity" autocomplete="username" maxlength="254" required></label>
                <label class="field full">Hasło<input type="password" name="password" autocomplete="current-password" required></label>
                <div class="field full"><button type="submit">Zaloguj</button> <a class="button secondary" href="register.php">Utwórz konto</a></div>
            </form>
        <?php endif; ?>
    </section>
</main>
<?php page_end(); ?>
