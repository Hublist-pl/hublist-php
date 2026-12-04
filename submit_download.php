<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();
$member = require_approved_member();
$pdo = db();
$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $storedFile = null;
    $iconPath = null;
    $screenshotPath = null;
    try {
        if (trim(post_string($_POST, 'website_check')) !== '') {
            throw new InvalidArgumentException('Nie udało się przyjąć zgłoszenia.');
        }
        $name = trim(post_string($_POST, 'name'));
        $category = post_string($_POST, 'category');
        $version = trim(post_string($_POST, 'version'));
        $description = trim(post_string($_POST, 'description'));
        $platform = trim(post_string($_POST, 'platform'));
        $website = trim(post_string($_POST, 'website'));
        $submitterName = trim(post_string($_POST, 'submitter_name'));
        $submitterEmail = trim(post_string($_POST, 'submitter_email'));
        $nameLength = utf8_length($name);
        $versionLength = utf8_length($version);
        $descriptionLength = utf8_length($description);
        $platformLength = utf8_length($platform);
        $categories = download_categories();
        if ($nameLength === null || $nameLength < 1 || $nameLength > 150
            || !array_key_exists($category, $categories)
            || $versionLength === null || $versionLength > 80
            || $descriptionLength === null || $descriptionLength < 1 || $descriptionLength > 5000
            || $platformLength === null || $platformLength > 150
            || ($website !== '' && (strlen($website) > 500 || !safe_download_url($website)))
            || ($submitterName !== '' && (utf8_length($submitterName) === null || utf8_length($submitterName) > 100))
            || ($submitterEmail !== '' && (filter_var($submitterEmail, FILTER_VALIDATE_EMAIL) === false || strlen($submitterEmail) > 254))) {
            throw new InvalidArgumentException('Sprawdź wymagane pola, kategorię, adres strony i limity długości.');
        }
        $storedFile = upload_catalog_file('program_file');
        if ($storedFile === null && $website === '') {
            throw new InvalidArgumentException('Dodaj plik programu albo oficjalny adres HTTPS.');
        }
        $iconPath = save_catalog_image_upload('program_icon');
        $screenshotPath = save_catalog_image_upload('program_screenshot');

        $remoteIp = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remoteIp === null) {
            throw new InvalidArgumentException('Nie można zweryfikować adresu sieciowego zgłoszenia.');
        }
        $ipHash = hash_hmac('sha256', $remoteIp, app_secret());
        $rate = $pdo->prepare('SELECT COUNT(*) FROM download_submission_attempts
            WHERE ip_hash=? AND submitted_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        $rate->execute([$ipHash]);
        if ((int) $rate->fetchColumn() >= 3) {
            throw new InvalidArgumentException('Z tego adresu można wysłać maksymalnie 3 zgłoszenia na godzinę.');
        }

        $pdo->beginTransaction();
        $insert = $pdo->prepare("INSERT INTO downloads
            (category,name,version,description,website,platform,sort_order,icon_path,screenshot_path,file_key,original_filename,file_size,file_sha256,moderation_status,submitter_name,submitter_email,submitter_ip_hash,submitter_user_id)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'pending',?,?,?,?)");
        $insert->execute([
            $category, $name, $version ?: null, $description, $website, $platform ?: null, 0,
            $iconPath, $screenshotPath, $storedFile['key'] ?? null, $storedFile['name'] ?? null,
            $storedFile['size'] ?? null, $storedFile['sha256'] ?? null, $submitterName ?: null,
            $submitterEmail ?: null, $ipHash, (int) $member['id'],
        ]);
        $pdo->prepare('INSERT INTO download_submission_attempts (ip_hash) VALUES (?)')->execute([$ipHash]);
        $pdo->commit();
        $storedFile = null;
        $iconPath = null;
        $screenshotPath = null;
        $_SESSION['download_submit_flash'] = 'Zgłoszenie zostało wysłane do weryfikacji administratora. Po zatwierdzeniu pojawi się w Pobieralni.';
        redirect('submit_download.php');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Hublist download submission failed: ' . $exception->getMessage());
        $error = 'Nie udało się zapisać zgłoszenia. Sprawdź ograniczenia przesyłania plików na hostingu i spróbuj ponownie.';
    } finally {
        if (is_array($storedFile)) {
            delete_catalog_file($storedFile['key']);
        }
        delete_catalog_image($iconPath);
        delete_catalog_image($screenshotPath);
    }
}

$notice = is_string($_SESSION['download_submit_flash'] ?? null) ? $_SESSION['download_submit_flash'] : '';
unset($_SESSION['download_submit_flash']);
$categories = download_categories();
page_start('Zgłoś program do Pobieralni');
?>
<main>
    <section class="hero">
        <h1>Zgłoś program do Pobieralni</h1>
        <p>Jesteś zalogowany jako <?= e($member['display_name']) ?>. Dodaj program, opis, grafikę i plik lub oficjalną stronę projektu. Każde zgłoszenie sprawdza administrator; pliki nie są publiczne przed zatwierdzeniem.</p>
    </section>
    <section class="panel">
        <?php if ($notice !== ''): ?><p class="success"><?= e($notice) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <p class="note">Dozwolone pliki: ZIP, 7z, EXE, MSI, DMG i AppImage; maksymalnie 100 MB. Pliki są przechowywane poza publicznym katalogiem strony i udostępniane dopiero po moderacji. Administrator ręcznie ocenia zgłoszenie; nie oznacza to gwarancji bezpieczeństwa programu.</p>
        <form method="post" enctype="multipart/form-data" class="grid">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <label class="field">Nazwa programu<input name="name" maxlength="150" required></label>
            <label class="field">Kategoria<select name="category" required><?php foreach ($categories as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
            <label class="field">Wersja<input name="version" maxlength="80"></label>
            <label class="field">Platforma<input name="platform" maxlength="150" placeholder="Windows, Linux, macOS"></label>
            <label class="field full">Opis programu<textarea name="description" maxlength="5000" required></textarea></label>
            <label class="field full">Oficjalna strona projektu (HTTPS, opcjonalnie)<input name="website" type="url" maxlength="500" placeholder="https://example.org"></label>
            <label class="field">Ikona programu (PNG/JPG/GIF/WebP, maks. 2 MB)<input name="program_icon" type="file" accept="image/png,image/jpeg,image/gif,image/webp"></label>
            <label class="field">Zrzut ekranu (PNG/JPG/GIF/WebP, maks. 2 MB)<input name="program_screenshot" type="file" accept="image/png,image/jpeg,image/gif,image/webp"></label>
            <label class="field full">Plik programu (maks. 100 MB)<input name="program_file" type="file" accept=".zip,.7z,.exe,.msi,.dmg,.appimage"></label>
            <label class="field">Nazwa zgłaszającego (opcjonalnie)<input name="submitter_name" maxlength="100"></label>
            <label class="field">E-mail do kontaktu (opcjonalnie)<input name="submitter_email" type="email" maxlength="254"></label>
            <label class="field" style="position:absolute;left:-10000px" aria-hidden="true">Pozostaw puste<input name="website_check" tabindex="-1" autocomplete="off"></label>
            <div class="field full"><button type="submit">Wyślij do weryfikacji</button></div>
        </form>
    </section>
</main>
<?php page_end(); ?>
