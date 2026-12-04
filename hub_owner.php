<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();

$id = filter_var(is_string($_GET['id'] ?? null) ? $_GET['id'] : '', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    http_response_code(404);
    page_start('Panel właściciela huba');
    echo '<main><section class="panel"><h1>Nie znaleziono huba</h1><p>Nieprawidłowy identyfikator.</p></section></main>';
    page_end();
    exit;
}

$ownerCode = is_string($_SESSION['owner_hub_tokens'][$id] ?? null)
    ? strtolower($_SESSION['owner_hub_tokens'][$id])
    : '';
$member = current_member();
$stmt = db()->prepare("SELECT h.id,h.name,h.protocol,h.host,h.port,h.status,h.owner_token_hash,h.owner_user_id,
    h.protocol_probe_enabled,
        h.pinger_status,h.pinger_error,h.last_ping_at,h.country,h.description,h.software,
        h.software_icon_path,h.website,h.icon_url,h.social_links_json
    FROM hubs h WHERE h.id=? AND h.status IN ('pending','approved') LIMIT 1");
$stmt->execute([$id]);
$hub = $stmt->fetch();
if (!$hub) {
    unset($_SESSION['owner_hub_tokens'][$id]);
    http_response_code(404);
    page_start('Panel właściciela huba');
    echo '<main><section class="panel"><h1>Nie znaleziono huba</h1><p>Ten hub nie jest dostępny.</p></section></main>';
    page_end();
    exit;
}
$tokenAuthorized = $ownerCode !== '' && hash_equals((string) $hub['owner_token_hash'], hash('sha256', $ownerCode));
$accountAuthorized = $member !== null && $member['status'] === 'approved'
    && (int) $hub['owner_user_id'] === (int) $member['id'];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && post_string($_POST, 'action') === 'unlock_owner') {
    require_csrf();
    $submittedCode = strtolower(trim(post_string($_POST, 'owner_code')));
    if (!preg_match('/^[a-f0-9]{64}$/', $submittedCode)
        || !is_string($hub['owner_token_hash'])
        || !hash_equals($hub['owner_token_hash'], hash('sha256', $submittedCode))) {
        http_response_code(403);
        $unlockError = 'Nieprawidłowy prywatny kod właściciela.';
    } else {
        $_SESSION['owner_hub_tokens'][$id] = $submittedCode;
        redirect('hub_owner.php?id=' . (int) $id);
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && post_string($_POST, 'action') === 'save_public_hub') {
    require_csrf();
    if (!$tokenAuthorized && !$accountAuthorized) {
        http_response_code(403);
        exit('Brak uprawnień do edycji tego huba.');
    }
    $uploadedIconPath = null;
    try {
        $updated = normalize_hub_input($_POST);
        $socialLinks = [];
        foreach (social_platforms() as $platform => [$label, $icon, $domain]) {
            $url = trim(post_string($_POST, 'social_' . $platform));
            if ($url === '') {
                continue;
            }
            if (!valid_social_profile_url($url, $domain)) {
                throw new InvalidArgumentException('Podaj poprawny publiczny link HTTPS do profilu ' . $label . '.');
            }
            $socialLinks[$platform] = $url;
        }
        $showSocialOnIndex = post_string($_POST, 'show_social_on_index') === '1';
        $socialLinks['_show_on_index'] = $showSocialOnIndex;
        $endpoints = normalize_hub_endpoints($_POST, $updated);
        $uploadedIconPath = save_hub_software_icon_upload('software_icon');
        $removeIcon = post_string($_POST, 'remove_software_icon') === '1';
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $lockHub = $pdo->prepare("SELECT protocol,host,port,software_icon_path,protocol_probe_enabled FROM hubs
                WHERE id=? AND status IN ('pending','approved') FOR UPDATE");
            $lockHub->execute([$id]);
            $lockedHub = $lockHub->fetch();
            if (!is_array($lockedHub)) {
                throw new InvalidArgumentException('Ten hub nie jest już dostępny do edycji.');
            }
            $previousIconPath = $lockedHub['software_icon_path'];
            $currentEndpointsQuery = $pdo->prepare('SELECT protocol,host,port FROM hub_endpoints WHERE hub_id=? ORDER BY sort_order,id');
            $currentEndpointsQuery->execute([$id]);
            $currentEndpoints = $currentEndpointsQuery->fetchAll();
            $endpointKey = static function (array $endpoint): string {
                return strtoupper((string) $endpoint['protocol']) . '|'
                    . strtolower((string) $endpoint['host']) . '|' . (int) $endpoint['port'];
            };
            $currentEndpointKeys = array_map($endpointKey, $currentEndpoints);
            $updatedEndpointKeys = array_map($endpointKey, $endpoints);
            $probeEndpointsChanged = $currentEndpointKeys !== $updatedEndpointKeys;
            $probeSettingChanged = (int) $lockedHub['protocol_probe_enabled']
                !== (post_string($_POST, 'protocol_probe_enabled') === '1' ? 1 : 0);
            $softwareIconPath = $uploadedIconPath
                ?? ($removeIcon ? null : hub_software_image_path($previousIconPath));
            $endpointChanged = $lockedHub['protocol'] !== $updated['protocol']
                || $lockedHub['host'] !== $updated['host']
                || (int) $lockedHub['port'] !== $updated['port'];
            $resetPing = $endpointChanged
                ? ',pinger_status=NULL,pinger_error=NULL,ping_ms=NULL,last_ping_at=NULL,tls_cert_valid=NULL,
                    tls_cert_expires=NULL,tls_cert_issuer=NULL,tls_fingerprint=NULL,tls_trusted_fingerprint=NULL,hub_name=NULL,hub_topic=NULL,
                    online_users=NULL,shared_bytes=NULL,operators_online=NULL,hub_extra_port=NULL'
                : '';
            $saveHub = $pdo->prepare('UPDATE hubs SET name=?,protocol=?,host=?,port=?,country=?,
                country_source=IF(? IS NULL,NULL,"manual"),country_ip=NULL,description=?,software=?,
                software_icon_path=?,website=?,icon_url=?,social_links_json=?,protocol_probe_enabled=?' . $resetPing . ' WHERE id=? AND status IN ("pending","approved")');
            $saveHub->execute([
                $updated['name'], $updated['protocol'], $updated['host'], $updated['port'],
                $updated['country'], $updated['country'], $updated['description'], $updated['software'],
                $softwareIconPath, $updated['website'], $updated['icon_url'],
                json_encode($socialLinks, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                post_string($_POST, 'protocol_probe_enabled') === '1' ? 1 : 0, $id,
            ]);
            if ($probeEndpointsChanged || $probeSettingChanged) {
                $pdo->prepare('DELETE FROM hub_endpoint_checks WHERE hub_id=?')->execute([$id]);
            }
            $pdo->prepare('DELETE FROM hub_endpoints WHERE hub_id=?')->execute([$id]);
            $saveEndpoint = $pdo->prepare('INSERT INTO hub_endpoints (hub_id,protocol,host,port,sort_order) VALUES (?,?,?,?,?)');
            foreach ($endpoints as $position => $endpoint) {
                $saveEndpoint->execute([$id, $endpoint['protocol'], $endpoint['host'], $endpoint['port'], $position]);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        if ($previousIconPath !== $softwareIconPath) {
            delete_hub_software_icon($previousIconPath);
        }
        $uploadedIconPath = null;
        redirect('hub_owner.php?id=' . (int) $id . '&result=saved');
    } catch (InvalidArgumentException $exception) {
        delete_hub_software_icon($uploadedIconPath);
        $error = $exception->getMessage();
        $submittedValues = $_POST;
    } catch (Throwable $exception) {
        delete_hub_software_icon($uploadedIconPath);
        error_log('Hublist owner could not update hub ' . (int) $id . ': ' . $exception->getMessage());
        $error = 'Nie udało się zapisać danych huba. Spróbuj ponownie później.';
        $submittedValues = $_POST;
    }
}
if (!$tokenAuthorized && !$accountAuthorized) {
    unset($_SESSION['owner_hub_tokens'][$id]);
    page_start('Panel właściciela huba');
    ?>
    <main>
        <section class="hero home-hero">
            <span class="hero-kicker">Prywatny panel właściciela</span>
            <h1>Zarządzaj własnym hubem</h1>
            <p>Wpisz prywatny kod właściciela, który otrzymałeś po zgłoszeniu, aby edytować publiczne dane huba.</p>
        </section>
        <section class="panel">
            <form method="post" action="hub_owner.php?id=<?= (int) $id ?>" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="unlock_owner">
                <?php if (!empty($unlockError)): ?><p class="error field full"><?= e($unlockError) ?></p><?php endif; ?>
                <label class="field full">Prywatny kod właściciela
                    <input name="owner_code" type="password" inputmode="text" autocomplete="off" pattern="[a-fA-F0-9]{64}" minlength="64" maxlength="64" required>
                    <small>Kod nie jest wysyłany w adresie strony. Nie udostępniaj go innym osobom.</small>
                </label>
                <div class="field full"><button type="submit">Otwórz panel właściciela</button></div>
            </form>
        </section>
    </main>
    <?php
    page_end();
    exit;
}

$result = is_string($_GET['result'] ?? null) ? $_GET['result'] : '';
$message = match ($result) {
    'saved' => 'Dane huba zostały zapisane.',
    'online' => 'Pomiar zakończony: hub odpowiedział i jest dostępny.',
    'offline' => 'Pomiar zakończony: hub jest niedostępny.',
    'busy' => 'Inny pomiar WWW jest już uruchomiony. Spróbuj ponownie za chwilę.',
    'rate_limited' => 'Dla tego huba można uruchomić jeden pomiar WWW co 5 minut.',
    'tls_error', 'dns_error', 'invalid_address', 'protocol_error', 'auth_required', 'rejected', 'redirected' =>
        'Pomiar zakończony. Wynik: ' . ping_status_text($result) . '.',
    default => '',
};
$hubEndpointStmt = db()->prepare('SELECT protocol,host,port FROM hub_endpoints WHERE hub_id=? ORDER BY sort_order,id');
$hubEndpointStmt->execute([$id]);
$storedEndpoints = $hubEndpointStmt->fetchAll();
$additionalEndpoints = $storedEndpoints === []
    ? ''
    : implode("\n", array_map(
        static fn (array $endpoint): string => $endpoint['protocol'] . ' ' . $endpoint['host'] . ' ' . $endpoint['port'],
        array_slice($storedEndpoints, 1)
    ));
$displayHub = array_merge($hub, is_array($submittedValues ?? null) ? $submittedValues : []);
$displayHub['additional_endpoints'] = is_array($submittedValues ?? null)
    ? post_string($submittedValues, 'additional_endpoints')
    : $additionalEndpoints;
$displaySocialLinks = [];
$showSocialOnIndex = true;
foreach (social_platforms() as $platform => [, , $domain]) {
    $submittedUrl = is_array($submittedValues ?? null)
        ? trim(post_string($submittedValues, 'social_' . $platform))
        : '';
    if ($submittedUrl !== '') {
        $displaySocialLinks[$platform] = $submittedUrl;
    }
}
if (!is_array($submittedValues ?? null) && is_string($hub['social_links_json'] ?? null)) {
    $storedSocialLinks = json_decode($hub['social_links_json'], true);
    if (is_array($storedSocialLinks)) {
        $showSocialOnIndex = !array_key_exists('_show_on_index', $storedSocialLinks)
            || (bool) $storedSocialLinks['_show_on_index'];
        foreach ($storedSocialLinks as $platform => $url) {
            if (isset(social_platforms()[$platform]) && is_string($url)) {
                $displaySocialLinks[$platform] = $url;
            }
        }
        if (is_array($submittedValues ?? null)) {
            $showSocialOnIndex = post_string($submittedValues, 'show_social_on_index') === '1';
        }
    }
}
$customSoftwareIconPath = hub_software_image_path($hub['software_icon_path']);
$softwareIconPath = $customSoftwareIconPath
    ?? hub_software_icon_path((string) ($hub['software'] ?? ''));

page_start('Panel właściciela huba');
?>
<main>
    <section class="hero home-hero">
        <span class="hero-kicker">Panel właściciela huba</span>
        <h1>Zarządzaj własnym hubem</h1>
        <p><?= e($hub['name']) ?> · <?= e($hub['protocol']) ?>://<?= e($hub['host']) ?>:<?= (int) $hub['port'] ?></p>
    </section>
    <section class="panel">
        <?php if ($message !== ''): ?><p class="<?= $result === 'online' ? 'success' : 'note' ?>"><?= e($message) ?></p><?php endif; ?>
        <?php if (!empty($error)): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <p><strong>Ostatnie sprawdzenie pingera:</strong>
            <?= $hub['last_ping_at'] === null ? 'Jeszcze nie sprawdzono' : e(utc_datetime($hub['last_ping_at'])) . ' (' . e(date_default_timezone_get()) . ')' ?>
        </p>
        <?php if ($hub['pinger_error']): ?><p class="error">Odpowiedź: <?= e($hub['pinger_error']) ?></p><?php endif; ?>
        <?php if ($hub['status'] === 'pending'): ?><p class="note">Zgłoszenie nadal oczekuje na zatwierdzenie. Wynik pingowania nie publikuje automatycznie huba.</p><?php endif; ?>
        <p class="muted">Szybki pomiar jest wykonywany bezpośrednio przez pinger WWW Hublist.pl. Nie uruchamia aplikacji Pinger Windows ani harmonogramu crona. Dla ochrony huba dostępny jest raz na 5 minut.</p>
        <form method="post" action="hub_ping.php" class="actions">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="hub_id" value="<?= (int) $hub['id'] ?>">
            <input type="hidden" name="return_to" value="owner">
            <button type="submit">Pinguj teraz przez Hublist.pl</button>
        </form>
    </section>
    <section class="panel">
        <h2>Edytuj dane publiczne huba</h2>
        <p class="muted">Możesz zmienić nazwę, adresy i informacje o swoim hubie, w tym dodać publiczne linki do mediów społecznościowych. Do zarządzania wystarczy prywatny kod właściciela — konto użytkownika nie jest wymagane. Opis może mieć do 100 000 znaków, a ikona maksymalnie 2 MB.</p>
        <form method="post" class="grid" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_public_hub">
            <label class="field">Nazwa huba<input name="name" maxlength="150" required value="<?= e((string) ($displayHub['name'] ?? '')) ?>"></label>
            <label class="field">Protokół<select name="protocol" required>
                <?php foreach (HUB_PROTOCOLS as $protocol): ?><option value="<?= e($protocol) ?>" <?= ($displayHub['protocol'] ?? 'ADC') === $protocol ? 'selected' : '' ?>><?= e($protocol) ?></option><?php endforeach; ?>
            </select></label>
            <label class="field">Adres IP lub nazwa hosta<input name="host" maxlength="253" required value="<?= e((string) ($displayHub['host'] ?? '')) ?>"></label>
            <label class="field">Port<input name="port" type="number" min="1" max="65535" value="<?= e((string) ($displayHub['port'] ?? '')) ?>"></label>
            <label class="field">Kraj (kod ISO)<input name="country" maxlength="2" pattern="[A-Za-z]{2}" value="<?= e((string) ($displayHub['country'] ?? '')) ?>"></label>
            <label class="field">Oprogramowanie serwera<input name="software" maxlength="120" value="<?= e((string) ($displayHub['software'] ?? '')) ?>"></label>
            <label class="field full">Dodatkowe protokoły / adresy (maks. 9)<textarea name="additional_endpoints" maxlength="3000"><?= e((string) $displayHub['additional_endpoints']) ?></textarea><small>Jeden adres w wierszu: protokół, host i port.</small></label>
            <label class="field full"><input type="checkbox" name="protocol_probe_enabled" value="1" <?= !empty($displayHub['protocol_probe_enabled']) || (is_array($submittedValues ?? null) && post_string($submittedValues, 'protocol_probe_enabled') === '1') ? 'checked' : '' ?>>
                Zezwalam na okresowe sprawdzanie standardowych portów NMDC/DCHUB, NMDCS, ADC i ADCS przez pingera.
                <small>Pinger wykona ograniczone próby połączeń wyłącznie z tym hubem: port 411 (NMDC), 1411 (NMDCS), 1511 (ADC) oraz 1512 (ADCS). Dodatkowe wpisane adresy i porty również będą sprawdzane. Nie skanuje zakresów portów.</small>
            </label>
            <label class="field full">Opis<textarea name="description" maxlength="100000"><?= e((string) ($displayHub['description'] ?? '')) ?></textarea></label>
            <label class="field full">Strona HTTPS<input name="website" type="url" maxlength="500" value="<?= e((string) ($displayHub['website'] ?? '')) ?>"></label>
            <h3 class="field full">Media społecznościowe</h3>
            <p class="field full muted">Dodaj publiczne linki huba. Zostaw puste pola, których nie używasz. Linki prowadzą do profilu lub kanału; TeamSpeak 3 przyjmuje adres ts3server://.</p>
            <label class="field full"><input type="checkbox" name="show_social_on_index" value="1" <?= $showSocialOnIndex ? 'checked' : '' ?>>
                Pokazuj ikony mediów społecznościowych przy hubie w indeksie
                <small>Ikony platform bez dodanego linku pozostaną nieaktywne.</small>
            </label>
            <?php foreach (social_platforms() as $platform => [$label]): ?>
                <label class="field"><?= e($label) ?> (opcjonalnie)
                    <input name="social_<?= e($platform) ?>" type="text" maxlength="500" placeholder="<?= $platform === 'teamspeak' ? 'ts3server://adres-serwera' : 'https://...' ?>" value="<?= e($displaySocialLinks[$platform] ?? '') ?>">
                </label>
            <?php endforeach; ?>
            <label class="field full">Ikona huba HTTPS<input name="icon_url" type="url" maxlength="500" value="<?= e((string) ($displayHub['icon_url'] ?? '')) ?>"></label>
            <div class="field full">
                <label>Ikona oprogramowania serwera (PNG, JPG, GIF lub WebP; maks. 2 MB)
                    <input name="software_icon" type="file" accept="image/png,image/jpeg,image/gif,image/webp">
                </label>
                <?php if ($softwareIconPath !== null): ?>
                    <span class="software-detail"><img class="software-icon" src="<?= e($softwareIconPath) ?>" alt="" aria-hidden="true"><span>Obecna ikona</span></span>
                    <?php if ($customSoftwareIconPath !== null): ?><label><input type="checkbox" name="remove_software_icon" value="1"> Usuń własną ikonę i użyj ikony domyślnej</label><?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="field full"><button type="submit">Zapisz dane huba</button></div>
        </form>
    </section>
    <p><a href="hub.php?id=<?= (int) $hub['id'] ?>">Wróć do szczegółów huba</a></p>
</main>
<?php page_end(); ?>
