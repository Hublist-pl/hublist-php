<?php
declare(strict_types=1);

require_once __DIR__ . '/common.php';

$rawId = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
$id = filter_var($rawId, FILTER_VALIDATE_INT);
$polishOnly = ($_GET['polish'] ?? null) === '1';
$pdo = db();
enforce_public_global_catalog($polishOnly, $pdo);
if (!$id || $id < 1) {
    http_response_code(404);
    page_start('Nie znaleziono huba');
    echo '<main><section class="panel"><h1>Nie znaleziono huba</h1><p>Podany adres huba jest nieprawidłowy.</p><a href="global_hublist.php">Wróć do katalogu globalnego</a></section></main>';
    page_end();
    exit;
}

$stmt = $pdo->prepare(
    'SELECT h.*,
        (SELECT local.name FROM hubs local
         WHERE local.status=\'approved\' AND local.protocol=h.protocol AND local.host=h.host AND local.port=h.port
         ORDER BY local.id LIMIT 1) AS local_hub_name,
        (SELECT local.description FROM hubs local
         WHERE local.status=\'approved\' AND local.protocol=h.protocol AND local.host=h.host AND local.port=h.port
         ORDER BY local.id LIMIT 1) AS local_hub_description
     FROM global_hubs h WHERE h.id=? LIMIT 1'
);
$stmt->execute([$id]);
$hub = $stmt->fetch();
if (!$hub) {
    http_response_code(404);
    page_start('Nie znaleziono huba');
    echo '<main><section class="panel"><h1>Nie znaleziono huba</h1><p>Hub nie istnieje w katalogu globalnym.</p><a href="global_hublist.php">Wróć do katalogu globalnego</a></section></main>';
    page_end();
    exit;
}
if ($polishOnly && !polish_global_hub_matches($hub)) {
    http_response_code(404);
    page_start('Nie znaleziono huba');
    echo '<main><section class="panel"><h1>Nie znaleziono huba</h1><p>Hub nie należy do polskiej listy.</p><a href="index.php">Wróć na stronę główną</a></section></main>';
    page_end();
    exit;
}

$hub['name'] = hub_display_text((string) $hub['name'], (string) ($hub['local_hub_name'] ?: $hub['host']));
$hubName = $hub['name'] ?? (string) $hub['host'];
$hub['description'] = hub_display_text(
    isset($hub['description']) ? (string) $hub['description'] : null,
    isset($hub['local_hub_description']) ? (string) $hub['local_hub_description'] : null
);
$sourcesStmt = $pdo->prepare(
    'SELECT source_name,feed_url,feed_generated_at,last_seen_at
     FROM global_hub_sources WHERE global_hub_id=? ORDER BY source_name'
);
$sourcesStmt->execute([$id]);
$sources = $sourcesStmt->fetchAll();
$returnUrl = 'global_hublist.php' . ($polishOnly ? '?polish=1' : '');
$hubAddress = hub_address($hub);
$website = is_string($hub['website']) && filter_var($hub['website'], FILTER_VALIDATE_URL)
    && in_array(strtolower((string) parse_url($hub['website'], PHP_URL_SCHEME)), ['http', 'https'], true)
    ? $hub['website']
    : null;
$country = hub_display_text((string) ($hub['country'] ?? '')) ?: 'Nieustalony';

page_start($hubName . ' — szczegóły huba globalnego');
?>
<main>
    <p><a href="<?= e($returnUrl) ?>">← Wróć do <?= $polishOnly ? 'polskich hubów' : 'globalnej listy hubów' ?></a></p>
    <section class="panel">
        <h1><?= e($hubName) ?></h1>
        <p class="muted"><?= e($hub['description'] ?? 'Brak opisu huba.') ?></p>
        <p><?= protocol_badge((string) $hub['protocol']) ?>
            <span class="address"><?= e($hub['host']) ?>:<?= (int) $hub['port'] ?></span>
            — <?= e($hub['remote_status'] ?: 'Brak statusu źródłowego') ?>
        </p>
        <p class="note">Dane pochodzą z zewnętrznych list publicznych i mogą być nieaktualne. Wartości pomiarowe pingera są pokazane oddzielnie od danych przekazanych przez źródło.</p>
    </section>

    <section class="panel">
        <h2>Informacje o hubie</h2>
        <div class="hub-detail-grid">
            <div class="hub-detail"><strong>Adres huba</strong><span class="address"><a href="<?= e($hubAddress) ?>"><?= e($hubAddress) ?></a></span></div>
            <div class="hub-detail"><strong>Kraj według źródła</strong><span><?= e($country) ?></span></div>
            <div class="hub-detail"><strong>Oprogramowanie serwera</strong><span><?= e($hub['software'] ?: 'Niepodane') ?></span></div>
            <div class="hub-detail"><strong>Status źródłowy</strong><span><?= e($hub['remote_status'] ?: 'Brak statusu') ?></span></div>
            <div class="hub-detail"><strong>Kodowanie</strong><span><?= e($hub['encoding'] ?: 'Niepodane') ?></span></div>
            <div class="hub-detail"><strong>ASN</strong><span><?= e($hub['asn'] ?: 'Niepodane') ?></span></div>
            <div class="hub-detail"><strong>Operatorzy według źródła</strong><span><?= $hub['operators'] === null ? 'Niepodano' : number_format((int) $hub['operators'], 0, ',', ' ') ?></span></div>
            <div class="hub-detail"><strong>Boty według źródła</strong><span><?= $hub['bots'] === null ? 'Niepodano' : number_format((int) $hub['bots'], 0, ',', ' ') ?></span></div>
            <div class="hub-detail"><strong>Zainfekowani według źródła</strong><span><?= $hub['infected'] === null ? 'Niepodano' : number_format((int) $hub['infected'], 0, ',', ' ') ?></span></div>
            <div class="hub-detail"><strong>Użytkownicy według źródła</strong><span><?= $hub['online_users'] === null ? 'Niepodano' : number_format((int) $hub['online_users'], 0, ',', ' ') ?></span></div>
            <div class="hub-detail"><strong>Share według źródła</strong><span><?= e(pretty_bytes($hub['shared_bytes'] === null ? null : (int) $hub['shared_bytes'])) ?></span></div>
            <div class="hub-detail"><strong>Niezawodność według źródła</strong><span><?= $hub['reliability'] === null ? 'Niepodano' : e((string) $hub['reliability']) . '%' ?></span></div>
            <div class="hub-detail"><strong>Ocena według źródła</strong><span><?= e($hub['rating'] ?: 'Niepodano') ?></span></div>
            <div class="hub-detail"><strong>Minimalny share</strong><span><?= e(pretty_bytes($hub['minshare_bytes'] === null ? null : (int) $hub['minshare_bytes'])) ?></span></div>
            <div class="hub-detail"><strong>Minimalna liczba slotów</strong><span><?= $hub['minslots'] === null ? 'Niepodano' : (int) $hub['minslots'] ?></span></div>
            <div class="hub-detail"><strong>Limity hubów / użytkowników</strong><span><?= $hub['maxhubs'] === null ? '—' : (int) $hub['maxhubs'] ?> / <?= $hub['maxusers'] === null ? '—' : number_format((int) $hub['maxusers'], 0, ',', ' ') ?></span></div>
            <?php if ($website !== null): ?>
                <div class="hub-detail"><strong>Strona huba</strong><span><a href="<?= e($website) ?>" target="_blank" rel="noopener noreferrer"><?= e($website) ?></a></span></div>
            <?php endif; ?>
            <?php if ($hub['contact_email']): ?>
                <div class="hub-detail"><strong>Kontakt</strong><span><?= e($hub['contact_email']) ?></span></div>
            <?php endif; ?>
            <?php if ($hub['failover_host']): ?>
                <div class="hub-detail"><strong>Adres zapasowy</strong><span class="address"><?= e($hub['failover_host']) ?><?= $hub['failover_port'] === null ? '' : ':' . (int) $hub['failover_port'] ?></span></div>
            <?php endif; ?>
        </div>
    </section>

    <section class="panel">
        <h2>Pomiary i aktualność danych</h2>
        <div class="hub-detail-grid">
            <div class="hub-detail"><strong>Status pingera</strong><span><?= e($hub['pinger_status'] ?: 'Nie sprawdzono') ?></span></div>
            <div class="hub-detail"><strong>Ping</strong><span><?= $hub['ping_ms'] === null ? 'Brak danych' : (int) $hub['ping_ms'] . ' ms' ?></span></div>
            <div class="hub-detail"><strong>Ostatnie sprawdzenie pingera</strong><span><?= e($hub['last_ping_at'] ? utc_datetime($hub['last_ping_at']) : 'Brak danych') ?></span></div>
            <div class="hub-detail"><strong>Ostatni odczyt użytkowników przez pinger</strong><span><?= $hub['measured_online_users'] === null ? 'Brak danych' : number_format((int) $hub['measured_online_users'], 0, ',', ' ') ?></span></div>
            <div class="hub-detail"><strong>Ostatni odczyt share przez pinger</strong><span><?= e(pretty_bytes($hub['measured_shared_bytes'] === null ? null : (int) $hub['measured_shared_bytes'])) ?></span></div>
            <div class="hub-detail"><strong>Kraj według pomiaru pingera</strong><span><?= e($hub['measured_country'] ?: 'Brak danych') ?></span></div>
            <div class="hub-detail"><strong>Ostatnia synchronizacja wpisu</strong><span><?= e(utc_datetime($hub['last_seen_at'])) ?></span></div>
            <?php if ($hub['pinger_error']): ?>
                <div class="hub-detail full"><strong>Ostatni błąd pingera</strong><span><?= e($hub['pinger_error']) ?></span></div>
            <?php endif; ?>
        </div>
    </section>

    <section class="panel">
        <h2>Źródła wpisu</h2>
        <?php if ($sources === []): ?>
            <p class="muted">Brak zapisanych źródeł dla tego wpisu.</p>
        <?php else: ?>
            <div class="hub-detail-grid">
                <?php foreach ($sources as $source): ?>
                    <div class="hub-detail">
                        <strong><?= e($source['source_name']) ?></strong>
                        <span>
                            <?php if (filter_var($source['feed_url'], FILTER_VALIDATE_URL)
                                && in_array(strtolower((string) parse_url($source['feed_url'], PHP_URL_SCHEME)), ['http', 'https'], true)): ?>
                                <a href="<?= e($source['feed_url']) ?>" target="_blank" rel="noopener noreferrer">Otwórz listę źródłową</a><br>
                            <?php endif; ?>
                            <?php if ($source['feed_generated_at']): ?>
                                <?php
                                $generatedTimestamp = strtotime($source['feed_generated_at'] . ' UTC');
                                $sourceIsStale = $generatedTimestamp !== false && $generatedTimestamp < time() - 7 * 86400;
                                ?>
                                <small class="<?= $sourceIsStale ? 'wait' : 'muted' ?>">
                                    <?= $sourceIsStale ? 'Dane źródła mogą być nieaktualne' : 'Dane źródła' ?>: <?= e(utc_datetime($source['feed_generated_at'])) ?>
                                </small>
                            <?php endif; ?>
                            <small>Wpis widziany: <?= e(utc_datetime($source['last_seen_at'])) ?></small>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
<?php page_end(); ?>
