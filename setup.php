<?php
declare(strict_types=1);

require_once __DIR__ . '/common.php';

if (is_file(__DIR__ . '/config.php')) {
    http_response_code(403);
    exit('Znaleziono config.php. To nie potwierdza, że instalacja zakończyła się poprawnie. Jeśli instalacja przerwała się, wykonaj kopię config.php i po sprawdzeniu konfiguracji bazy usuń ten plik, aby ponowić instalację. Nie usuwaj bazy danych.');
}

$error = '';
$values = ['db_host' => 'localhost', 'db_port' => '3306', 'db_name' => '', 'db_user' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    session_start();
    if (!isset($_SESSION['setup_csrf'])) {
        $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
    }
    $providedToken = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';
    if (!hash_equals($_SESSION['setup_csrf'], $providedToken)) {
        http_response_code(400);
        $error = 'Sesja wygasła. Odśwież stronę i spróbuj ponownie.';
    } else {
        foreach ($values as $key => $_) {
            $values[$key] = trim(post_string($_POST, $key));
        }
        $admin = trim(post_string($_POST, 'admin_user'));
        $password = post_string($_POST, 'admin_password');
        $confirm = post_string($_POST, 'admin_confirm');

        try {
            install_hublist_database($values['db_host'], $values['db_port'], $values['db_name'], $values['db_user'],
                post_string($_POST, 'db_password'), $admin, $password, $confirm);
            redirect('admin.php?setup=1');
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (!isset($_SESSION['setup_csrf'])) {
    $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
}
?>
<!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Instalacja Hublist.pl</title>
<style>
body{margin:0;background:#f2f5f9;color:#162338;font:16px/1.5 system-ui,sans-serif}.box{max-width:650px;margin:36px auto;padding:24px;background:#fff;border:1px solid #dce4ee;border-radius:12px}h1{margin-top:0}.grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.wide{grid-column:1/-1}label{display:grid;gap:4px;font-weight:600}input{font:inherit;padding:10px;border:1px solid #aebaca;border-radius:7px}button{margin-top:16px;border:0;border-radius:7px;padding:11px 16px;background:#165dbe;color:#fff;font:inherit;cursor:pointer}.error{padding:10px;background:#fff0ef;border-left:4px solid #a32626}small{color:#65758b}@media(max-width:600px){.box{margin:12px;padding:18px}.grid{grid-template-columns:1fr}.wide{grid-column:auto}}
</style>
</head>
<body><main class="box">
<h1>Konfiguracja Hublist.pl</h1>
<p>Wprowadź dane bazy MySQL z panelu hostingu i utwórz konto administratora. Hasło administratora zostanie zapisane jako bezpieczny skrót kryptograficzny.</p>
<?php if ($error !== ''): ?><p class="error"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['setup_csrf'], ENT_QUOTES, 'UTF-8') ?>">
<div class="grid">
<label>Serwer MySQL<input name="db_host" required value="<?= htmlspecialchars($values['db_host'], ENT_QUOTES, 'UTF-8') ?>"></label>
<label>Port<input name="db_port" type="number" min="1" max="65535" required value="<?= htmlspecialchars($values['db_port'], ENT_QUOTES, 'UTF-8') ?>"></label>
<label>Nazwa bazy danych<input name="db_name" required value="<?= htmlspecialchars($values['db_name'], ENT_QUOTES, 'UTF-8') ?>"></label>
<label>Użytkownik MySQL<input name="db_user" required value="<?= htmlspecialchars($values['db_user'], ENT_QUOTES, 'UTF-8') ?>"></label>
<label class="wide">Hasło MySQL<input name="db_password" type="password" autocomplete="new-password"></label>
<label>Login administratora<input name="admin_user" required minlength="3" maxlength="64" autocomplete="username"></label>
<label>Hasło administratora<input name="admin_password" type="password" required minlength="14" maxlength="72" autocomplete="new-password"><small>Minimum 14 znaków. Zachowaj je w menedżerze haseł.</small></label>
<label class="wide">Powtórz hasło administratora<input name="admin_confirm" type="password" required minlength="14" maxlength="72" autocomplete="new-password"></label>
</div><button type="submit">Zainstaluj Hublist.pl</button></form>
</main></body></html>
