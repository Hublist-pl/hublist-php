<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
$pdo = db();

$summary = $pdo->query(
    "SELECT COUNT(*) AS checks,
        COALESCE(SUM(is_online),0) AS online_checks,
        COUNT(DISTINCT hub_id) AS hubs_checked
     FROM ping_history WHERE checked_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY"
)->fetch();
$topHubs = $pdo->query(
    "SELECT h.id,h.name,h.protocol,h.host,h.port,h.online_users,h.shared_bytes,
            h.last_ping_at,h.pinger_status,s.uptime_30d,s.checks
     FROM hubs h
     JOIN (
        SELECT hub_id,ROUND(100 * AVG(is_online),1) AS uptime_30d,COUNT(*) AS checks
        FROM ping_history
        WHERE checked_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
        GROUP BY hub_id
        HAVING COUNT(*) >= 3
     ) s ON s.hub_id=h.id
     WHERE h.status='approved'
     ORDER BY s.uptime_30d DESC,s.checks DESC,h.name ASC
     LIMIT 50"
)->fetchAll();
$clientStats = $pdo->query(
    "SELECT c.client_name,c.client_version,SUM(c.user_count) AS observed_users,
        COUNT(DISTINCT c.endpoint_key) AS hubs,MAX(s.observed_at) AS latest
     FROM observed_hub_client_stats c
     JOIN observed_hub_snapshots s ON s.endpoint_key=c.endpoint_key
     WHERE s.observed_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR
     GROUP BY c.client_name,c.client_version
     ORDER BY observed_users DESC,c.client_name,c.client_version
     LIMIT 100"
)->fetchAll();
$observationCoverage = $pdo->query("SELECT COUNT(*) AS hubs,COALESCE(SUM(observed_count),0) AS nick_occurrences,
        COALESCE(SUM(online_users),0) AS reported_users,MAX(observed_at) AS latest
    FROM observed_hub_snapshots WHERE observed_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR")->fetch();
$nicknameStats = $pdo->query("SELECT COUNT(*) AS unique_nicks,
        COALESCE(SUM(share_bytes IS NOT NULL),0) AS known_share_nicks,
        COALESCE(SUM(CAST(share_bytes AS DECIMAL(30,0))),0) AS shared_bytes
    FROM (SELECT u.nick,MAX(u.share_bytes) AS share_bytes FROM observed_hub_users u
        JOIN observed_hub_snapshots s ON s.endpoint_key=u.endpoint_key
        WHERE s.observed_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR GROUP BY u.nick) per_nick")->fetch();
$topNicknames = $pdo->query("SELECT u.nick,MAX(u.share_bytes) AS share_bytes,COUNT(*) AS hubs
    FROM observed_hub_users u JOIN observed_hub_snapshots s ON s.endpoint_key=u.endpoint_key
    WHERE s.observed_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
    GROUP BY u.nick ORDER BY share_bytes DESC, hubs DESC, u.nick ASC LIMIT 20")->fetchAll();
$nickInput = $_GET['nick'] ?? '';
$searchedNick = is_string($nickInput) ? trim($nickInput) : '';
$nickError = !is_string($nickInput) || ($searchedNick !== '' && (strlen($searchedNick) > 255 || utf8_length($searchedNick) === null));
$nickHubs = [];
if ($searchedNick !== '' && !$nickError) {
    $nickStmt = $pdo->prepare('SELECT u.endpoint_key,u.first_seen,s.observed_at
        FROM observed_hub_users u JOIN observed_hub_snapshots s ON s.endpoint_key=u.endpoint_key
        WHERE u.nick=? AND s.observed_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
        ORDER BY s.observed_at DESC');
    $nickStmt->execute([$searchedNick]);
    $observations = $nickStmt->fetchAll();
    $hubByEndpoint = [];
    foreach ($pdo->query("SELECT id,name,protocol,host,port FROM hubs WHERE status='approved'") as $hub) {
        $key = hash('sha256', strtoupper(trim((string) $hub['protocol'])) . "\0"
            . strtolower(rtrim(trim((string) $hub['host']), '.')) . "\0" . (int) $hub['port']);
        $hubByEndpoint[$key] = $hub;
    }
    foreach ($observations as $observation) {
        if (isset($hubByEndpoint[$observation['endpoint_key']])) {
            $nickHubs[] = ['hub' => $hubByEndpoint[$observation['endpoint_key']], 'observation' => $observation];
        }
    }
}

page_start('Statystyki hubów Direct Connect');
?>
<main>
    <section class="hero">
        <span class="hero-kicker">Dane z monitoringu Hublist.pl</span>
        <h1>Statystyki hubów</h1>
        <p>Porównaj stabilność zatwierdzonych hubów na podstawie wyników pingera z ostatnich 30 dni.</p>
    </section>
    <section class="cards" aria-label="Podsumowanie monitoringu">
        <div class="card"><strong><?= number_format((int) ($summary['hubs_checked'] ?? 0), 0, ',', ' ') ?></strong><span class="muted">hubów sprawdzonych w 30 dni</span></div>
        <div class="card"><strong><?= number_format((int) ($summary['checks'] ?? 0), 0, ',', ' ') ?></strong><span class="muted">wykonanych pomiarów</span></div>
        <div class="card"><strong><?= number_format((int) ($summary['online_checks'] ?? 0), 0, ',', ' ') ?></strong><span class="muted">udanych odpowiedzi</span></div>
        <div class="card"><strong><?= (int) ($summary['checks'] ?? 0) > 0
            ? number_format(100 * (int) $summary['online_checks'] / (int) $summary['checks'], 1, ',', ' ') . '%'
            : '—' ?></strong><span class="muted">odpowiedzi potwierdzających dostępność</span></div>
    </section>
    <section class="panel">
        <h2>Klienci Direct Connect w hubach</h2>
        <p class="note">Zestawienie nazw i wersji podanych przez klientów w ostatnich pomiarach. Liczba oznacza sumę obserwacji w hubach, a nie unikalne osoby — użytkownik obecny na kilku hubach może być policzony kilka razy. Pinger zapisuje wyłącznie zbiorcze liczby klientów, bez łączenia ich z nickami; klient lub hub może nie udostępnić tej informacji.</p>
        <?php if ($clientStats === []): ?>
            <p class="empty">Nie ma jeszcze rozpoznanych danych o klientach. Statystyki pojawią się po pomiarach hubów.</p>
        <?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Program</th><th>Wersja</th><th>Użytkownicy w pomiarach</th><th>Huby</th><th>Ostatni odczyt</th></tr></thead>
                <tbody><?php foreach ($clientStats as $client): ?>
                    <tr>
                        <td><span class="client-stat-row"><?= dc_client_icon_markup((string) $client['client_name']) ?><?= e((string) $client['client_name']) ?></span></td>
                        <?php
                            $clientName = (string) $client['client_name'];
                            $clientVersion = (string) $client['client_version'];
                            $downloadUrl = dc_client_download_url($clientName);
                        ?>
                        <td>
                            <?php if ($downloadUrl !== null && $clientVersion !== ''): ?>
                                <a href="<?= e($downloadUrl) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e('Strona pobierania ' . $clientName . ', wersja ' . $clientVersion) ?>"><?= e($clientVersion) ?></a>
                            <?php else: ?>
                                <?= e($clientVersion !== '' ? $clientVersion : 'Niepodana') ?>
                            <?php endif; ?>
                        </td>
                        <td><?= number_format((int) $client['observed_users'], 0, ',', ' ') ?></td>
                        <td><?= number_format((int) $client['hubs'], 0, ',', ' ') ?></td>
                        <td><?= e(utc_datetime((string) $client['latest'])) ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </section>
    <section class="panel">
        <h2>Zaobserwowane nicki i share</h2>
        <p class="note">Ostatni pomiar każdego huba z ostatnich 24 godzin. Ten sam nick na różnych hubach liczy się raz, ale różne osoby mogą używać tego samego nicku. Share jest deklarowany przez klientów; dla nicków bez danych nie zakładamy zera. Hub może udostępnić tylko część listy użytkowników; Pinger zapisuje maksymalnie 50 000 nicków z jednego pomiaru.</p>
        <form action="stats.php" method="get" role="search">
            <label for="nick-search">Wyszukaj nick w pomiarach pingera</label>
            <input id="nick-search" type="search" name="nick" maxlength="255" value="<?= e($searchedNick) ?>" placeholder="Dokładny nick">
            <button type="submit">Szukaj</button>
        </form>
        <?php if ($nickError): ?>
            <p class="empty">Podaj poprawny nick o długości do 255 bajtów.</p>
        <?php elseif ($searchedNick !== ''): ?>
            <h3>Wyniki dla nicku „<?= e($searchedNick) ?>”: <?= count($nickHubs) ?> hubów</h3>
            <p class="note">To obserwacje, nie potwierdzenie obecności w tej chwili ani identyfikacja tej samej osoby na różnych hubach. Czas liczony jest od pierwszego kolejnego pomiaru, w którym pinger widział nick, do ostatniego pomiaru; nie jest to dokładny czas połączenia. Brak wyniku nie oznacza, że użytkownika nie ma na hubie.</p>
            <?php if ($nickHubs === []): ?>
                <p class="empty">Brak tego nicku w aktualnych pomiarach zatwierdzonych hubów.</p>
            <?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>Hub</th><th>Adres</th><th>Obserwowany od</th><th>Ostatni pomiar</th><th>Czas między pomiarami</th></tr></thead>
                    <tbody><?php foreach ($nickHubs as $entry):
                        $hub = $entry['hub'];
                        $observation = $entry['observation'];
                        $firstSeen = $observation['first_seen'] ?? $observation['observed_at'];
                        $minutes = max(0, (int) floor((strtotime($observation['observed_at'] . ' UTC') - strtotime($firstSeen . ' UTC')) / 60));
                    ?>
                        <tr><td><a href="hub.php?id=<?= (int) $hub['id'] ?>"><?= e($hub['name']) ?></a></td>
                            <td class="address"><?= e($hub['protocol']) ?>://<?= e($hub['host']) ?>:<?= (int) $hub['port'] ?></td>
                            <td><?= e(utc_datetime($firstSeen)) ?></td><td><?= e(utc_datetime($observation['observed_at'])) ?></td>
                            <td><?= intdiv($minutes, 60) ?> godz. <?= $minutes % 60 ?> min</td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        <?php endif; ?>
        <div class="cards" aria-label="Podsumowanie zaobserwowanych nicków">
            <div class="card"><strong><?= number_format((int) $nicknameStats['unique_nicks'], 0, ',', ' ') ?></strong><span class="muted">różnych zaobserwowanych nicków</span></div>
            <div class="card"><strong><?= number_format((int) $observationCoverage['hubs'], 0, ',', ' ') ?></strong><span class="muted">hubów z danymi o nickach</span></div>
            <div class="card"><strong><?= number_format((int) $nicknameStats['known_share_nicks'], 0, ',', ' ') ?></strong><span class="muted">nicków ze znanym share</span></div>
            <div class="card"><strong><?= number_format((float) $nicknameStats['shared_bytes'] / 1099511627776, 2, ',', ' ') ?> TiB</strong><span class="muted">suma największego zgłoszonego share na nick</span></div>
        </div>
        <p class="note">Zaobserwowano <?= number_format((int) $observationCoverage['nick_occurrences'], 0, ',', ' ') ?> wystąpień nicków przy <?= number_format((int) $observationCoverage['reported_users'], 0, ',', ' ') ?> użytkownikach zgłoszonych łącznie przez te huby. Ostatni pomiar: <?= e(utc_datetime($observationCoverage['latest'])) ?>.</p>
        <?php if ($topNicknames !== []): ?>
        <div class="table-wrap"><table>
            <thead><tr><th>Nick</th><th>Huby</th><th>Największy zgłoszony share</th></tr></thead>
            <tbody><?php foreach ($topNicknames as $user): ?>
                <tr><td><?= e($user['nick']) ?></td><td><?= (int) $user['hubs'] ?></td><td><?= e(pretty_bytes($user['share_bytes'] === null ? null : (int) $user['share_bytes'])) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php else: ?>
            <p class="empty">Brak aktualnych obserwacji nicków. Dane pojawią się po pomiarach wykonanych przez nową wersję Pingera.</p>
        <?php endif; ?>
    </section>
    <section class="panel">
        <h2>Najwyższa dostępność w ostatnich 30 dniach</h2>
        <p class="note">Ranking liczy udział udanych odpowiedzi pingera w zapisanych pomiarach. Pokazujemy huby z co najmniej 3 pomiarami; odsetek nie jest gwarancją przyszłej dostępności. „Ostatnie sprawdzenie” oznacza czas ostatniego wejścia pingera, także gdy hub był niedostępny.</p>
        <?php if ($topHubs === []): ?>
            <p class="empty">Brak wystarczających danych. Ranking pojawi się po zebraniu co najmniej 3 pomiarów dla huba.</p>
        <?php else: ?>
        <div class="table-wrap"><table>
            <thead><tr><th>#</th><th>Hub</th><th>Adres</th><th>Protokół</th><th>Dostępność 30 dni</th><th>Pomiary</th><th>Użytkownicy</th><th>Rozmiar udostępnionych danych</th><th>Ostatnie sprawdzenie pingera</th></tr></thead>
            <tbody><?php foreach ($topHubs as $position => $hub): ?>
                <tr>
                    <td><?= $position + 1 ?></td>
                    <td><a class="hub-name" href="hub.php?id=<?= (int) $hub['id'] ?>"><?= e($hub['name']) ?></a>
                        <small><?= $hub['pinger_status'] === 'online' ? '<span class="ok">Działa</span>' : '<span class="bad">Nie działa / brak połączenia</span>' ?></small></td>
                    <td class="address"><?= e($hub['host']) ?>:<?= (int) $hub['port'] ?></td>
                    <td><?= protocol_badge((string) $hub['protocol']) ?></td>
                    <td><strong><?= number_format((float) $hub['uptime_30d'], 1, ',', ' ') ?>%</strong></td>
                    <td><?= number_format((int) $hub['checks'], 0, ',', ' ') ?></td>
                    <td><?= $hub['online_users'] === null ? '—' : number_format((int) $hub['online_users'], 0, ',', ' ') ?></td>
                    <td><?= e(pretty_bytes($hub['shared_bytes'] === null ? null : (int) $hub['shared_bytes'])) ?></td>
                    <td><?= e(utc_datetime($hub['last_ping_at'])) ?></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </section>
</main>
<?php page_end(); ?>
