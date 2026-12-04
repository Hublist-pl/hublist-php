<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
track_visitor_request();
$pdo = db();
$siteSettings = site_settings($pdo);
$stats = $pdo->query(
    "SELECT SUM(status='approved') AS total,
        SUM(status='approved' AND pinger_status='online') AS online,
        SUM(status='approved' AND tls_cert_valid=1) AS secure,
        SUM(status='pending') AS pending
     FROM hubs"
)->fetch();
$utc = new DateTimeZone('UTC');
$visitorDayStart = (new DateTimeImmutable('today'))->setTimezone($utc)->format('Y-m-d H:i:s');
$visitorDayEnd = (new DateTimeImmutable('tomorrow'))->setTimezone($utc)->format('Y-m-d H:i:s');
$uniqueVisitorsStmt = $pdo->prepare(
    'SELECT COUNT(DISTINCT ip_address) FROM visitor_history WHERE visited_at>=? AND visited_at<?'
);
$uniqueVisitorsStmt->execute([$visitorDayStart, $visitorDayEnd]);
$uniqueVisitorsToday = (int) $uniqueVisitorsStmt->fetchColumn();
$pageViewsStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM visitor_history WHERE visited_at>=? AND visited_at<?'
);
$pageViewsStmt->execute([$visitorDayStart, $visitorDayEnd]);
$pageViewsToday = (int) $pageViewsStmt->fetchColumn();
$registeredMembers = (int) $pdo->query(
    "SELECT COUNT(*) FROM users WHERE status='approved'"
)->fetchColumn();
$visitorsOnline = (int) $pdo->query(
    'SELECT COUNT(*) FROM visitor_sessions WHERE last_seen >= UTC_TIMESTAMP() - INTERVAL 5 MINUTE'
)->fetchColumn();
$approved = $pdo->query(
    "SELECT h.*,
        (SELECT GROUP_CONCAT(DISTINCT e.protocol ORDER BY e.protocol SEPARATOR ',')
         FROM hub_endpoints e WHERE e.hub_id=h.id) AS supported_protocols
     FROM hubs h WHERE h.status='approved'
     ORDER BY h.verified_at DESC,h.created_at DESC,h.id DESC LIMIT 50"
)->fetchAll();
$knownShares = observed_hub_known_shares($pdo, $approved);
$pendingHubs = [];
if (admin_logged_in()) {
    $pendingHubs = $pdo->query(
        "SELECT id,name,host,port,protocol,created_at
         FROM hubs WHERE status='pending'
         ORDER BY created_at DESC,id DESC LIMIT 50"
    )->fetchAll();
}
$tlsEndpointChecks = [];
if ($approved !== []) {
    $approvedHubIds = array_map(static fn(array $hub): int => (int) $hub['id'], $approved);
    $placeholders = implode(',', array_fill(0, count($approvedHubIds), '?'));
    $tlsEndpointStmt = $pdo->prepare(
        "SELECT e.hub_id,e.protocol,c.tls_cert_valid,c.tls_cert_expires,
                c.tls_fingerprint,h.tls_trusted_fingerprint
         FROM hub_endpoints e
         JOIN hubs h ON h.id=e.hub_id
         LEFT JOIN hub_endpoint_checks c
           ON c.hub_id=e.hub_id AND c.protocol=e.protocol AND c.host=e.host AND c.port=e.port
         WHERE e.hub_id IN ($placeholders) AND e.protocol IN ('ADCS','NMDCS')"
    );
    $tlsEndpointStmt->execute($approvedHubIds);
    foreach ($tlsEndpointStmt->fetchAll() as $endpointCheck) {
        $tlsEndpointChecks[(int) $endpointCheck['hub_id']][$endpointCheck['protocol']][] = $endpointCheck;
    }
}
$tlsCertificateIsCurrent = static function ($valid, $expires, $fingerprint, $trustedFingerprint): bool {
    if (!is_string($expires) || $expires === '') {
        return false;
    }
    $expiryTimestamp = strtotime($expires . ' UTC');
    if ($expiryTimestamp === false || $expiryTimestamp <= time()) {
        return false;
    }

    $fingerprint = strtolower((string) $fingerprint);
    $trustedFingerprint = strtolower((string) $trustedFingerprint);
    $manuallyTrusted = preg_match('/^[a-f0-9]{64}$/', $fingerprint) === 1
        && hash_equals($fingerprint, $trustedFingerprint);
    return (int) $valid === 1 || $manuallyTrusted;
};
$tlsCertificateStatus = static function ($valid, $expires, $fingerprint, $trustedFingerprint) use ($tlsCertificateIsCurrent): ?bool {
    if ($expires === null && $fingerprint === null && $valid === null) {
        return null;
    }

    return $tlsCertificateIsCurrent($valid, $expires, $fingerprint, $trustedFingerprint);
};
$recentPingedHubs = $pdo->query(
    "SELECT h.name,h.protocol,h.host,h.port,h.country,h.submission_source,
            NULL AS last_ping_source,h.created_at AS activity_at,h.last_ping_at,
            CASE WHEN p.id IS NULL THEN NULL WHEN p.is_online=1 THEN 'online' ELSE 'offline' END AS measured_status,
            p.is_online AS measured_is_online,p.online_users AS measured_online_users,
            p.shared_bytes AS measured_shared_bytes,p.operators_online AS measured_operators_online,
            p.ping_ms AS measured_ping_ms
     FROM hubs h
     LEFT JOIN ping_history p ON p.id=(
         SELECT latest.id FROM ping_history latest
         WHERE latest.hub_id=h.id
         ORDER BY latest.checked_at DESC,latest.id DESC LIMIT 1
     )
     WHERE h.status IN ('pending','approved')
       AND h.submission_source='reg'
       AND h.created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
       AND NOT EXISTS (
           SELECT 1
           FROM hubs newer
           WHERE newer.status IN ('pending','approved')
             AND newer.submission_source='reg'
             AND newer.created_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
             AND LOWER(TRIM(TRAILING '.' FROM TRIM(newer.host)))
                 =LOWER(TRIM(TRAILING '.' FROM TRIM(h.host)))
             AND newer.port=h.port
             AND (
                 newer.created_at > h.created_at
                 OR (newer.created_at = h.created_at AND newer.id > h.id)
             )
       )
     ORDER BY h.created_at DESC,h.id DESC LIMIT 10"
)->fetchAll();
$recentAdminPings = $pdo->query(
    "SELECT COALESCE(NULLIF(hub_name,''),host) AS name,protocol,host,port,
            NULL AS country,NULL AS submission_source,'admin_quick' AS last_ping_source,
            checked_at AS activity_at,checked_at AS last_ping_at,ping_status AS measured_status,
            CASE WHEN ping_status='online' THEN 1 WHEN ping_status='offline' THEN 0 ELSE NULL END AS measured_is_online,
            online_users AS measured_online_users,shared_bytes AS measured_shared_bytes,
            operators_online AS measured_operators_online,ping_ms AS measured_ping_ms
     FROM admin_quick_ping_events current_ping
     WHERE current_ping.checked_at >= UTC_TIMESTAMP() - INTERVAL 3 MINUTE
       AND NOT EXISTS (
           SELECT 1 FROM admin_quick_ping_events newer
           WHERE LOWER(TRIM(TRAILING '.' FROM TRIM(newer.host)))
                 =LOWER(TRIM(TRAILING '.' FROM TRIM(current_ping.host)))
             AND newer.port=current_ping.port
             AND (
                 newer.checked_at > current_ping.checked_at
                 OR (newer.checked_at = current_ping.checked_at AND newer.id > current_ping.id)
             )
       )
     ORDER BY current_ping.checked_at DESC,current_ping.id DESC LIMIT 5"
)->fetchAll();
$recentWebsitePings = $pdo->query(
    "SELECT COALESCE(NULLIF(hub_name,''),host) AS name,protocol,host,port,
            NULL AS country,NULL AS submission_source,'website_quick' AS last_ping_source,
            checked_at AS activity_at,checked_at AS last_ping_at,ping_status AS measured_status,
            CASE WHEN ping_status='online' THEN 1 WHEN ping_status='offline' THEN 0 ELSE NULL END AS measured_is_online,
            online_users AS measured_online_users,shared_bytes AS measured_shared_bytes,
            operators_online AS measured_operators_online,ping_ms AS measured_ping_ms
     FROM website_quick_ping_events current_ping
     WHERE current_ping.checked_at >= UTC_TIMESTAMP() - INTERVAL 3 MINUTE
       AND NOT EXISTS (
           SELECT 1 FROM website_quick_ping_events newer
           WHERE LOWER(TRIM(TRAILING '.' FROM TRIM(newer.host)))
                 =LOWER(TRIM(TRAILING '.' FROM TRIM(current_ping.host)))
             AND newer.port=current_ping.port
             AND (
                 newer.checked_at > current_ping.checked_at
                 OR (newer.checked_at = current_ping.checked_at AND newer.id > current_ping.id)
             )
       )
     ORDER BY current_ping.checked_at DESC,current_ping.id DESC LIMIT 5"
)->fetchAll();
$recentByEndpoint = [];
foreach (array_merge($recentPingedHubs, $recentAdminPings, $recentWebsitePings) as $recentHub) {
    $endpointKey = strtolower(rtrim(trim((string) $recentHub['host']), '.')) . ':' . (int) $recentHub['port'];
    $existing = $recentByEndpoint[$endpointKey] ?? null;
    if (!is_array($existing) || strcmp((string) $recentHub['activity_at'], (string) $existing['activity_at']) > 0) {
        $recentByEndpoint[$endpointKey] = $recentHub;
    }
}
$recentPingedHubs = array_values($recentByEndpoint);
usort($recentPingedHubs, static fn(array $left, array $right): int =>
    strcmp((string) $right['activity_at'], (string) $left['activity_at'])
);
$recentPingedHubs = array_slice($recentPingedHubs, 0, 5);

$homeStats = [
    'total' => (int) ($stats['total'] ?? 0),
    'online' => (int) ($stats['online'] ?? 0),
    'secure' => (int) ($stats['secure'] ?? 0),
    'pending' => (int) ($stats['pending'] ?? 0),
    'unique_visitors' => $uniqueVisitorsToday,
    'active_visitors' => $visitorsOnline,
    'page_views' => $pageViewsToday,
    'registered_members' => $registeredMembers,
];

page_start('Polska hublista Direct Connect');
?>
<style>
    .home-page-main .home-main .home-approved-table{min-width:0;width:100%;table-layout:fixed;font-size:.84rem}
    .home-page-main .home-main .home-approved-table th,
    .home-page-main .home-main .home-approved-table td{padding:8px;overflow-wrap:anywhere}
    .home-page-main .home-main .home-approved-table th:nth-child(1){width:30%}
    .home-page-main .home-main .home-approved-table th:nth-child(2){width:10%}
    .home-page-main .home-main .home-approved-table th:nth-child(3){width:24%}
    .home-page-main .home-main .home-approved-table th:nth-child(4){width:10%}
    .home-page-main .home-main .home-approved-table th:nth-child(5){width:10%}
    .home-page-main .home-main .home-approved-table th:nth-child(6){width:16%}
    .home-page-main .hub-icon-links{display:flex;align-items:center;justify-content:flex-start;gap:2px;white-space:nowrap;flex-wrap:nowrap;margin:0 0 5px;padding:0}
    .home-page-main .hub-icon-links nav{margin:0;padding:0}
    .home-page-main .home-approved-table td:first-child>.hub-icon-links{display:flex}
    .home-page-main .home-approved-table td:nth-child(6)>.hub-icon-links{display:contents}
    .home-page-main .home-approved-table td:nth-child(6)>.hub-icon-links nav{display:none}
    .home-page-main .hub-view-links{gap:2px}
    .home-page-main .hub-view-links a{display:inline-grid;place-items:center;width:20px;height:20px;border:1px solid transparent;border-radius:6px;background:transparent;color:inherit;text-decoration:none}
    .home-page-main .hub-view-links a:hover{filter:brightness(.94);transform:translateY(-1px)}
    .home-page-main .hub-view-links a:hover{background:rgba(127,127,127,.1)}
    .home-page-main .hub-view-links svg{display:block;width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
    .home-page-main .hub-social-links{display:flex;align-items:center;gap:5px;flex-wrap:wrap}
    .home-page-main .hub-social-links a,
    .home-page-main .hub-social-links span{display:inline-grid;place-items:center;width:18px;height:18px;border:1px solid transparent;border-radius:6px;color:inherit}
    .home-page-main .hub-social-links a{text-decoration:none}
    .home-page-main .hub-social-links a:hover{background:rgba(127,127,127,.1)}
    .home-page-main .hub-social-links span{opacity:.35}
    .home-page-main .hub-social-links svg{display:block;width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
    .home-page-main .hub-social-links{display:none}
    .home-page-main .home-approved-table td{vertical-align:top}
    .home-protocol-list{display:grid;justify-items:start;gap:5px}
    .home-protocol-row{display:flex;align-items:center;flex-wrap:wrap;gap:4px}
    .home-page-main .home-main .home-approved-table .protocol-icon{margin:0}
    .home-page-main .home-tls-status{display:inline-block;font-size:.227rem;line-height:1.25}
    .home-page-main .home-tls-status.is-current{color:var(--green);font-weight:700}
    .home-page-main .home-tls-status.is-unverified{color:var(--red);font-weight:700}
    .home-page-main .home-tls-status.is-unchecked{color:var(--muted)}
    .home-protocol-encryption{color:var(--muted);font-size:.68rem;line-height:1.25}
    .home-page-main .hub-status-details{display:block;font-size:.68rem;line-height:1.35;margin-top:4px;overflow-wrap:anywhere}
    .home-page-main .home-pending-hubs{border-color:#efb4b4}
    .home-page-main .home-pending-hubs h2,
    .home-page-main .home-pending-hubs .pending-hub-name,
    .home-page-main .home-pending-hubs .pending-hub-status{color:#b42318}
    .home-page-main .pending-hub-status{font-weight:700}
    .home-page-main .pending-hub-row{border-bottom:1px solid #f1d4d4;padding:9px 0}
    .home-page-main .pending-hub-row:last-child{border-bottom:0}
</style>
<main class="home-page-main">
    <div class="home-nuke-layout">
    <aside class="home-sidebar">
        <section class="panel nuke-menu-panel">
            <h2>Menu portalu</h2>
            <nav class="nuke-sidebar-menu" aria-label="Menu portalu">
                <?php foreach (navigation_items() as $item): if ($item['menu_group'] === 'connect' || $item['item_type'] === 'copy') continue; ?>
                    <a href="<?= e($item['url']) ?>"><?= e($item['label']) ?></a>
                <?php endforeach; ?>
            </nav>
        </section>
        <section class="panel">
            <h2>Najnowsze zgłoszenia</h2>
            <p class="muted">Pokazujemy zgłoszenia z serwera REG przez 24 godziny oraz szybkie pingi WWW i administratora przez 3 minuty. Oczekujące zgłoszenia REG pozostają do decyzji moderatora; pomiary pingera Windows nie tworzą wpisów w tej sekcji. Przy każdym wpisie widać ostatni status i dostępne statystyki: liczbę użytkowników, udostępnione dane, operatorów i czas odpowiedzi. Niektóre statystyki mogą pochodzić ze starszego pomiaru. Ten sam host i port pokazujemy tylko raz. Po upływie podanego czasu wpis znika z tej sekcji, ale hub pozostaje w katalogu lub kolejce moderacji.</p>
            <?php if ($recentPingedHubs === []): ?><p class="empty">Brak zgłoszeń REG z ostatnich 24 godzin ani szybkich pingów z ostatnich 3 minut.</p><?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>Hub</th><th>Kraj</th><th>Adres</th><th>Protokół</th><th>Użytkownicy</th><th>Udostępnione dane</th><th>Operatorzy</th><th>Odpowiedź</th><th>Czas wpisu/pingu</th><th>Status</th></tr></thead>
                    <tbody><?php foreach ($recentPingedHubs as $item): ?><tr>
                        <td><?= e($item['name']) ?></td>
                        <td><?= e($item['country'] ?: 'Nieustalony') ?></td>
                        <td class="address"><?= e($item['host']) ?>:<?= (int) $item['port'] ?></td>
                        <td><span class="proto"><?= e($item['protocol']) ?></span></td>
                        <td><?= $item['measured_online_users'] === null ? '—' : number_format((int) $item['measured_online_users'], 0, ',', ' ') ?></td>
                        <td><?= e(pretty_bytes($item['measured_shared_bytes'] === null ? null : (int) $item['measured_shared_bytes'])) ?></td>
                        <td><?= $item['measured_operators_online'] === null ? '—' : number_format((int) $item['measured_operators_online'], 0, ',', ' ') ?></td>
                        <td><?= $item['measured_ping_ms'] === null ? '—' : (int) $item['measured_ping_ms'] . ' ms' ?></td>
                        <td><?= e(utc_datetime($item['activity_at'])) ?></td>
                        <td><?php if ($item['measured_status'] === 'online'): ?><span class="home-hub-status is-online">Działa</span>
                            <?php elseif ($item['measured_status'] === 'offline'): ?><span class="home-hub-status is-offline">Nie działa</span>
                            <?php else: ?><?= e(ping_status_text($item['measured_status'] === null ? null : (string) $item['measured_status'])) ?><?php endif; ?></td>
                    </tr><?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
            <p><a href="add_hub.php">Zgłoś hub do weryfikacji →</a></p>
        </section>
        <section class="panel nuke-stats-panel">
            <h2>Statystyki</h2>
            <div class="cards nuke-home-stats" aria-label="Statystyki listy">
                <div class="card"><strong><?= number_format($homeStats['total'], 0, ',', ' ') ?></strong><span class="muted">zatwierdzonych hubów</span></div>
                <div class="card"><strong class="ok"><?= number_format($homeStats['online'], 0, ',', ' ') ?></strong><span class="muted">ostatnio dostępnych</span></div>
                <div class="card"><strong style="color:#ffeb00"><?= number_format($homeStats['secure'], 0, ',', ' ') ?></strong><span class="muted">zatwierdzonych z poprawnym certyfikatem TLS</span></div>
                <div class="card"><strong><?= number_format($homeStats['pending'], 0, ',', ' ') ?></strong><span class="muted">zgłoszeń oczekujących</span></div>
                <div class="card"><strong><?= number_format($homeStats['unique_visitors'], 0, ',', ' ') ?></strong><span class="muted">unikatowych adresów IP dziś</span></div>
                <div class="card"><strong><?= number_format($homeStats['active_visitors'], 0, ',', ' ') ?></strong><span class="muted">aktywnych gości (ostatnie 5 min)</span></div>
                <div class="card"><strong><?= number_format($homeStats['page_views'], 0, ',', ' ') ?></strong><span class="muted">odsłon dziś</span></div>
                <div class="card"><strong><?= number_format($homeStats['registered_members'], 0, ',', ' ') ?></strong><span class="muted">zarejestrowanych użytkowników</span></div>
            </div>
        </section>
        <section class="panel">
            <h2>Lista hubów dla klientów Direct Connect</h2>
            <p>Dodaj adres listy hubów do ustawień swojego klienta DC. Lista zawiera wyłącznie zatwierdzone huby.</p>
            <p><strong>XML:</strong> <a href="hublist.xml"><code><?= e(site_base_url() . '/hublist.xml') ?></code></a></p>
            <p><strong>XML BZip2:</strong> <a href="hublist.xml.bz2"><code><?= e(site_base_url() . '/hublist.xml.bz2') ?></code></a></p>
            <div class="actions">
                <a class="button" href="feed.php?format=xml">Pobierz XML</a>
                <a class="button secondary" href="feed.php?format=bz2">Pobierz XML BZip2</a>
            </div>
            <h3>Serwer REG Hublist.pl</h3>
            <p>Automatyczne zgłoszenia hubów z programów obsługujących rejestrację REG można kierować na adres <code>reg.hublist.pl</code>, port <code>2501/TCP</code>. Zgłoszenie trafia do moderacji i wymaga zatwierdzenia, zanim hub pojawi się w katalogu.</p>
            <p class="muted">Serwer REG musi być uruchomiony, a port TCP 2501 przekierowany i dozwolony w zaporze na komputerze obsługującym serwer.</p>
        </section>
    </aside>
    <div class="home-main">
    <section class="panel home-approved-panel">
        <h2>Zweryfikowane huby</h2>
        <p class="muted">Najnowsze zatwierdzone huby — maksymalnie 50 pozycji.</p>
        <?php if ($approved === []): ?><p class="empty">Brak zweryfikowanych hubów.</p><?php else: ?>
            <div class="table-wrap home-approved-table-wrap"><table class="home-approved-table">
                <thead><tr><th>Hub</th><th>Protokół</th><th>Host huba</th><th>Użytkownicy</th><th>Share</th><th>Status</th></tr></thead>
                <tbody><?php foreach ($approved as $hub):
                    $online = $hub['pinger_status'] === 'online';
                    $protocols = array_filter(explode(',', (string) ($hub['supported_protocols'] ?: $hub['protocol'])));
                    $hubAddress = strtolower((string) $hub['protocol']) . '://' . $hub['host'] . ':' . (int) $hub['port'];
                    $displayName = hub_display_text($hub['name'], $hub['host']);
                    ?>
                    <tr>
                        <td>
                            <?php
                            $hubSocialLinks = [];
                            $showSocialOnIndex = true;
                            if (is_string($hub['social_links_json'] ?? null)) {
                                $decodedSocialLinks = json_decode($hub['social_links_json'], true);
                                if (is_array($decodedSocialLinks)) {
                                    $showSocialOnIndex = !array_key_exists('_show_on_index', $decodedSocialLinks)
                                        || (bool) $decodedSocialLinks['_show_on_index'];
                                    foreach (social_platforms() as $platform => [, , $domain]) {
                                        $socialUrl = $decodedSocialLinks[$platform] ?? null;
                                        if (is_string($socialUrl) && valid_social_profile_url($socialUrl, $domain)) {
                                            $hubSocialLinks[$platform] = $socialUrl;
                                        }
                                    }
                                }
                            }
                            ?>
                            <div class="hub-icon-links" aria-label="Skróty huba: <?= e($hub['name']) ?>">
                            <nav class="hub-view-links" aria-label="Sekcje detali: <?= e($hub['name']) ?>">
                                <?php foreach ([
                                    ['info', 'Informacje'],
                                    ['ping', 'Pomiary pingera'],
                                    ['users', 'Użytkownicy'],
                                    ['stats', 'Statystyki huba'],
                                    ['reviews', 'Oceny i komentarze'],
                                ] as [$view, $label]): ?>
                                    <a href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=<?= e($view) ?>" title="<?= e($label) ?>" aria-label="<?= e($label) ?>">
                                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                            <?php if ($view === 'info'): ?>
                                                <circle cx="12" cy="12" r="9"></circle><path d="M12 11v5m0-8h.01"></path>
                                            <?php elseif ($view === 'ping'): ?>
                                                <path d="M3 12h4l3-8 4 16 3-8h4"></path>
                                            <?php elseif ($view === 'users'): ?>
                                                <path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="10" cy="7" r="4"></circle><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"></path>
                                            <?php elseif ($view === 'stats'): ?>
                                                <path d="M4 20V10m5 10V4m5 16v-7m5 7V7m3 13H2"></path>
                                            <?php else: ?>
                                                <path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8v.5z"></path>
                                            <?php endif; ?>
                                        </svg>
                                    </a>
                                <?php endforeach; ?>
                            </nav>
                            <nav class="hub-social-links" aria-label="Media społecznościowe: <?= e($hub['name']) ?>">
                                <?php foreach (social_platforms() as $platform => [$label]): ?>
                                    <?php $socialUrl = $hubSocialLinks[$platform] ?? null; ?>
                                    <?php if ($socialUrl !== null): ?>
                                        <a href="<?= e($socialUrl) ?>" title="<?= e($label) ?>" aria-label="<?= e($label) ?>" target="_blank" rel="noopener noreferrer">
                                    <?php else: ?>
                                        <span title="<?= e($label) ?> — niepodłączone" aria-label="<?= e($label) ?> — niepodłączone" aria-disabled="true">
                                    <?php endif; ?>
                                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                            <?php if ($platform === 'github'): ?>
                                                <path d="M9 19c-4.3 1.4-4.3-2.5-6-3m12 6v-3.9a3.4 3.4 0 0 0-.9-2.7c3-.3 6.1-1.5 6.1-6.7a5.2 5.2 0 0 0-1.4-3.6 4.8 4.8 0 0 0-.1-3.6S17.5 1.2 15 3a13.4 13.4 0 0 0-7 0C5.5 1.2 4.3 1.5 4.3 1.5a4.8 4.8 0 0 0-.1 3.6 5.2 5.2 0 0 0-1.4 3.6c0 5.2 3.1 6.4 6.1 6.7a3.4 3.4 0 0 0-.9 2.7V22"></path>
                                            <?php elseif ($platform === 'facebook'): ?>
                                                <path d="M14 8h3V4h-3a5 5 0 0 0-5 5v3H6v4h3v6h4v-6h3l1-4h-4V9a1 1 0 0 1 1-1z"></path>
                                            <?php elseif ($platform === 'instagram'): ?>
                                                <rect x="3" y="3" width="18" height="18" rx="5"></rect><circle cx="12" cy="12" r="4"></circle><path d="M17.5 6.5h.01"></path>
                                            <?php elseif ($platform === 'youtube'): ?>
                                                <rect x="2" y="5" width="20" height="14" rx="4"></rect><path d="m10 9 5 3-5 3z"></path>
                                            <?php elseif ($platform === 'linkedin'): ?>
                                                <path d="M6 9v12M6 4v.01M11 21v-7a4 4 0 0 1 8 0v7M11 11v10"></path>
                                            <?php elseif ($platform === 'vk'): ?>
                                                <path d="M3 7h4c1 5 3 7 4 7V7h4v4c1 0 3-2 4-4h4c-1 3-3 5-5 6 2 1 4 3 5 5h-4c-1-2-2-3-4-3v3h-2c-5 0-9-4-10-11z"></path>
                                            <?php elseif ($platform === 'ok'): ?>
                                                <circle cx="12" cy="7" r="4"></circle><path d="m8 15 4 2 4-2M12 17v4m-6-9 6 2 6-2"></path>
                                            <?php elseif ($platform === 'telegram'): ?>
                                                <path d="m22 2-7 20-4-9-9-4z"></path><path d="M22 2 11 13"></path>
                                            <?php elseif ($platform === 'viber'): ?>
                                                <path d="M5 4h14a3 3 0 0 1 3 3v9a3 3 0 0 1-3 3h-5l-5 3v-3H5a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3z"></path><path d="M8 8c1 4 3 6 7 8m-1-8c1 0 2 1 2 2m-2-5c3 0 5 2 5 5"></path>
                                            <?php elseif ($platform === 'wykop'): ?>
                                                <path d="m3 5 4 14 5-9 5 9 4-14m-12 0 3 7 3-7"></path>
                                            <?php elseif ($platform === 'gg'): ?>
                                                <path d="M4 5h16v11H9l-5 4z"></path><path d="M8 9v3m4-3v3m4-3v3"></path>
                                            <?php elseif ($platform === 'onet'): ?>
                                                <circle cx="12" cy="12" r="9"></circle><path d="M8 12h8"></path>
                                            <?php elseif ($platform === 'wp'): ?>
                                                <circle cx="12" cy="12" r="9"></circle><path d="m6 8 2 8 3-5 3 5 4-8"></path>
                                            <?php elseif ($platform === 'polczat'): ?>
                                                <path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8v.5z"></path><path d="M8 12h8"></path>
                                            <?php elseif ($platform === 'kik'): ?>
                                                <path d="M5 3v18m0-8 9-7m-9 7 10 7"></path>
                                            <?php elseif ($platform === 'discord'): ?>
                                                <path d="M7 7c3-2 7-2 10 0l2 10c-4 3-10 3-14 0L7 7z"></path><path d="M9 12h.01M15 12h.01M8 17l-2-2m10 2 2-2"></path>
                                            <?php elseif ($platform === 'teamspeak'): ?>
                                                <path d="M4 13v-2a8 8 0 0 1 16 0v2"></path><rect x="3" y="12" width="4" height="7" rx="2"></rect><rect x="17" y="12" width="4" height="7" rx="2"></rect><path d="M17 19a5 5 0 0 1-5 3h-2"></path>
                                            <?php elseif ($platform === 'tiktok'): ?>
                                                <path d="M14 4v11a4 4 0 1 1-4-4"></path><path d="M14 4c1 3 3 5 6 5"></path>
                                            <?php elseif ($platform === 'wikipedia'): ?>
                                                <path d="M3 5h4l5 14 5-14h4"></path><path d="m8 5 4 11 4-11"></path>
                                            <?php elseif ($platform === 'sourceforge'): ?>
                                                <path d="M4 20V4h16M4 12h10M4 8h7"></path><circle cx="17" cy="16" r="3"></circle>
                                            <?php else: ?>
                                                <path d="M4 4h12a4 4 0 0 1 4 4v6a4 4 0 0 1-4 4h-5l-5 3v-3a4 4 0 0 1-4-4V8a4 4 0 0 1 2-4z"></path><path d="M15 8v6m4-6v6"></path>
                                            <?php endif; ?>
                                        </svg>
                                    <?= $socialUrl !== null ? '</a>' : '</span>' ?>
                                <?php endforeach; ?>
                            </nav>
                            </div>
                            <?php if ($hub['icon_url']): ?><img src="<?= e($hub['icon_url']) ?>" alt="" width="32" height="32" loading="lazy" referrerpolicy="no-referrer"><?php endif; ?>
                            <strong><a class="hub-name" href="hub.php?id=<?= (int) $hub['id'] ?>"><?= e($displayName) ?></a></strong>
                        </td>
                        <td><div class="home-protocol-list"><?php foreach ($protocols as $protocol):
                            $normalizedProtocol = strtoupper(trim($protocol));
                            $encryptedProtocol = in_array($normalizedProtocol, ['ADCS', 'NMDCS'], true);
                            ?>
                            <div class="home-protocol-row">
                                <?= protocol_badge($normalizedProtocol) ?>
                            <?php if ($encryptedProtocol):
                                if ($normalizedProtocol === strtoupper((string) $hub['protocol'])) {
                                    $certificateStatus = $tlsCertificateStatus(
                                        $hub['tls_cert_valid'] ?? null,
                                        $hub['tls_cert_expires'] ?? null,
                                        $hub['tls_fingerprint'] ?? null,
                                        $hub['tls_trusted_fingerprint'] ?? null
                                    );
                                } else {
                                    $certificateStatus = null;
                                    foreach ($tlsEndpointChecks[(int) $hub['id']][$normalizedProtocol] ?? [] as $endpointCheck) {
                                        $endpointStatus = $tlsCertificateStatus(
                                            $endpointCheck['tls_cert_valid'] ?? null,
                                            $endpointCheck['tls_cert_expires'] ?? null,
                                            $endpointCheck['tls_fingerprint'] ?? null,
                                            $endpointCheck['tls_trusted_fingerprint'] ?? null
                                        );
                                        if ($endpointStatus === true) {
                                            $certificateStatus = true;
                                            break;
                                        }
                                        if ($endpointStatus === false) {
                                            $certificateStatus = false;
                                        }
                                    }
                                }
                                ?>
                                <small class="home-tls-status <?= $certificateStatus === true ? 'is-current' : ($certificateStatus === false ? 'is-unverified' : 'is-unchecked') ?>">
                                    <?= $certificateStatus === true
                                        ? 'Certyfikat zaufany i aktualny'
                                        : ($certificateStatus === false ? 'Certyfikat nieaktualny lub niezweryfikowany' : 'Nie sprawdzono certyfikatu') ?>
                                </small>
                            <?php else: ?>
                                <small class="home-protocol-encryption">bez szyfrowania</small>
                            <?php endif; ?>
                            </div>
                        <?php endforeach; ?></div></td>
                        <td><a class="address" href="<?= e($hubAddress) ?>"><?= e($hub['host']) ?>:<?= (int) $hub['port'] ?></a></td>
                        <td><?= $hub['online_users'] === null ? '—' : number_format((int) $hub['online_users'], 0, ',', ' ') ?></td>
                        <td><?php
                            $knownShare = $knownShares[observed_hub_endpoint_key($hub)] ?? null;
                            if ($hub['shared_bytes'] === null && $hub['pinger_status'] === 'online' && $knownShare !== null):
                        ?><span title="Suma odczytanych udziałów; dane mogą pochodzić z różnych chwil. Snapshot: <?= e(utc_datetime($knownShare['observed_at'])) ?>"><?= e(observed_hub_known_share_text($knownShare)) ?></span><?php
                            else:
                                echo e(pretty_bytes($hub['shared_bytes'] === null ? null : (int) $hub['shared_bytes']));
                            endif;
                        ?></td>
                        <td>
                            <div class="hub-icon-links">
                            <nav class="hub-view-links" aria-label="Sekcje detali: <?= e($hub['name']) ?>">
                                <?php foreach ([
                                    ['info', 'Informacje'],
                                    ['ping', 'Pomiary pingera'],
                                    ['users', 'Użytkownicy'],
                                    ['stats', 'Statystyki huba'],
                                    ['reviews', 'Oceny i komentarze'],
                                ] as [$view, $label]): ?>
                                    <a href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=<?= e($view) ?>" title="<?= e($label) ?>" aria-label="<?= e($label) ?>">
                                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                            <?php if ($view === 'info'): ?>
                                                <circle cx="12" cy="12" r="9"></circle><path d="M12 11v5m0-8h.01"></path>
                                            <?php elseif ($view === 'ping'): ?>
                                                <path d="M3 12h4l3-8 4 16 3-8h4"></path>
                                            <?php elseif ($view === 'users'): ?>
                                                <path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="10" cy="7" r="4"></circle><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"></path>
                                            <?php elseif ($view === 'stats'): ?>
                                                <path d="M4 20V10m5 10V4m5 16v-7m5 7V7m3 13H2"></path>
                                            <?php else: ?>
                                                <path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8v.5z"></path>
                                            <?php endif; ?>
                                        </svg>
                                    </a>
                                <?php endforeach; ?>
                            </nav>
                            <?php
                            $hubSocialLinks = [];
                            if (is_string($hub['social_links_json'] ?? null)) {
                                $decodedSocialLinks = json_decode($hub['social_links_json'], true);
                                if (is_array($decodedSocialLinks)) {
                                    foreach (social_platforms() as $platform => [, , $domain]) {
                                        $socialUrl = $decodedSocialLinks[$platform] ?? null;
                                        if (is_string($socialUrl) && valid_social_profile_url($socialUrl, $domain)) {
                                            $hubSocialLinks[$platform] = $socialUrl;
                                        }
                                    }
                                }
                            }
                            ?>
                            <nav class="hub-social-links" aria-label="Media społecznościowe: <?= e($hub['name']) ?>">
                                <?php foreach (social_platforms() as $platform => [$label]): ?>
                                    <?php $socialUrl = $hubSocialLinks[$platform] ?? null; ?>
                                    <?php if ($socialUrl !== null): ?>
                                        <a href="<?= e($socialUrl) ?>" title="<?= e($label) ?>" aria-label="<?= e($label) ?>" target="_blank" rel="noopener noreferrer">
                                    <?php else: ?>
                                        <span title="<?= e($label) ?> — niepodłączone" aria-label="<?= e($label) ?> — niepodłączone" aria-disabled="true">
                                    <?php endif; ?>
                                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                            <?php if ($platform === 'github'): ?>
                                                <path d="M9 19c-4.3 1.4-4.3-2.5-6-3m12 6v-3.9a3.4 3.4 0 0 0-.9-2.7c3-.3 6.1-1.5 6.1-6.7a5.2 5.2 0 0 0-1.4-3.6 4.8 4.8 0 0 0-.1-3.6S17.5 1.2 15 3a13.4 13.4 0 0 0-7 0C5.5 1.2 4.3 1.5 4.3 1.5a4.8 4.8 0 0 0-.1 3.6 5.2 5.2 0 0 0-1.4 3.6c0 5.2 3.1 6.4 6.1 6.7a3.4 3.4 0 0 0-.9 2.7V22"></path>
                                            <?php elseif ($platform === 'facebook'): ?>
                                                <path d="M14 8h3V4h-3a5 5 0 0 0-5 5v3H6v4h3v6h4v-6h3l1-4h-4V9a1 1 0 0 1 1-1z"></path>
                                            <?php elseif ($platform === 'instagram'): ?>
                                                <rect x="3" y="3" width="18" height="18" rx="5"></rect><circle cx="12" cy="12" r="4"></circle><path d="M17.5 6.5h.01"></path>
                                            <?php elseif ($platform === 'youtube'): ?>
                                                <rect x="2" y="5" width="20" height="14" rx="4"></rect><path d="m10 9 5 3-5 3z"></path>
                                            <?php elseif ($platform === 'linkedin'): ?>
                                                <path d="M6 9v12M6 4v.01M11 21v-7a4 4 0 0 1 8 0v7M11 11v10"></path>
                                            <?php else: ?>
                                                <path d="M4 4h12a4 4 0 0 1 4 4v6a4 4 0 0 1-4 4h-5l-5 3v-3a4 4 0 0 1-4-4V8a4 4 0 0 1 2-4z"></path><path d="M15 8v6m4-6v6"></path>
                                            <?php endif; ?>
                                        </svg>
                                    <?= $socialUrl !== null ? '</a>' : '</span>' ?>
                                <?php endforeach; ?>
                            </nav>
                            <?php if ($hub['pinger_status'] === null): ?><span class="home-hub-status is-unchecked">Nie sprawdzono</span>
                            <?php elseif ($online): ?><span class="home-hub-status is-online">Działa</span>
                            <?php else: ?><span class="home-hub-status is-offline">Nie działa</span>
                            <?php endif; ?>
                            </div>
                            <?php if ($hub['last_ping_at'] !== null): ?>
                                <small class="hub-status-details">Ostatni ping: <?= e(utc_datetime($hub['last_ping_at'])) ?></small>
                            <?php endif; ?>
                            <?php if ($hub['connect_ms'] !== null): ?>
                                                <small class="hub-status-details">Ostatni czas połączenia: <span class="<?= e(connect_latency_class((int) $hub['connect_ms'])) ?>"><?= (int) $hub['connect_ms'] ?> ms</span> · <span class="hub-flag" title="<?= e($hub['country'] ? 'Kraj serwera: ' . $hub['country'] : 'Kraj serwera nieustalony') ?>"><?= flag_image($hub['country']) ?></span></small>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </section>
    <?php if (admin_logged_in()): ?>
        <section class="panel home-pending-hubs" aria-labelledby="pending-hubs-title">
            <h2 id="pending-hubs-title">Niezweryfikowane huby</h2>
            <p class="muted">Zgłoszenia oczekujące na zatwierdzenie. Nie są jeszcze częścią publicznego katalogu.</p>
            <?php if ($pendingHubs === []): ?><p class="empty">Brak hubów oczekujących na weryfikację.</p><?php else: ?>
                <?php foreach ($pendingHubs as $pendingHub): ?>
                    <div class="pending-hub-row">
                        <strong class="pending-hub-name"><?= e(hub_display_text($pendingHub['name'], $pendingHub['host'])) ?></strong>
                        <span class="address"><?= e($pendingHub['host']) ?>:<?= (int) $pendingHub['port'] ?></span>
                        <span class="proto"><?= e(strtoupper((string) $pendingHub['protocol'])) ?></span>
                        <span class="pending-hub-status">Nie zatwierdzony</span>
                    </div>
                <?php endforeach; ?>
                <?php if (count($pendingHubs) === 50): ?><p class="muted">Wyświetlono maksymalnie 50 najnowszych zgłoszeń.</p><?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    </div>

    </div>
</main>
<?php page_end($homeStats); ?>
