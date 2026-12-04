<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

if (isset($_GET['id'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit('Ta metoda żądania nie jest obsługiwana.');
    }
    $id = filter_var(is_string($_GET['id']) ? $_GET['id'] : '', FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        http_response_code(400);
        exit('Nieprawidłowy identyfikator pobierania.');
    }
    $pdo = db();
    $stmt = $pdo->prepare("SELECT website,moderation_status,file_key,original_filename,file_size
        FROM downloads WHERE id=? AND moderation_status='approved'");
    $stmt->execute([$id]);
    $download = $stmt->fetch();
    if (!is_array($download)) {
        http_response_code(404);
        exit('Nie znaleziono pozycji do pobrania.');
    }
    if (is_string($download['file_key']) && preg_match('/^[a-f0-9]{32}$/', $download['file_key'])) {
        $path = download_storage_directory() . DIRECTORY_SEPARATOR . $download['file_key'] . '.blob';
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            error_log('Approved catalog file is missing for download entry ' . $id);
            http_response_code(404);
            exit('Plik nie jest obecnie dostępny.');
        }
        $filename = (string) $download['original_filename'];
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'program-download';
        $pdo->prepare('UPDATE downloads SET download_count=download_count+1 WHERE id=?')->execute([$id]);
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string) filesize($path));
        header('Content-Disposition: attachment; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('X-Content-Type-Options: nosniff');
        header('X-Download-Options: noopen');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }
    $website = (string) $download['website'];
    if ($website === '' || !safe_download_url($website)) {
        error_log('Rejected unsafe download URL for catalog entry ' . $id);
        http_response_code(500);
        exit('Adres pobierania tej pozycji jest nieprawidłowy.');
    }
    $pdo->prepare('UPDATE downloads SET download_count=download_count+1 WHERE id=?')->execute([$id]);
    header('Location: ' . $website, true, 302);
    exit;
}

if (isset($_GET['review'])) {
    $id = filter_var(is_string($_GET['review']) ? $_GET['review'] : '', FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        http_response_code(400);
        exit('Nieprawidłowy identyfikator pliku.');
    }
    start_app_session();
    require_admin();
    $pdo = db();
    $stmt = $pdo->prepare("SELECT file_key,original_filename FROM downloads WHERE id=? AND moderation_status='pending'");
    $stmt->execute([$id]);
    $pendingFile = $stmt->fetch();
    if (!is_array($pendingFile) || !is_string($pendingFile['file_key'])
        || !preg_match('/^[a-f0-9]{32}$/', $pendingFile['file_key'])) {
        http_response_code(404);
        exit('Nie znaleziono pliku oczekującego na weryfikację.');
    }
    $path = download_storage_directory() . DIRECTORY_SEPARATOR . $pendingFile['file_key'] . '.blob';
    if (!is_file($path) || is_link($path) || !is_readable($path)) {
        http_response_code(404);
        exit('Plik nie jest dostępny do weryfikacji.');
    }
    $filename = (string) $pendingFile['original_filename'];
    $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'submission-review';
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: attachment; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('X-Content-Type-Options: nosniff');
    header('X-Download-Options: noopen');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

$pdo = db();
$categoryRows = download_category_details();
$categories = [];
foreach ($categoryRows as $categoryRow) {
    $categories[$categoryRow['category_key']] = $categoryRow['name'];
}
$categoryDetails = [];
foreach ($categoryRows as $categoryRow) {
    $categoryDetails[$categoryRow['category_key']] = $categoryRow;
}
$category = is_string($_GET['category'] ?? null) ? $_GET['category'] : '';
if (!isset($categories[$category])) {
    $category = '';
}
$search = trim(is_string($_GET['search'] ?? null) ? $_GET['search'] : '');
preg_match('/\A.{0,100}/us', $search, $searchMatch);
$search = $searchMatch[0] ?? '';
$conditions = ["moderation_status='approved'"];
$params = [];
if ($category !== '') {
    $conditions[] = 'category=?';
    $params[] = $category;
}
if ($search !== '') {
    $conditions[] = '(name LIKE ? OR version LIKE ? OR platform LIKE ? OR description LIKE ?)';
    $term = '%' . addcslashes($search, '%_\\') . '%';
    array_push($params, $term, $term, $term, $term);
}
$stmt = $pdo->prepare('SELECT * FROM downloads WHERE ' . implode(' AND ', $conditions)
    . ' ORDER BY category,sort_order,name');
$stmt->execute($params);
$items = $stmt->fetchAll();
$grouped = array_fill_keys(array_keys($categories), []);
foreach ($items as $item) {
    if (isset($grouped[$item['category']])) {
        $grouped[$item['category']][] = $item;
    }
}

page_start('Pobieralnia — programy Direct Connect');
?>
<style>
    .download-current-hero{position:relative}
    .download-current-hero .download-release-note{max-width:760px;color:var(--muted)}
    .download-latest-panel{margin:18px 0}
    .download-latest-panel>summary{display:flex;align-items:center;gap:8px;cursor:pointer;list-style:none}
    .download-latest-panel>summary::-webkit-details-marker{display:none}
    .download-latest-panel>summary::before{content:"＋";display:grid;place-items:center;width:25px;height:25px;border:1px solid var(--line);border-radius:6px;color:var(--blue);font-weight:800}
    .download-latest-panel[open]>summary::before{content:"−"}
    .download-latest-panel[open]>.download-legacy-content{padding-top:16px}
</style>
<main>
    <section class="hero download-hero">
        <div><span class="download-eyebrow">Katalog oprogramowania</span><h1>Pobieralnia</h1>
        <p>Klienci, serwery i narzędzia Direct Connect. Wpisy społeczności są publikowane po weryfikacji administratora.</p></div>
        <?php $currentMember = current_member(); ?>
        <a class="button" href="<?= $currentMember !== null && $currentMember['status'] === 'approved' ? 'submit_download.php' : 'login.php' ?>"><i data-lucide="circle-plus" aria-hidden="true"></i><?= $currentMember !== null && $currentMember['status'] === 'approved' ? 'Zaproponuj program' : 'Zgłoś program' ?></a>
    </section>
    <section class="panel" aria-labelledby="panel-demo-title">
        <h2 id="panel-demo-title">Panel Direct Connect Demo 1.0.0</h2>
        <p>Wersja demonstracyjna dla Windows x64. Po pierwszym uruchomieniu online dostęp jest aktywowany automatycznie na 24 godziny.</p>
        <a class="button" href="download_demo.php">Pobierz Panel Direct Connect Demo</a>
        <a class="button secondary" href="https://github.com/Hublist-pl/Panel-Direct-Connect-Demo/releases/tag/v1.0.0-demo.3" target="_blank" rel="noopener noreferrer">Wydanie demo na GitHub</a>
    </section>
    <section class="panel" aria-labelledby="panel-client-demo-title">
        <h2 id="panel-client-demo-title">Panel Direct Connect — Demo klienta DC</h2>
        <p>Osobna wersja demonstracyjna klienta Direct Connect dla Windows x64. Licencja jest aktywowana online na 24 godziny; jej aktywność i ostatni adres IP widziany przez Hublist.pl są dostępne w Kontroli Demo.</p>
        <a class="button" href="download_demo_client.php">Pobierz Demo klienta DC</a>
    </section>
    <section class="download-section download-current-hero" id="aktualne-projekty">
        <h2>Projekty rozwijane w ostatnich 6 latach</h2>
        <p class="download-release-note">Pokazujemy projekty, których oficjalne repozytorium lub wydanie było aktualizowane po 13 listopada 2020 r. Linki prowadzą do źródeł autorów; przed instalacją sprawdź wymagania i datę konkretnego pliku.</p>
        <div class="downloads">
            <article class="download-card">
                <div class="download-card-head"><span class="download-icon download-icon-placeholder" aria-hidden="true"><?= dc_client_icon_markup('AirDC++', 48) ?></span><div><h3>AirDC++</h3><p class="download-meta">Klient Direct Connect · Windows</p></div></div>
                <p class="download-description">Klient DC z obsługą NMDC i ADC. Oficjalna strona wydań zawiera instalatory i archiwa udostępniane przez autorów.</p>
                <div class="download-card-foot"><a class="button" href="https://github.com/airdcpp/airdcpp-windows/releases/latest" target="_blank" rel="noopener noreferrer">Najnowsze wydanie</a><a class="button secondary" href="https://airdcpp.net/" target="_blank" rel="noopener noreferrer">Strona projektu</a></div>
            </article>
            <article class="download-card">
                <div class="download-card-head"><span class="download-icon download-icon-placeholder" aria-hidden="true"><?= dc_client_icon_markup('DC++', 48) ?></span><div><h3>DC++</h3><p class="download-meta">Klient Direct Connect · Windows</p></div></div>
                <p class="download-description">Klasyczny klient Direct Connect. Pobieranie i informacje o bieżącej wersji są dostępne na oficjalnej stronie projektu.</p>
                <div class="download-card-foot"><a class="button" href="https://dcpp.net/download" target="_blank" rel="noopener noreferrer">Oficjalne pobieranie</a><a class="button secondary" href="https://dcpp.net/" target="_blank" rel="noopener noreferrer">Strona projektu</a></div>
            </article>
            <article class="download-card">
                <div class="download-card-head"><span class="download-icon download-icon-placeholder" aria-hidden="true"><?= dc_client_icon_markup('EiskaltDC++', 48) ?></span><div><h3>EiskaltDC++</h3><p class="download-meta">Klient Direct Connect · Windows, Linux i macOS</p></div></div>
                <p class="download-description">Klient open source obsługujący ADC i NMDC. Ostatnie wydanie oznaczone przez projekt to v2.4.2 z 2021 r.; sprawdź dostępność paczek dla swojego systemu.</p>
                <div class="download-card-foot"><a class="button" href="https://github.com/eiskaltdcpp/eiskaltdcpp/releases" target="_blank" rel="noopener noreferrer">Wydania na GitHubie</a><a class="button secondary" href="https://github.com/eiskaltdcpp/eiskaltdcpp" target="_blank" rel="noopener noreferrer">Repozytorium</a></div>
            </article>
            <article class="download-card">
                <div class="download-card-head"><span class="download-icon download-icon-placeholder" aria-hidden="true"><i data-lucide="server" aria-hidden="true"></i></span><div><h3>Verlihub 1.6.0.0</h3><p class="download-meta">Wydanie stabilne · serwer hubów NMDC · Linux</p></div></div>
                <p class="download-description">Stabilne wydanie oznaczone przez projekt. Repozytorium jest aktywnie rozwijane przez RoLexa; nowsza linia 2.0.0.0 jest pokazana osobno poniżej.</p>
                <div class="download-card-foot"><a class="button" href="https://github.com/Verlihub/verlihub/releases/latest" target="_blank" rel="noopener noreferrer">Najnowsze wydanie</a><a class="button secondary" href="https://github.com/Verlihub/verlihub" target="_blank" rel="noopener noreferrer">Kod i dokumentacja</a></div>
            </article>
            <article class="download-card">
                <div class="download-card-head"><span class="download-icon download-icon-placeholder" aria-hidden="true"><i data-lucide="server-cog" aria-hidden="true"></i></span><div><h3>Verlihub 2.0.0.0 (RoLex)</h3><p class="download-meta">Gałąź rozwijana · serwer NMDC+S · Linux i Windows</p></div></div>
                <p class="download-description">Nowsza wersja rozwijana przez RoLexa w aktywnym repozytorium Verlihub. To odrębna linia względem stabilnego wydania 1.6.0.0; repozytorium opisuje m.in. TLS, Lua i budowanie dla Windows.</p>
                <div class="download-card-foot"><a class="button" href="https://github.com/Verlihub/verlihub" target="_blank" rel="noopener noreferrer">Repozytorium RoLexa</a><a class="button secondary" href="https://github.com/Verlihub/verlihub/releases" target="_blank" rel="noopener noreferrer">Wydania i tagi</a></div>
            </article>
            <article class="download-card">
                <div class="download-card-head"><span class="download-icon download-icon-placeholder" aria-hidden="true"><i data-lucide="archive" aria-hidden="true"></i></span><div><h3>Verlihub 1.0.0 — archiwum społeczności</h3><p class="download-meta">Starsze repozytorium · niezalecane do nowych instalacji</p></div></div>
                <p class="download-description">Starsza kopia kodu Verlihub utrzymywana przez społeczność, nieoficjalna i bez aktualizacji w ostatnich 6 latach. Udostępniamy wyłącznie jako materiał historyczny; do nowych hubów wybierz jedną z aktualnych linii powyżej.</p>
                <div class="download-card-foot"><a class="button secondary" href="https://github.com/omh-WiZaRd/verlihub-1.0.0" target="_blank" rel="noopener noreferrer">Repozytorium archiwalne</a></div>
            </article>
            <article class="download-card">
                <div class="download-card-head"><span class="download-icon download-icon-placeholder" aria-hidden="true"><i data-lucide="server" aria-hidden="true"></i></span><div><h3>dc24h.eu</h3><p class="download-meta">Serwer hubów ADC/ADCS · Linux</p></div></div>
                <p class="download-description">Rozwijany serwer Direct Connect z panelem WebAdmin. Repozytorium zawiera kod źródłowy i instrukcje instalacji na Debianie i Ubuntu. Projekt jest oznaczony jako wydanie testowe; przed instalacją sprawdź wymagania i aktualny stan projektu.</p>
                <div class="download-card-foot"><a class="button" href="https://github.com/adrianf87/dc24h.eu" target="_blank" rel="noopener noreferrer">Repozytorium na GitHubie</a><a class="button secondary" href="https://github.com/adrianf87/dc24h.eu/blob/main/doc/pl/INSTALLATION.md" target="_blank" rel="noopener noreferrer">Instrukcja po polsku</a></div>
            </article>
            <article class="download-card">
                <div class="download-card-head"><span class="download-icon download-icon-placeholder" aria-hidden="true"><i data-lucide="server" aria-hidden="true"></i></span><div><h3>ADCH++</h3><p class="download-meta">Serwer hubów Direct Connect · ADC</p></div></div>
                <p class="download-description">Serwer protokołu ADC dla Windows i Unix, rozszerzalny wtyczkami oraz skryptami Lua i Python. Oficjalna strona projektu udostępnia wydania i informacje o wymaganiach.</p>
                <div class="download-card-foot"><a class="button" href="https://sourceforge.net/projects/adchpp/files/" target="_blank" rel="noopener noreferrer">Wydania ADCH++</a><a class="button secondary" href="https://sourceforge.net/projects/adchpp/" target="_blank" rel="noopener noreferrer">Strona projektu</a></div>
            </article>
        </div>
    </section>
    <details class="panel download-latest-panel" id="starsze-pliki" <?= $category !== '' || $search !== '' ? 'open' : '' ?>>
        <summary><strong>Starsze pliki i pełny katalog społeczności</strong><span class="muted"> Zachowuje dotychczasową pobieralnię, kategorie, wyszukiwarkę i zgłoszenia.</span></summary>
        <div class="download-legacy-content">
    <div class="download-filters">
        <form action="download.php" method="get" role="search">
            <?php if ($category !== ''): ?><input type="hidden" name="category" value="<?= e($category) ?>"><?php endif; ?>
            <label class="visually-hidden" for="catalog-search">Szukaj programu</label>
            <input id="catalog-search" type="search" name="search" maxlength="100" value="<?= e($search) ?>" placeholder="Szukaj programu…">
            <button type="submit" aria-label="Szukaj" title="Szukaj"><i data-lucide="search" aria-hidden="true"></i></button>
        </form>
        <nav class="download-categories" aria-label="Kategorie katalogu">
            <a href="download.php<?= $search !== '' ? '?search=' . rawurlencode($search) : '' ?>" <?= $category === '' ? 'aria-current="page"' : '' ?>>Wszystkie</a>
            <?php foreach ($categories as $key => $label): ?>
                <a href="download.php?category=<?= e(rawurlencode($key)) ?><?= $search !== '' ? '&amp;search=' . e(rawurlencode($search)) : '' ?>" <?= $category === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
    <?php foreach ($categories as $key => $label):
        if ($category !== '' && $category !== $key) {
            continue;
        }
        ?>
        <section class="download-section" id="<?= e($key) ?>">
            <h2><?= e($label) ?> <small><?= count($grouped[$key]) ?></small></h2>
            <?php if (!empty($categoryDetails[$key]['description'])): ?><p><?= e($categoryDetails[$key]['description']) ?></p><?php endif; ?>
            <?php if ($grouped[$key] === []): ?>
                <p class="empty"><?= $search !== '' ? 'Brak programów pasujących do wyszukiwania.' : 'Brak wpisów w tej kategorii. Administrator może dodać odnośniki w panelu.' ?></p>
            <?php else: ?>
                <div class="downloads">
                    <?php foreach ($grouped[$key] as $item): ?>
                        <?php
                            $icon = catalog_image_path($item['icon_path'] ?? null);
                            $softwareIcon = $key === 'server' ? hub_software_icon_path((string) $item['name']) : null;
                            $screenshot = catalog_image_path($item['screenshot_path'] ?? null);
                        ?>
                        <article class="download-card">
                            <div class="download-card-head">
                                <?php if ($icon !== null): ?>
                                    <button class="download-icon preview-image" type="button" data-preview-src="<?= e($icon) ?>" data-preview-alt="<?= e($item['name']) ?>">
                                        <img src="<?= e($icon) ?>" alt="">
                                    </button>
                                <?php elseif ($softwareIcon !== null): ?>
                                    <span class="download-icon download-icon-placeholder" aria-hidden="true"><img src="<?= e($softwareIcon) ?>" alt=""></span>
                                <?php elseif ($key === 'client'): ?>
                                    <span class="download-icon download-icon-placeholder" aria-hidden="true"><?= dc_client_icon_markup((string) $item['name'], 48) ?></span>
                                <?php else: ?>
                                    <span class="download-icon download-icon-placeholder" aria-hidden="true">⬇</span>
                                <?php endif; ?>
                                <div><h3><?= e($item['name']) ?></h3><p class="download-meta"><?= e($item['version'] ?: 'Wersja niepodana') ?><?php if ($item['platform']): ?> · <?= e($item['platform']) ?><?php endif; ?></p></div>
                            </div>
                            <p class="download-description"><?= e($item['description'] ?: '') ?></p>
                            <div class="download-card-foot">
                                <span class="download-count" aria-label="Liczba pobrań">↓ <?= number_format((int) $item['download_count'], 0, ',', ' ') ?> pobrań</span>
                                <?php if (!empty($item['file_key'])): ?><a class="button" href="download.php?id=<?= (int) $item['id'] ?>">Pobierz <?= e(strtoupper((string) pathinfo((string) $item['original_filename'], PATHINFO_EXTENSION))) ?></a><?php endif; ?>
                                <?php if (!empty($item['website'])): ?><a class="button secondary" href="<?= e($item['website']) ?>" target="_blank" rel="noopener noreferrer nofollow">Strona projektu</a><?php endif; ?>
                            </div>
                            <?php if ($screenshot !== null): ?><button class="download-screenshot preview-image" type="button" data-preview-src="<?= e($screenshot) ?>" data-preview-alt="Zrzut ekranu — <?= e($item['name']) ?>">
                                <img src="<?= e($screenshot) ?>" alt="Zrzut ekranu programu <?= e($item['name']) ?>" loading="lazy"><span>Powiększ zrzut ekranu</span>
                            </button><?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <dialog id="catalog-image-dialog" class="image-dialog">
        <form method="dialog"><button class="secondary" aria-label="Zamknij podgląd">Zamknij ✕</button></form>
        <img alt="">
        <p></p>
    </dialog>
    <script>
        const catalogImageDialog = document.getElementById('catalog-image-dialog');
        document.querySelectorAll('.preview-image').forEach((button) => {
            button.addEventListener('click', () => {
                const image = catalogImageDialog.querySelector('img');
                image.src = button.dataset.previewSrc;
                image.alt = button.dataset.previewAlt || '';
                catalogImageDialog.querySelector('p').textContent = image.alt;
                catalogImageDialog.showModal();
            });
        });
    </script>
    <section class="panel">
        <h2>Informacja o linkach</h2>
        <p>Linki prowadzą do stron projektów lub repozytoriów wybranych przez administratora. Dostępność, systemy operacyjne, licencje, wymagania oraz aktualność wydań sprawdź u autora. W przypadku archiwalnych skryptów przejrzyj kod i licencję przed użyciem.</p>
    </section>
        </div>
    </details>
</main>
<?php page_end(); ?>
