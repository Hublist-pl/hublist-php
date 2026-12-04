<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

$rawId = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
$id = filter_var($rawId, FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    http_response_code(404);
    page_start('Nie znaleziono huba');
    echo '<main><section class="panel"><h1>Nie znaleziono huba</h1><p>Podany adres huba jest nieprawidłowy.</p><a href="index.php">Wróć do hublisty</a></section></main>';
    page_end();
    exit;
}

$pdo = db();
$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : 'info';
if (!in_array($view, ['info', 'social', 'ping', 'users', 'stats', 'reviews'], true)) {
    $view = 'info';
}
$reviewError = '';
$reviewNotice = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_csrf();
    $member = require_approved_member();
    $action = post_string($_POST, 'action');
    if ($action === 'save_hub_review') {
        $rating = filter_var(post_string($_POST, 'rating'), FILTER_VALIDATE_INT);
        $comment = trim(post_string($_POST, 'comment'));
        $commentLength = utf8_length($comment);
        if (!is_int($rating) || $rating < 1 || $rating > 5
            || $commentLength === null || $commentLength < 1 || $commentLength > 2000) {
            $reviewError = 'Wybierz ocenę od 1 do 5 gwiazdek i wpisz komentarz (maksymalnie 2000 znaków).';
        } else {
            $stmt = $pdo->prepare("INSERT INTO hub_reviews (hub_id,user_id,rating,comment)
                SELECT id,?,?,? FROM hubs WHERE id=? AND status='approved'
                ON DUPLICATE KEY UPDATE rating=VALUES(rating),comment=VALUES(comment),updated_at=UTC_TIMESTAMP()");
            $stmt->execute([$member['id'], $rating, $comment, $id]);
            $reviewNotice = 'Twoja ocena i opinia zostały zapisane.';
        }
    } elseif ($action === 'delete_hub_review') {
        $stmt = $pdo->prepare('DELETE FROM hub_reviews WHERE hub_id=? AND user_id=?');
        $stmt->execute([$id, $member['id']]);
        $reviewNotice = $stmt->rowCount() ? 'Twoja opinia została usunięta.' : 'Nie znaleziono Twojej opinii.';
    } else {
        http_response_code(400);
        exit('Nieznana operacja.');
    }
}
$stmt = $pdo->prepare(
    "SELECT h.*,
        (SELECT GROUP_CONCAT(s.source_name ORDER BY s.source_name SEPARATOR ', ')
         FROM hub_sources s WHERE s.hub_id=h.id) AS imported_sources,
        (SELECT ROUND(100 * AVG(p.is_online), 1) FROM ping_history p
         WHERE p.hub_id=h.id AND p.checked_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY) AS uptime_30d,
        (SELECT COUNT(*) FROM ping_history p
         WHERE p.hub_id=h.id AND p.checked_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY) AS checks_30d,
        (SELECT AVG(r.rating) FROM hub_reviews r WHERE r.hub_id=h.id) AS average_rating,
        (SELECT COUNT(*) FROM hub_reviews r WHERE r.hub_id=h.id) AS review_count
     FROM hubs h WHERE h.id=? AND h.status='approved' LIMIT 1"
);
$stmt->execute([$id]);
$hub = $stmt->fetch();
if (!$hub) {
    http_response_code(404);
    page_start('Nie znaleziono huba');
    echo '<main><section class="panel"><h1>Nie znaleziono huba</h1><p>Hub nie istnieje lub nie został jeszcze opublikowany.</p><a href="index.php">Wróć do hublisty</a></section></main>';
    page_end();
    exit;
}
$pingGraphRanges = [
    ['label' => 'Ostatnia godzina', 'seconds' => 3600],
    ['label' => 'Ostatnie 24 godziny', 'seconds' => 86400],
    ['label' => 'Ostatnie 48 godzin', 'seconds' => 172800],
    ['label' => 'Ostatnie 72 godziny', 'seconds' => 259200],
    ['label' => 'Ostatnie 7 dni', 'seconds' => 604800],
    ['label' => 'Ostatnie 30 dni', 'seconds' => 2592000],
    ['label' => 'Ostatnie 3 miesiące', 'seconds' => 7776000],
    ['label' => 'Ostatnie 6 miesięcy', 'seconds' => 15552000],
    ['label' => 'Ostatni rok', 'seconds' => 31536000],
    ['label' => 'Ostatnie 2 lata', 'seconds' => 63072000],
    ['label' => 'Ostatnie 3 lata', 'seconds' => 94608000],
    ['label' => 'Ostatnie 4 lata', 'seconds' => 126144000],
    ['label' => 'Ostatnie 5 lat', 'seconds' => 157680000],
];
$pingLatencyGraphs = [];
if ($view === 'stats') {
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $pingGraphStmt = $pdo->prepare(
        'SELECT ping_ms,is_online,checked_at FROM ping_history
         WHERE hub_id=? AND checked_at>=?
         ORDER BY checked_at,id'
    );
    foreach ($pingGraphRanges as $range) {
        $rangeStart = $now->modify('-' . (int) $range['seconds'] . ' seconds');
        $pingGraphStmt->execute([$id, $rangeStart->format('Y-m-d H:i:s')]);
        $measurements = $pingGraphStmt->fetchAll();
        $maximum = 0;
        foreach ($measurements as $measurement) {
            if ((int) $measurement['is_online'] === 1 && $measurement['ping_ms'] !== null) {
                $maximum = max($maximum, (int) $measurement['ping_ms']);
            }
        }
        $scale = max(1, $maximum);
        $points = [];
        $dots = [];
        foreach ($measurements as $measurement) {
            $timestamp = (new DateTimeImmutable((string) $measurement['checked_at'], new DateTimeZone('UTC')))->getTimestamp();
            $x = max(0, min(1000, (($timestamp - $rangeStart->getTimestamp()) / (int) $range['seconds']) * 1000));
            $isOnline = (int) $measurement['is_online'] === 1 && $measurement['ping_ms'] !== null;
            $pingMs = $isOnline ? (int) $measurement['ping_ms'] : null;
            $y = $isOnline ? 190 - ($pingMs / $scale * 170) : 205;
            $pointX = number_format($x, 2, '.', '');
            $pointY = number_format($y, 2, '.', '');
            if ($isOnline) {
                $points[] = $pointX . ',' . $pointY;
            }
            $dots[] = [
                'x' => $pointX,
                'y' => $pointY,
                'online' => $isOnline,
                'label' => utc_datetime((string) $measurement['checked_at']) . ' · '
                    . ($isOnline ? $pingMs . ' ms' : 'hub nie odpowiada'),
            ];
        }
        $pingLatencyGraphs[] = [
            'label' => $range['label'],
            'points' => implode(' ', $points),
            'dots' => $dots,
            'count' => count($measurements),
            'maximum' => $maximum,
        ];
    }
}
track_visitor_request();
$hubVisitStatsStmt = $pdo->prepare(
    "SELECT COUNT(*) AS page_views_360d,
        COUNT(DISTINCT ip_address,COALESCE(user_agent,'')) AS unique_visitors_360d
     FROM visitor_history
     WHERE path=? AND visited_at>=UTC_TIMESTAMP()-INTERVAL 360 DAY"
);
$hubVisitStatsStmt->execute(['/hub.php?id=' . $id]);
$hubVisitStats = $hubVisitStatsStmt->fetch() ?: [
    'page_views_360d' => 0,
    'unique_visitors_360d' => 0,
];
foreach (['name', 'description', 'software', 'hub_name', 'hub_topic', 'hub_server_description',
    'hub_server_version', 'hub_owner', 'hub_category', 'hub_max_hubs'] as $textField) {
    $hub[$textField] = hub_display_text(
        isset($hub[$textField]) ? (string) $hub[$textField] : null,
        $textField === 'name' ? (string) $hub['host'] : null
    );
}
$customInfoStmt = $pdo->prepare('SELECT r.label,i.value,i.observed_at
    FROM hub_info_rules r
    LEFT JOIN hub_info_sources i ON i.hub_id=? AND i.protocol=r.protocol AND i.source_key=r.source_key
    WHERE r.enabled=1 ORDER BY r.sort_order,r.label,r.id');
$customInfoStmt->execute([$id]);
$customHubInfo = $customInfoStmt->fetchAll();
$endpointStmt = $pdo->prepare('SELECT protocol,host,port FROM hub_endpoints WHERE hub_id=? ORDER BY sort_order,id');
$endpointStmt->execute([$id]);
$hubEndpoints = $endpointStmt->fetchAll();
if ($hubEndpoints === []) {
    $hubEndpoints[] = ['protocol' => $hub['protocol'], 'host' => $hub['host'], 'port' => $hub['port']];
}
$additionalEndpoints = array_values(array_filter(
    $hubEndpoints,
    static function (array $endpoint) use ($hub): bool {
        return $endpoint['protocol'] !== $hub['protocol']
            || $endpoint['host'] !== $hub['host']
            || (int) $endpoint['port'] !== (int) $hub['port'];
    }
));
$endpointChecksStmt = $pdo->prepare('SELECT protocol,host,port,status,error,ping_ms,tls_protocol,
        tls_cert_valid,tls_cert_expires,checked_at
    FROM hub_endpoint_checks WHERE hub_id=? ORDER BY protocol,host,port');
$endpointChecksStmt->execute([$id]);
$hubEndpointChecks = $endpointChecksStmt->fetchAll();
$pingHistoryStmt = $pdo->prepare(
    'SELECT source,is_online,ping_ms,connect_ms,tls_cert_valid,tls_cert_expires,online_users,shared_bytes,operators_online,checked_at
     FROM ping_history WHERE hub_id=? ORDER BY checked_at DESC,id DESC LIMIT 10'
);
$pingHistoryStmt->execute([$id]);
$pingHistory = $pingHistoryStmt->fetchAll();
$weeklyHistoryStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(checked_at,'%Y-%m-%d %H:00:00') AS checked_hour,
        AVG(online_users) AS avg_users,AVG(shared_bytes) AS avg_shared,
        MAX(online_users) AS peak_users,MAX(shared_bytes) AS peak_shared
     FROM ping_history
     WHERE hub_id=? AND is_online=1 AND checked_at>=UTC_TIMESTAMP()-INTERVAL 7 DAY
     GROUP BY DATE_FORMAT(checked_at,'%Y-%m-%d %H:00:00')
     ORDER BY checked_hour"
);
$weeklyHistoryStmt->execute([$id]);
$weeklyHistory = $weeklyHistoryStmt->fetchAll();
$graphStart = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-7 days')->getTimestamp();
$buildGraphSeries = static function (string $valueKey, string $peakKey, bool $bytes) use ($weeklyHistory, $graphStart): array {
    $values = array_values(array_filter(
        array_map(static fn (array $row): ?float => $row[$valueKey] === null ? null : (float) $row[$valueKey], $weeklyHistory),
        static fn (?float $value): bool => $value !== null
    ));
    if ($values === []) {
        return ['points' => '', 'dots' => [], 'minimum' => null, 'maximum' => null];
    }

    $maximum = max($values);
    $scale = $maximum > 0 ? $maximum : 1;
    $points = [];
    $dots = [];
    foreach ($weeklyHistory as $row) {
        if ($row[$valueKey] === null) {
            continue;
        }
        $checkedHour = new DateTimeImmutable((string) $row['checked_hour'], new DateTimeZone('UTC'));
        $value = (float) $row[$valueKey];
        $x = max(0, min(1000, (($checkedHour->getTimestamp() - $graphStart) / 604800) * 1000));
        $y = 190 - ($value / $scale * 170);
        $points[] = number_format($x, 2, '.', '') . ',' . number_format($y, 2, '.', '');
        $dots[] = [
            'x' => number_format($x, 2, '.', ''),
            'y' => number_format($y, 2, '.', ''),
            'label' => utc_datetime((string) $row['checked_hour']) . ' · ' . (
                $bytes ? pretty_bytes((int) round($value)) : number_format($value, 0, ',', ' ') . ' użytkowników'
            ),
        ];
    }

    $peaks = array_values(array_filter(
        array_map(static fn (array $row): ?float => $row[$peakKey] === null ? null : (float) $row[$peakKey], $weeklyHistory),
        static fn (?float $value): bool => $value !== null
    ));
    return [
        'points' => implode(' ', $points),
        'dots' => $dots,
        'minimum' => min($values),
        'maximum' => $peaks === [] ? max($values) : max($peaks),
    ];
};
$weeklyUsers = $buildGraphSeries('avg_users', 'peak_users', false);
$weeklyShare = $buildGraphSeries('avg_shared', 'peak_shared', true);
$endpointKey = hash('sha256', strtoupper(trim((string) $hub['protocol'])) . "\0"
    . strtolower(rtrim(trim((string) $hub['host']), '.')) . "\0" . (int) $hub['port']);
$userPage = filter_var(is_scalar($_GET['users_page'] ?? null) ? (string) $_GET['users_page'] : '1', FILTER_VALIDATE_INT);
$userPage = $userPage === false ? 1 : max(1, $userPage);
$userPageSize = 100;
$snapshotStmt = $pdo->prepare(
    'SELECT observed_at,observed_count FROM observed_hub_snapshots
     WHERE endpoint_key=? AND observed_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR LIMIT 1'
);
$snapshotStmt->execute([$endpointKey]);
$userSnapshot = $snapshotStmt->fetch() ?: null;
$knownShares = observed_hub_known_shares($pdo, [$hub]);
$knownShare = $knownShares[$endpointKey] ?? null;
$clientStatsStmt = $pdo->prepare(
    'SELECT c.client_name,c.client_version,c.user_count
     FROM observed_hub_client_stats c
     JOIN observed_hub_snapshots s ON s.endpoint_key=c.endpoint_key
     WHERE c.endpoint_key=? AND s.observed_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR
     ORDER BY c.user_count DESC,c.client_name,c.client_version'
);
$clientStatsStmt->execute([$endpointKey]);
$clientStats = $clientStatsStmt->fetchAll();
$ipStatsStmt = $pdo->prepare(
    'SELECT
        (SELECT COUNT(*) FROM observed_hub_ip_history
         WHERE endpoint_key=? AND last_seen>=UTC_TIMESTAMP()-INTERVAL 360 DAY) AS unique_ips_360d,
        (SELECT ip_stats_available FROM observed_hub_snapshots
         WHERE endpoint_key=? AND observed_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR LIMIT 1) AS current_available,
        (SELECT COALESCE(SUM(i.user_count-1),0) FROM observed_hub_ip_snapshot i
         JOIN observed_hub_snapshots s ON s.endpoint_key=i.endpoint_key
         WHERE i.endpoint_key=? AND i.user_count>1
           AND s.observed_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR) AS shared_ip_observations'
);
$ipStatsStmt->execute([$endpointKey, $endpointKey, $endpointKey]);
$ipStats = $ipStatsStmt->fetch();
$observedUsers = [];
$observedPages = 1;
if ($userSnapshot !== null) {
    $observedCount = (int) $userSnapshot['observed_count'];
    $observedPages = max(1, (int) ceil($observedCount / $userPageSize));
    $userPage = min($userPage, $observedPages);
    $usersStmt = $pdo->prepare(
        'SELECT nick,share_bytes,client_name,client_version,is_operator FROM observed_hub_users WHERE endpoint_key=?
         ORDER BY share_bytes IS NULL,share_bytes DESC,nick ASC LIMIT ' . $userPageSize . ' OFFSET ' . (($userPage - 1) * $userPageSize)
    );
    $usersStmt->execute([$endpointKey]);
    $observedUsers = $usersStmt->fetchAll();
    $observedUsers = array_values(array_filter(
        $observedUsers,
        static fn (array $user): bool => hub_display_text((string) $user['nick']) !== null
    ));
}

$online = $hub['pinger_status'] === 'online';
$secure = in_array($hub['protocol'], ['ADCS', 'NMDCS'], true);
$iconUrl = is_string($hub['icon_url']) && filter_var($hub['icon_url'], FILTER_VALIDATE_URL)
    && strtolower((string) parse_url($hub['icon_url'], PHP_URL_SCHEME)) === 'https'
    ? $hub['icon_url']
    : null;
$logoUrl = is_string($hub['hub_logo_url']) && filter_var($hub['hub_logo_url'], FILTER_VALIDATE_URL)
    && strtolower((string) parse_url($hub['hub_logo_url'], PHP_URL_SCHEME)) === 'https'
    ? $hub['hub_logo_url']
    : null;
$softwareName = trim((string) ($hub['software'] ?: $hub['hub_server_version'] ?: ''));
$softwareIconPath = hub_software_image_path($hub['software_icon_path'] ?? null)
    ?? hub_software_icon_path($softwareName);
$softwareMonogram = '';
if ($softwareName !== '') {
    $softwareWords = preg_split('/[^\p{L}\p{N}]+/u', $softwareName, -1, PREG_SPLIT_NO_EMPTY);
    foreach (array_slice(is_array($softwareWords) ? $softwareWords : [], 0, 2) as $softwareWord) {
        if (preg_match('/^./us', $softwareWord, $firstCharacter) === 1) {
            $softwareMonogram .= $firstCharacter[0];
        }
    }
    $softwareMonogram = utf8_truncate(strtoupper($softwareMonogram), 2);
}
$countryLabel = $hub['country'] ? $hub['country'] . ' ' . flag_emoji($hub['country']) : 'Nieustalony';
$uptime = $hub['uptime_30d'] === null
    ? 'Brak danych'
    : number_format((float) $hub['uptime_30d'], 1, ',', ' ') . '%';
$member = current_member();
$canViewPingerDiagnostics = admin_logged_in()
    || ($member !== null && $member['status'] === 'approved'
        && (int) ($hub['owner_user_id'] ?? 0) === (int) $member['id']);
$pingerDiagnostics = [];
$pingerLeaseUntil = null;
$pingerCycleMayBeIncomplete = false;
if ($canViewPingerDiagnostics) {
    $prunePingerDiagnostics = $pdo->prepare(
        'DELETE FROM remote_pinger_events
         WHERE hub_id=? AND occurred_at < UTC_TIMESTAMP(3) - INTERVAL 7 DAY'
    );
    $prunePingerDiagnostics->execute([$id]);
    $diagnosticsStmt = $pdo->prepare(
        'SELECT event_type,message,occurred_at FROM remote_pinger_events
         WHERE hub_id=? AND occurred_at >= UTC_TIMESTAMP(3) - INTERVAL 7 DAY
         ORDER BY occurred_at DESC,id DESC LIMIT 100'
    );
    $diagnosticsStmt->execute([$id]);
    $pingerDiagnostics = array_reverse($diagnosticsStmt->fetchAll());
    $leaseStmt = $pdo->prepare(
        'SELECT lease_until FROM remote_pinger_leases
         WHERE hub_id=? AND lease_until >= UTC_TIMESTAMP() LIMIT 1'
    );
    $leaseStmt->execute([$id]);
    $pingerLeaseUntil = $leaseStmt->fetchColumn();
    $lastDiagnostic = $pingerDiagnostics === []
        ? null : $pingerDiagnostics[count($pingerDiagnostics) - 1];
    $pingerCycleMayBeIncomplete = $pingerLeaseUntil === false
        && $lastDiagnostic !== null
        && !in_array($lastDiagnostic['event_type'], ['result_saved', 'interrupted'], true);
}
$myReview = null;
if ($member !== null && $member['status'] === 'approved') {
    $myReviewStmt = $pdo->prepare('SELECT rating,comment FROM hub_reviews WHERE hub_id=? AND user_id=?');
    $myReviewStmt->execute([$id, $member['id']]);
    $myReview = $myReviewStmt->fetch() ?: null;
}
$reviewsStmt = $pdo->prepare("SELECT r.rating,r.comment,r.updated_at,u.id AS user_id,u.display_name,u.avatar_path,p.public_avatar
    FROM hub_reviews r JOIN users u ON u.id=r.user_id LEFT JOIN member_public_profiles p ON p.user_id=u.id
    WHERE r.hub_id=? AND u.status='approved'
    ORDER BY r.updated_at DESC,r.id DESC LIMIT 100");
$reviewsStmt->execute([$id]);
$reviews = $reviewsStmt->fetchAll();
$averageRating = $hub['average_rating'] === null ? null : (float) $hub['average_rating'];

page_start($hub['name'] . ' — szczegóły huba');
?>
<main>
    <p><a href="index.php">← Wróć do hublisty</a></p>
    <section class="panel">
        <div class="actions" style="align-items:center">
            <?php if ($iconUrl !== null): ?>
                <img class="hub-icon" src="<?= e($iconUrl) ?>" alt="Ikona huba <?= e($hub['name']) ?>" width="76" height="76">
            <?php else: ?>
                <span class="hub-icon" aria-hidden="true" style="display:grid;place-items:center;font-size:2rem">🌐</span>
            <?php endif; ?>
            <div style="flex:1;min-width:220px">
                <h1><span class="hub-flag" title="<?= e($countryLabel) ?>"><?= flag_image($hub['country']) ?></span><?= e($hub['name']) ?></h1>
                <p class="muted"><?= e($hub['description'] ?: 'Brak opisu huba.') ?></p>
                <p><?= protocol_badge((string) $hub['protocol']) ?>
                    <?php foreach ($hubEndpoints as $endpoint): if ($endpoint['protocol'] === $hub['protocol'] && $endpoint['host'] === $hub['host'] && (int) $endpoint['port'] === (int) $hub['port']) { continue; } ?>
                        <?= protocol_badge((string) $endpoint['protocol']) ?>
                    <?php endforeach; ?>
                    <span class="status-dot <?= $online ? 'is-online' : 'is-offline' ?>" aria-label="<?= $online ? 'Działa' : 'Nie działa' ?>"></span>
                    <strong class="<?= $online ? 'ok' : 'bad' ?>"><?= $online ? 'Działa' : 'Nie działa' ?></strong>
                </p>
                <small class="muted">Ostatni ping: <?= e(utc_datetime($hub['last_ping_at'])) ?></small>
                <div class="hub-visit-summary" aria-label="Odwiedziny szczegółów huba w ostatnich 360 dniach">
                    <span class="hub-visit-stat" style="display:inline-flex;align-items:center;gap:6px;padding:5px 9px;border:1px solid var(--line);border-radius:8px;background:var(--paper);color:var(--ink)">
                        <svg viewBox="0 0 24 24" aria-hidden="true" style="width:17px;height:17px;fill:none;stroke:var(--blue);stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                        <span><strong><?= number_format((int) $hubVisitStats['page_views_360d'], 0, ',', ' ') ?></strong> odsłon</span>
                    </span>
                    <span class="hub-visit-stat" style="display:inline-flex;align-items:center;gap:6px;padding:5px 9px;border:1px solid var(--line);border-radius:8px;background:var(--paper);color:var(--ink)">
                        <svg viewBox="0 0 24 24" aria-hidden="true" style="width:17px;height:17px;fill:none;stroke:var(--green);stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round"><circle cx="9" cy="8" r="4"/><path d="M2 21v-2a7 7 0 0 1 14 0v2M17 4a4 4 0 0 1 0 8m2 3a5 5 0 0 1 3 4v2"/></svg>
                        <span><strong><?= number_format((int) $hubVisitStats['unique_visitors_360d'], 0, ',', ' ') ?></strong> unikalnych*</span>
                    </span>
                    <small class="muted" style="flex-basis:100%">do 360 dni · *unikalne pary IP i przeglądarka · liczenie za zgodą na analitykę</small>
                </div>
            </div>
            <button type="button" class="button secondary" id="favorite-toggle" aria-pressed="false">☆ Dodaj do ulubionych</button>
            <?php if (admin_logged_in()): ?>
                <a class="button secondary" href="admin.php?tab=hubs&amp;edit_hub=<?= (int) $hub['id'] ?>">Edytuj hub w panelu</a>
                <form method="post" action="hub_ping.php">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="hub_id" value="<?= (int) $hub['id'] ?>">
                    <input type="hidden" name="return_to" value="hub">
                    <button class="secondary" type="submit">Pinguj teraz przez WWW</button>
                </form>
            <?php endif; ?>
        </div>
        <?php
        $quickPingStatus = is_string($_GET['quick_ping'] ?? null) ? $_GET['quick_ping'] : '';
        $quickPingMessage = match ($quickPingStatus) {
            'online' => 'Szybki pomiar WWW zakończony: hub odpowiada.',
            'offline', 'tls_error', 'dns_error', 'invalid_address', 'protocol_error', 'auth_required', 'rejected', 'redirected' =>
                'Szybki pomiar WWW zakończony. Wynik: ' . ping_status_text($quickPingStatus) . '.',
            'busy' => 'Inny pomiar WWW jest już uruchomiony. Spróbuj ponownie za chwilę.',
            'rate_limited' => 'Dla tego huba można uruchomić jeden pomiar WWW co 5 minut.',
            default => '',
        };
        ?>
        <?php if ($quickPingMessage !== ''): ?><p class="<?= $quickPingStatus === 'online' ? 'success' : 'note' ?>" role="status"><?= e($quickPingMessage) ?></p><?php endif; ?>
        <p id="favorite-message" class="muted" aria-live="polite"></p>
    </section>

    <nav class="admin-tabs hub-detail-tabs" aria-label="Sekcje szczegółów huba">
        <a class="admin-tab <?= $view === 'info' ? 'is-current' : '' ?>" href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=info" <?= $view === 'info' ? 'aria-current="page"' : '' ?>>Informacje</a>
        <a class="admin-tab <?= $view === 'social' ? 'is-current' : '' ?>" href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=social" <?= $view === 'social' ? 'aria-current="page"' : '' ?>>Social media i adresy</a>
        <a class="admin-tab <?= $view === 'ping' ? 'is-current' : '' ?>" href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=ping" <?= $view === 'ping' ? 'aria-current="page"' : '' ?>>Pomiary pingera</a>
        <a class="admin-tab <?= $view === 'users' ? 'is-current' : '' ?>" href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=users" <?= $view === 'users' ? 'aria-current="page"' : '' ?>>Użytkownicy</a>
        <a class="admin-tab <?= $view === 'stats' ? 'is-current' : '' ?>" href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=stats" <?= $view === 'stats' ? 'aria-current="page"' : '' ?>>Statystyki huba</a>
        <a class="admin-tab <?= $view === 'reviews' ? 'is-current' : '' ?>" href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=reviews" <?= $view === 'reviews' ? 'aria-current="page"' : '' ?>>Oceny i komentarze</a>
    </nav>

    <?php if ($view === 'info'): ?>
    <?php if ($hub['hub_topic']): ?>
        <section class="panel">
            <h2>Temat huba</h2>
            <p class="topic" style="background:var(--paper);color:var(--ink);border:1px solid var(--line)"><?= e($hub['hub_topic']) ?></p>
        </section>
    <?php endif; ?>

    <section class="panel" id="hub-info">
        <h2>Informacje o hubie</h2>
        <?php if ((bool) $hub['local_only']): ?>
            <p class="note"><strong>Hub lokalny.</strong> Ten adres działa tylko w sieci lokalnej.
                Statystyki zbiera sparowany Pinger właściciela; serwer publiczny nie wykonuje pomiarów tego huba.</p>
        <?php endif; ?>
        <div class="hub-detail-grid">
            <div class="hub-detail"><strong>Adres huba</strong><span class="address"><a href="<?= e(hub_address($hub)) ?>"><?= e(hub_address($hub)) ?></a></span></div>
            <div class="hub-detail"><strong>Dodatkowe protokoły i adresy</strong><span>
                <?php if ($additionalEndpoints === []): ?>Brak dodatkowych endpointów<?php else: ?>
                    <?php foreach ($additionalEndpoints as $endpoint): ?>
                        <?= protocol_badge((string) $endpoint['protocol']) ?>
                        <span class="address"><?= e($endpoint['host']) ?>:<?= (int) $endpoint['port'] ?></span><br>
                    <?php endforeach; ?>
                <?php endif; ?>
            </span></div>
            <div class="hub-detail full"><strong>Sprawdzenie protokołów i portów</strong><span>
                <?php if ($hub['hub_extra_port'] !== null): ?>
                    Hub zgłasza dodatkowy port NMDC: <span class="address"><?= e($hub['host']) ?>:<?= (int) $hub['hub_extra_port'] ?></span>.
                    <br>
                <?php endif; ?>
                <?php if ($hubEndpointChecks === []): ?>
                    <?php if (!(bool) $hub['protocol_probe_enabled']): ?>
                        Pełne sprawdzanie endpointów jest wyłączone; po błędzie TLS pinger i tak wykona kontrolę zapasową na zapisanych portach.
                    <?php else: ?>
                        Sprawdzanie włączone; pinger nie zapisał jeszcze wyników.
                    <?php endif; ?>
                <?php else: ?>
                    <?php if (!(bool) $hub['protocol_probe_enabled']): ?>
                        Pełne sprawdzanie endpointów jest wyłączone; poniżej pokazano kontrole wykonane po błędzie TLS.<br>
                    <?php endif; ?>
                    <?php foreach ($hubEndpointChecks as $check): ?>
                        <?= protocol_badge((string) $check['protocol'], $check['protocol'] === 'NMDC' ? 'DCHUB / NMDC' : (string) $check['protocol']) ?>
                        <span class="address"><?= e($check['host']) ?>:<?= (int) $check['port'] ?></span>
                        — <?= e(ping_status_text((string) $check['status'])) ?>
                        <?php if ($check['ping_ms'] !== null): ?> · <?= (int) $check['ping_ms'] ?> ms<?php endif; ?>
                        <?php if (in_array($check['protocol'], ['NMDCS', 'ADCS'], true)): ?>
                            · <?= $check['tls_protocol'] !== null ? e($check['tls_protocol']) : 'TLS bez uzgodnionej wersji' ?>
                            <?php if ($check['tls_cert_valid'] !== null): ?>
                                · certyfikat <?= (int) $check['tls_cert_valid'] === 1 ? 'zaufany' : 'odebrany, niezweryfikowany' ?>
                                <?php if ($check['tls_cert_expires']): ?>, do <?= e(utc_datetime($check['tls_cert_expires'])) ?><?php endif; ?>
                            <?php endif; ?>
                        <?php endif; ?>
                        · sprawdzono <?= e(utc_datetime($check['checked_at'])) ?><br>
                    <?php endforeach; ?>
                <?php endif; ?>
            </span></div>
            <div class="hub-detail"><strong>Dodano do listy</strong><span><?= e(utc_datetime($hub['created_at'])) ?></span></div>
            <?php if ($logoUrl !== null): ?>
                <div class="hub-detail full"><strong>Logo huba przekazane przez serwer</strong><span>
                    <a href="<?= e($logoUrl) ?>" target="_blank" rel="noopener noreferrer"><?= e($logoUrl) ?></a>
                    <br><img src="<?= e($logoUrl) ?>" alt="Logo huba <?= e($hub['name']) ?>"
                        loading="lazy" referrerpolicy="no-referrer" style="max-width:100%;max-height:160px">
                </span></div>
            <?php endif; ?>
            <div class="hub-detail"><strong>Kraj według adresu IP</strong><span><?= e($countryLabel) ?><?= $hub['country_source'] === 'ip' ? ' · geolokalizacja IP' : '' ?></span></div>
            <?php if ($hub['hub_name'] !== '' && $hub['hub_name'] !== $hub['name']): ?>
                <div class="hub-detail"><strong>Inna nazwa zgłoszona przez serwer</strong><span><?= e($hub['hub_name']) ?></span></div>
            <?php endif; ?>
            <div class="hub-detail"><strong>Właściciel huba</strong><span><?= e($hub['hub_owner'] ?: 'Niepodany') ?></span></div>
            <div class="hub-detail"><strong>Oprogramowanie serwera</strong>
                <?php if ($softwareName !== ''): ?>
                    <span class="software-detail">
                        <?php if ($softwareIconPath !== null): ?>
                            <img class="software-icon" src="<?= e($softwareIconPath) ?>" alt="" aria-hidden="true">
                        <?php else: ?>
                            <span class="software-icon" aria-hidden="true"><?= e($softwareMonogram) ?></span>
                        <?php endif; ?>
                        <span><?= e($softwareName) ?></span>
                    </span>
                <?php else: ?>
                    <span>Niepodane</span>
                <?php endif; ?>
            </div>
            <div class="hub-detail"><strong>Źródło wpisu</strong><span><?= e($hub['imported_sources'] ?: 'Lista własna') ?></span></div>
            <?php if ($secure && $hub['tls_cert_issuer']): ?><div class="hub-detail"><strong>Wystawca certyfikatu</strong><span><?= e($hub['tls_cert_issuer']) ?></span></div><?php endif; ?>
            <?php if ($hub['website']): ?><div class="hub-detail"><strong>Strona huba</strong><span><a href="<?= e($hub['website']) ?>" target="_blank" rel="noopener noreferrer"><?= e($hub['website']) ?></a></span></div><?php endif; ?>
            <?php if ($hub['hub_server_description'] || $hub['hub_max_users'] !== null || $hub['hub_min_share'] !== null
                || $hub['hub_max_hubs'] || ($hub['hub_server_version'] && $hub['hub_server_version'] !== $softwareName)
                || $hub['hub_category'] || $hub['hub_encoding'] || $hub['hub_advertised_host']): ?>
                <?php if ($hub['hub_server_description']): ?>
                    <div class="hub-detail"><strong>HubINFO · opis serwera</strong><span><?= e($hub['hub_server_description']) ?></span></div>
                <?php endif; ?>
                <?php if ($hub['hub_max_users'] !== null): ?>
                    <div class="hub-detail"><strong>HubINFO · maksymalna liczba użytkowników</strong><span><?= number_format((int) $hub['hub_max_users'], 0, ',', ' ') ?></span></div>
                <?php endif; ?>
                <?php if ($hub['hub_min_share'] !== null): ?>
                    <div class="hub-detail"><strong>HubINFO · minimalny share wymagany od użytkownika</strong><span><?= e(pretty_bytes((int) $hub['hub_min_share'])) ?></span></div>
                <?php endif; ?>
                <?php if ($hub['hub_max_hubs']): ?>
                    <div class="hub-detail"><strong>HubINFO · limit hubów użytkownika</strong><span><?= e($hub['hub_max_hubs']) ?></span></div>
                <?php endif; ?>
                <?php if ($hub['hub_server_version'] && $hub['hub_server_version'] !== $softwareName): ?>
                    <div class="hub-detail"><strong>HubINFO · wersja serwera</strong><span><?= e($hub['hub_server_version']) ?></span></div>
                <?php endif; ?>
                <?php if ($hub['hub_category']): ?>
                    <div class="hub-detail"><strong>HubINFO · kategoria</strong><span><?= e($hub['hub_category']) ?></span></div>
                <?php endif; ?>
                <?php if ($hub['hub_encoding']): ?>
                    <div class="hub-detail"><strong>HubINFO · kodowanie</strong><span><?= e($hub['hub_encoding']) ?></span></div>
                <?php endif; ?>
                <?php if ($hub['hub_advertised_host']): ?>
                    <div class="hub-detail"><strong>HubINFO · adres reklamowany przez hub</strong><span><?= e($hub['hub_advertised_host']) ?></span></div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
    <?php if ($customHubInfo !== []): ?>
        <section class="panel" id="hub-extra-info">
            <h2>Dodatkowe informacje odczytane przez pingera</h2>
            <p class="muted">Dodatkowe pola pochodzą z informacji, które hub zwrócił podczas standardowego połączenia. Nie są wysyłane do niego żadne własne polecenia.</p>
            <div class="hub-detail-grid">
                <?php foreach ($customHubInfo as $customInfo): ?>
                    <div class="hub-detail">
                        <strong><?= e($customInfo['label']) ?></strong>
                        <span><?= $customInfo['value'] === null ? 'Hub nie podał tej informacji' : e((string) $customInfo['value']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($view === 'social'): ?>
    <?php
    $hubSocialLinks = [];
    if (is_string($hub['social_links_json'] ?? null)) {
        $decodedSocialLinks = json_decode($hub['social_links_json'], true);
    } else {
        $decodedSocialLinks = [];
    }
    foreach (social_platforms() as $platform => [$label, $icon, $domain]) {
        $socialUrl = is_array($decodedSocialLinks) ? ($decodedSocialLinks[$platform] ?? null) : null;
        if (!is_string($socialUrl) || !valid_social_profile_url($socialUrl, $domain)) {
            $socialUrl = null;
        }
        $hubSocialLinks[] = [$label, $icon, $socialUrl];
    }
    ?>
    <section class="panel" id="hub-social">
        <h2>Media społecznościowe i adresy huba</h2>
        <h3>Adresy dołączania do huba</h3>
        <p class="muted">Kliknij adres, aby otworzyć go w kliencie Direct Connect.</p>
        <div class="footer-socials">
            <?php foreach ($hubEndpoints as $endpoint):
                $endpointAddress = hub_address([
                    'protocol' => (string) $endpoint['protocol'],
                    'host' => (string) $endpoint['host'],
                    'port' => (int) $endpoint['port'],
                ]);
                ?>
                <a href="<?= e($endpointAddress) ?>"><?= protocol_badge((string) $endpoint['protocol']) ?> <span class="address"><?= e($endpoint['host']) ?>:<?= (int) $endpoint['port'] ?></span></a>
            <?php endforeach; ?>
        </div>
        <h3>Social media</h3>
        <p class="muted">Aktywne linki otwierają profil lub pokój huba. Przygaszone platformy nie mają jeszcze dodanego linku.</p>
        <div class="footer-socials">
                <?php foreach ($hubSocialLinks as [$label, $icon, $socialUrl]): ?>
                    <?php if ($socialUrl !== null): ?>
                    <a href="<?= e($socialUrl) ?>" target="_blank" rel="noopener noreferrer"><i data-lucide="<?= e($icon) ?>" aria-hidden="true"></i><?= e($label) ?></a>
                    <?php else: ?>
                    <span class="hub-social-unlinked" aria-disabled="true" title="<?= e($label) ?> — niepodłączone"><i data-lucide="<?= e($icon) ?>" aria-hidden="true"></i><?= e($label) ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <?php if ($view === 'ping'): ?>
    <section class="panel" id="hub-pinger">
        <h2>Pomiary pingera</h2>
        <p>Pinger sprawdza dostępność huba, czas odpowiedzi i zestawienia połączenia, obsługę TLS oraz informacje udostępniane przez serwer. Szczegółowe dane użytkowników i wykresy statystyk znajdują się w osobnych zakładkach.</p>
        <div class="hub-detail-grid">
            <div class="hub-detail"><strong>Ostatnie sprawdzenie</strong><span><?= $hub['last_ping_at'] === null ? 'Jeszcze nie sprawdzono' : e(utc_datetime($hub['last_ping_at'])) ?></span></div>
            <div class="hub-detail"><strong>Status</strong><span class="<?= $online ? 'ok' : 'bad' ?>"><?= $online ? 'Działa' : 'Nie działa' ?></span></div>
            <div class="hub-detail"><strong>Czas odpowiedzi</strong><span><?= $hub['ping_ms'] === null ? 'Brak danych' : (int) $hub['ping_ms'] . ' ms' ?></span></div>
            <div class="hub-detail"><strong>Czas zestawienia połączenia pinger–hub</strong><span><?php if ($hub['connect_ms'] === null): ?>Brak danych<?php else: ?><span class="<?= e(connect_latency_class((int) $hub['connect_ms'])) ?>"><?= (int) $hub['connect_ms'] ?> ms</span><?php endif; ?></span></div>
            <div class="hub-detail"><strong>Certyfikat TLS</strong><span><?php if (!$secure): ?>Nie dotyczy — połączenie bez TLS
                <?php elseif ((int) $hub['tls_cert_valid'] === 1): ?>Zaufany przez system<?php if ($hub['tls_cert_expires']): ?>, ważny do <?= e(utc_datetime($hub['tls_cert_expires'])) ?><?php endif; ?>
                <?php elseif ($hub['tls_fingerprint']): ?>Odebrany, niezweryfikowany
                <?php else: ?>Nie sprawdzono<?php endif; ?></span></div>
        </div>
        <?php if (!$online && $hub['pinger_error']): ?><p class="error">Szczegóły ostatniego błędu: <?= e($hub['pinger_error']) ?></p>
        <?php elseif ($online && $hub['pinger_error']): ?><p class="note">Odpowiedź huba lub wymagania podczas pomiaru: <?= e($hub['pinger_error']) ?></p><?php endif; ?>
        <h3>Ostatnie sprawdzenia</h3>
        <?php if ($pingHistory === []): ?><p class="empty">Brak zapisanej historii pomiarów.</p><?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Sprawdzono</th><th>Pinger</th><th>Wynik</th><th>Czas odpowiedzi</th><th>Połączenie</th><th>TLS</th></tr></thead>
                <tbody><?php foreach ($pingHistory as $ping): ?>
                    <tr><td><?= e(utc_datetime($ping['checked_at'])) ?></td><td><?= e(ping_source_label((string) $ping['source'])) ?></td>
                        <td class="<?= (int) $ping['is_online'] === 1 ? 'ok' : 'bad' ?>"><?= (int) $ping['is_online'] === 1 ? 'Działa' : 'Nie działa' ?></td>
                        <td><?= $ping['ping_ms'] === null ? '—' : (int) $ping['ping_ms'] . ' ms' ?></td>
                        <td><?= $ping['connect_ms'] === null ? '—' : (int) $ping['connect_ms'] . ' ms' ?></td>
                        <td><?php if (!$secure): ?>Nie dotyczy<?php elseif ($ping['tls_cert_valid'] === null): ?>Nie sprawdzono<?php elseif ((int) $ping['tls_cert_valid'] === 1): ?>Zaufany<?php else: ?>Odebrany, niezweryfikowany<?php endif; ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($view === 'stats'): ?>
    <section class="panel" id="hub-stats">
        <h2>Statystyki huba</h2>
        <p>Pokazujemy ostatnie dostępne dane o liczbie użytkowników, udostępnionych zasobach i operatorach. Jeśli nowy pomiar nie odczyta któregoś pola, zachowujemy poprzednią wartość, która może być starsza od daty ostatniego pomiaru. Wykresy pokazują historię z 7 dni; dostępność i historia pingów są opisane osobno poniżej.</p>
        <div class="hub-detail-grid">
            <div class="hub-detail"><strong>Ostatnie sprawdzenie</strong><span><?= $hub['last_ping_at'] === null ? 'Jeszcze nie sprawdzono' : e(utc_datetime($hub['last_ping_at'])) ?></span></div>
            <div class="hub-detail"><strong>Czas odpowiedzi</strong><span><?= $hub['ping_ms'] === null ? 'Brak danych' : (int) $hub['ping_ms'] . ' ms' ?></span></div>
            <div class="hub-detail"><strong>Ostatni czas zestawienia połączenia pinger–hub</strong><span><?php if ($hub['connect_ms'] === null): ?>Brak danych<?php else: ?><span class="<?= e(connect_latency_class((int) $hub['connect_ms'])) ?>"><?= (int) $hub['connect_ms'] ?> ms</span><?php endif; ?></span></div>
            <div class="hub-detail"><strong>Ostatnia dostępna liczba użytkowników</strong><span><?= $hub['online_users'] === null ? 'Brak danych' : number_format((int) $hub['online_users'], 0, ',', ' ') ?></span></div>
            <div class="hub-detail"><strong>Ostatnia dostępna suma udostępnionych danych</strong><span><?php
                if ($hub['shared_bytes'] === null && $hub['pinger_status'] === 'online' && $knownShare !== null):
                    echo e(observed_hub_known_share_text($knownShare));
                else:
                    echo e(pretty_bytes($hub['shared_bytes'] === null ? null : (int) $hub['shared_bytes']));
                endif;
            ?></span></div>
            <div class="hub-detail"><strong>Ostatnia dostępna liczba operatorów</strong><span><?= $hub['operators_online'] === null ? 'Brak danych z listy operatorów' : number_format((int) $hub['operators_online'], 0, ',', ' ') ?></span></div>
            <div class="hub-detail"><strong>Różne publiczne IP zaobserwowane w 360 dni</strong><span><?php
                $hasIpHistory = (int) ($ipStats['unique_ips_360d'] ?? 0) > 0;
                $hasCurrentIpStats = isset($ipStats['current_available']) && (int) $ipStats['current_available'] === 1;
                echo $hasIpHistory || $hasCurrentIpStats
                    ? number_format((int) $ipStats['unique_ips_360d'], 0, ',', ' ')
                    : 'Brak danych od huba';
            ?></span></div>
            <div class="hub-detail"><strong>Dodatkowe obserwacje przy współdzielonym IP</strong><span><?php
                echo $hasCurrentIpStats
                    ? number_format((int) $ipStats['shared_ip_observations'], 0, ',', ' ')
                    : 'Hub nie udostępnił tych danych';
            ?></span></div>
            <div class="hub-detail"><strong>Dostępność z 30 dni</strong><span><?= e($uptime) ?> · <?= number_format((int) $hub['checks_30d'], 0, ',', ' ') ?> pomiarów</span></div>
            <div class="hub-detail"><strong>Minimalna liczba slotów z HubINFO</strong><span><?= $hub['hub_min_slots'] === null ? 'Hub nie podał tej informacji' : number_format((int) $hub['hub_min_slots'], 0, ',', ' ') ?></span></div>
            <?php
            $currentTlsFingerprint = strtolower((string) ($hub['tls_fingerprint'] ?? ''));
            $trustedTlsFingerprint = strtolower((string) ($hub['tls_trusted_fingerprint'] ?? ''));
            $manualTlsTrusted = $secure
                && preg_match('/^[a-f0-9]{64}$/', $currentTlsFingerprint)
                && hash_equals($currentTlsFingerprint, $trustedTlsFingerprint);
            ?>
            <div class="hub-detail"><strong>Certyfikat TLS</strong><span><?php if (!$secure): ?>Nie dotyczy — połączenie bez TLS
                <?php elseif ($manualTlsTrusted): ?>Zaufany ręcznie<?php if ($hub['tls_cert_expires']): ?>, ważny do <?= e(utc_datetime($hub['tls_cert_expires'])) ?><?php endif; ?>
                <?php elseif ((int) $hub['tls_cert_valid'] === 1): ?>Zaufany przez system<?php if ($hub['tls_cert_expires']): ?>, ważny do <?= e(utc_datetime($hub['tls_cert_expires'])) ?><?php endif; ?>
                <?php elseif ($currentTlsFingerprint !== ''): ?>Odebrany, niezweryfikowany — administrator może ręcznie zatwierdzić ten certyfikat
                <?php else: ?>Nie sprawdzono<?php endif; ?></span></div>
        </div>
        <h3>Jak działa pinger?</h3>
        <p class="note">Pinger łączy się z hubem i odczytuje dostępność, czasy połączenia i odpowiedzi oraz informacje, które udostępnia serwer. Historia poniżej pokazuje wynik każdego pomiaru osobno.</p>
        <p class="note">Share to suma odczytanych udziałów widocznych użytkowników, także botów lub kont serwera. Jeśli hub ADC poda własną sumę, pinger może ją wykorzystać zamiast sumy użytkowników. Brak części danych może oznaczać niepełną sumę.</p>
        <p class="note">Udział może się zmieniać, np. gdy klient aktualizuje listę plików. Odczytane 0 jest wartością z chwili pomiaru, a nie brakującymi danymi. Gdy nie uda się odczytać wartości, historia pokazuje „—”, a w podsumowaniu może pozostać ostatnia znana wartość.<?php if ($hub['shared_bytes'] === null && $hub['pinger_status'] === 'online' && $knownShare !== null): ?> Wyświetlana suma pochodzi z listy odczytanej <?= e(utc_datetime($knownShare['observed_at'])) ?> i może obejmować obserwacje z różnych chwil.<?php endif; ?></p>
        <p class="note">Pinger może pokazać minimalną liczbę slotów wymaganą przez hub, jeśli serwer udostępnia ją w HubINFO. Nie odczytuje bieżącej liczby slotów poszczególnych użytkowników.</p>
        <p class="note">Statystyki IP pochodzą wyłącznie z ramek `$UserIP`, które hub sam wyśle do pingera; pinger nie żąda uprawnień operatora. Mogą być niepełne i nie oznaczają liczby unikalnych osób ani pewnego wykrycia klonów — wiele osób może korzystać z jednego publicznego IP. Zapisywane są tylko pseudonimizowane skróty publicznych adresów IP, oddzielnie dla każdego huba, przez maksymalnie 360 dni.</p>
        <?php if (!$online && $hub['pinger_error']): ?><p class="error">Szczegóły ostatniego błędu: <?= e($hub['pinger_error']) ?></p>
        <?php elseif ($online && $hub['pinger_error']): ?><p class="note">Odpowiedź huba lub wymagania podczas pomiaru: <?= e($hub['pinger_error']) ?></p><?php endif; ?>
        <h3>Historia z ostatnich 7 dni</h3>
        <?php if ($weeklyHistory === []): ?>
            <p class="empty">Wykres pojawi się po zebraniu pomiarów w kolejnych godzinach.</p>
        <?php else: ?>
            <div class="hub-detail-grid">
                <div class="hub-detail"><strong>Szczyt użytkowników online</strong><span><?= $weeklyUsers['maximum'] === null ? 'Brak danych' : number_format((int) round($weeklyUsers['maximum']), 0, ',', ' ') ?></span></div>
                <div class="hub-detail"><strong>Szczyt udostępnionych danych</strong><span><?= $weeklyShare['maximum'] === null ? 'Brak danych' : e(pretty_bytes((int) round($weeklyShare['maximum']))) ?></span></div>
            </div>
            <div class="hub-weekly-graphs">
                <?php foreach ([
                    ['Użytkownicy online', $weeklyUsers, false, '#326dd3'],
                    ['Udostępnione dane', $weeklyShare, true, '#16834a'],
                ] as [$graphTitle, $series, $isBytes, $color]): ?>
                    <section class="hub-weekly-graph" aria-label="<?= e($graphTitle) ?>">
                        <h4><?= e($graphTitle) ?></h4>
                        <p class="muted">Zakres pomiarów: <?= $series['minimum'] === null ? 'brak danych' : (
                            $isBytes
                                ? e(pretty_bytes((int) round($series['minimum']))) . ' – ' . e(pretty_bytes((int) round($series['maximum'])))
                                : number_format((int) round($series['minimum']), 0, ',', ' ') . ' – ' . number_format((int) round($series['maximum']), 0, ',', ' ')
                        ) ?> · <?= count($weeklyHistory) ?> godzin z danymi</p>
                        <svg viewBox="0 0 1000 220" role="img" aria-label="<?= e($graphTitle) ?> w ostatnich 7 dniach">
                            <line x1="0" y1="190" x2="1000" y2="190" stroke="#cbd3df" stroke-width="1"></line>
                            <line x1="0" y1="105" x2="1000" y2="105" stroke="#e5e9ef" stroke-width="1"></line>
                            <line x1="0" y1="20" x2="1000" y2="20" stroke="#e5e9ef" stroke-width="1"></line>
                            <?php if ($series['points'] !== ''): ?>
                                <polyline fill="none" stroke="<?= e($color) ?>" stroke-width="3" stroke-linejoin="round" stroke-linecap="round" points="<?= e($series['points']) ?>"></polyline>
                                <?php foreach ($series['dots'] as $dot): ?>
                                    <circle cx="<?= e($dot['x']) ?>" cy="<?= e($dot['y']) ?>" r="3" fill="<?= e($color) ?>"><title><?= e($dot['label']) ?></title></circle>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </svg>
                        <div class="hub-weekly-axis"><span>7 dni temu</span><span>teraz</span></div>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <h3>Historia czasu odpowiedzi pingera</h3>
        <p class="muted">Wykresy pokazują wszystkie zapisane pomiary w danym zakresie; czerwone punkty oznaczają brak odpowiedzi huba. Najedź na punkt, aby zobaczyć datę i wynik. Nowe pomiary będą przechowywane do 5 lat; starsze dane usunięte wcześniej po 90 dniach nie są dostępne do odtworzenia.</p>
        <div class="hub-weekly-graphs">
            <?php foreach ($pingLatencyGraphs as $graph): ?>
                <section class="hub-weekly-graph" aria-label="Czas odpowiedzi pingera: <?= e($graph['label']) ?>">
                    <h4><?= e($graph['label']) ?></h4>
                    <?php if ($graph['count'] === 0): ?>
                        <p class="empty">Brak udanych pomiarów w tym zakresie.</p>
                    <?php else: ?>
                        <p class="muted"><?= $graph['count'] ?> pomiarów · maksymalny czas odpowiedzi: <?= $graph['maximum'] ?> ms</p>
                        <svg viewBox="0 0 1000 220" role="img" aria-label="Czas odpowiedzi w milisekundach: <?= e($graph['label']) ?>">
                            <line x1="0" y1="190" x2="1000" y2="190" stroke="#cbd3df" stroke-width="1"></line>
                            <line x1="0" y1="105" x2="1000" y2="105" stroke="#e5e9ef" stroke-width="1"></line>
                            <line x1="0" y1="20" x2="1000" y2="20" stroke="#e5e9ef" stroke-width="1"></line>
                            <?php if ($graph['points'] !== ''): ?>
                                <polyline fill="none" stroke="#326dd3" stroke-width="3" stroke-linejoin="round" stroke-linecap="round" points="<?= e($graph['points']) ?>"></polyline>
                                <?php foreach ($graph['dots'] as $dot): ?>
                                    <circle cx="<?= e($dot['x']) ?>" cy="<?= e($dot['y']) ?>" r="3" fill="<?= $dot['online'] ? '#326dd3' : '#c0392b' ?>"><title><?= e($dot['label']) ?></title></circle>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </svg>
                        <div class="hub-weekly-axis"><span>Początek zakresu</span><span>teraz</span></div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <?php if ($view === 'users'): ?>
        <section class="panel" id="hub-users">
            <h2>Użytkownicy i rozpoznani klienci</h2>
            <?php if ($userSnapshot === null): ?>
                <p class="empty">Brak aktualnej listy użytkowników. Pinger musi najpierw odczytać listę z huba.</p>
            <?php else: ?>
                <p class="muted">Ostatni odczyt listy: <?= e(utc_datetime($userSnapshot['observed_at'])) ?>. Lista jest bieżąca; historyczne nicki nie są przechowywane.</p>
                <?php if ($observedUsers === []): ?>
                    <p class="empty">Hub nie zwrócił użytkowników w tym pomiarze.</p>
                <?php else: ?>
                    <div class="table-wrap"><table>
                        <thead><tr><th>Nick</th><th>Rola</th><th>Udostępnione dane</th><th>Rozpoznany klient</th></tr></thead>
                        <tbody><?php foreach ($observedUsers as $user): ?>
                            <tr>
                                <td><?= e((string) $user['nick']) ?></td>
                                <td><?= $user['is_operator'] === null ? 'Nieustalona' : ((int) $user['is_operator'] === 1 ? 'Operator' : 'Użytkownik') ?></td>
                                <td><?= e(pretty_bytes($user['share_bytes'] === null ? null : (int) $user['share_bytes'])) ?></td>
                                <td><?php if ($user['client_name']): ?>
                                    <?= dc_client_icon_markup((string) $user['client_name']) ?><?= e((string) $user['client_name']) ?>
                                    <?= $user['client_version'] !== null && $user['client_version'] !== '' ? ' ' . e((string) $user['client_version']) : '' ?>
                                <?php else: ?>Nieujawniony<?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                    <?php if ($observedPages > 1): ?>
                        <nav class="pager" aria-label="Strony listy użytkowników">
                            <?php if ($userPage > 1): ?><a href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=users&amp;users_page=<?= $userPage - 1 ?>#hub-users">← Poprzednia setka</a><?php endif; ?>
                            <span class="muted">Strona <?= $userPage ?> z <?= $observedPages ?></span>
                            <?php if ($userPage < $observedPages): ?><a href="hub.php?id=<?= (int) $hub['id'] ?>&amp;view=users&amp;users_page=<?= $userPage + 1 ?>#hub-users">Następna setka →</a><?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
            <p class="muted">Klient jest wyświetlany tylko wtedy, gdy hub podał go przy obecności użytkownika. Nieujawniony klient nie jest zgadywany.</p>
        </section>
        <section class="panel" id="hub-client-stats">
            <h2>Zbiorcze statystyki klientów</h2>
            <p class="muted">Ostatnie dostępne podsumowanie nazw i wersji klientów może pochodzić ze starszego pomiaru. Nie każdy klient ujawnia swoją nazwę i wersję.</p>
            <?php if ($clientStats === []): ?>
                <p class="empty">Brak rozpoznanych klientów w aktualnym pomiarze.</p>
            <?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>Program</th><th>Wersja</th><th>Liczba użytkowników</th></tr></thead>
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
                            <td><?= number_format((int) $client['user_count'], 0, ',', ' ') ?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php if ($view === 'stats'): ?>
    <section class="panel" aria-labelledby="pinger-diagnostics-heading">
        <?php if ($canViewPingerDiagnostics): ?>
                <h3 id="pinger-diagnostics-heading">Diagnostyka pracy pingera</h3>
                <p class="muted">Widoczna tylko dla administratora i zalogowanego właściciela huba.
                    Zdarzenia są przechowywane przez 7 dni.</p>
                <?php if ($pingerLeaseUntil !== false && $pingerLeaseUntil !== null): ?>
                    <p class="note"><strong>Pinger ma aktywną dzierżawę tego huba.</strong>
                        To oznacza, że pomiar został przydzielony; nie gwarantuje jeszcze, że połączenie z hubem jest aktywne.
                        Dzierżawa wygasa <?= e(utc_datetime((string) $pingerLeaseUntil)) ?>.</p>
                <?php elseif ($pingerCycleMayBeIncomplete): ?>
                    <p class="note"><strong>Ostatni cykl nie zgłosił zakończenia.</strong>
                        Aplikacja lub połączenie z API mogły zostać przerwane; po wygaśnięciu dzierżawy nie da się ustalić dokładnej przyczyny.</p>
                <?php endif; ?>
                <?php if ($pingerDiagnostics === []): ?>
                    <p class="empty">Brak zdarzeń diagnostycznych z ostatnich 7 dni. Pojawią się po kolejnym pomiarze przez aplikację Windows.</p>
                <?php else: ?>
                    <div class="table-wrap"><table>
                        <thead><tr><th>Czas</th><th>Zdarzenie</th><th>Komunikat</th></tr></thead>
                        <tbody><?php foreach ($pingerDiagnostics as $diagnostic): ?>
                            <?php
                                try {
                                    $diagnosticTime = (new DateTimeImmutable(
                                        (string) $diagnostic['occurred_at'],
                                        new DateTimeZone('UTC')
                                    ))->setTimezone(new DateTimeZone(date_default_timezone_get()))
                                        ->format('Y-m-d H:i:s');
                                } catch (Throwable) {
                                    $diagnosticTime = 'Brak danych';
                                }
                                $diagnosticLabels = [
                                    'claimed' => 'Przydzielono',
                                    'cycle_started' => 'Start cyklu',
                                    'connection_attempt' => 'Łączenie',
                                    'connected' => 'Połączono',
                                    'handshake_complete' => 'Handshake',
                                    'protocol_fallback' => 'Zmiana protokołu',
                                    'retry' => 'Ponowienie',
                                    'attempt_finished' => 'Koniec próby',
                                    'result_saved' => 'Zapisano wynik',
                                    'interrupted' => 'Przerwano',
                                ];
                            ?>
                            <tr>
                                <td><?= e($diagnosticTime) ?></td>
                                <td><?= e($diagnosticLabels[$diagnostic['event_type']] ?? 'Zdarzenie') ?></td>
                                <td><?= e((string) $diagnostic['message']) ?></td>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                <?php endif; ?>
        <?php endif; ?>
        <h3>Ostatnie 10 sprawdzeń</h3>
        <?php if ($pingHistory === []): ?>
            <p class="empty">Brak zapisanej historii pomiarów.</p>
        <?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Sprawdzono</th><th>Pinger</th><th>Wynik</th><th>Czas odpowiedzi</th><th>Połączenie</th><th>Użytkownicy</th><th>Operatorzy</th><th>Share</th><th>TLS</th></tr></thead>
                <tbody><?php foreach ($pingHistory as $ping): ?>
                    <tr>
                        <td><?= e(utc_datetime($ping['checked_at'])) ?></td>
                        <td><?= e(ping_source_label((string) $ping['source'])) ?></td>
                        <td class="<?= (int) $ping['is_online'] === 1 ? 'ok' : 'bad' ?>"><?= (int) $ping['is_online'] === 1 ? 'Działa' : 'Nie działa' ?></td>
                        <td><?= $ping['ping_ms'] === null ? '—' : (int) $ping['ping_ms'] . ' ms' ?></td>
                        <td><?php if ($ping['connect_ms'] === null): ?>—<?php else: ?><span class="<?= e(connect_latency_class((int) $ping['connect_ms'])) ?>"><?= (int) $ping['connect_ms'] ?> ms</span><?php endif; ?></td>
                        <td><?= $ping['online_users'] === null ? '—' : number_format((int) $ping['online_users'], 0, ',', ' ') ?></td>
                        <td><?= $ping['operators_online'] === null ? '—' : number_format((int) $ping['operators_online'], 0, ',', ' ') ?></td>
                        <td><?= e(pretty_bytes($ping['shared_bytes'] === null ? null : (int) $ping['shared_bytes'])) ?></td>
                        <td><?php if (!$secure): ?>Nie dotyczy
                            <?php elseif ($ping['tls_cert_valid'] === null): ?>Nie sprawdzono
                            <?php elseif ((int) $ping['tls_cert_valid'] === 1): ?>Zaufany<?php if ($ping['tls_cert_expires']): ?> · do <?= e(utc_datetime($ping['tls_cert_expires'])) ?><?php endif; ?>
                            <?php else: ?>Odebrany, niezweryfikowany<?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($view === 'ping'): ?>
    <section class="panel">
        <h2>Właściciel huba?</h2>
        <p>Użyj prywatnego kodu otrzymanego po zgłoszeniu, aby otworzyć panel właściciela i uruchomić szybki pomiar przez pinger WWW Hublist.pl. Możliwy jest jeden pomiar na hub co 5 minut; aplikacja Pinger Windows nie bierze w nim udziału.</p>
        <p><a class="button secondary" href="hub_owner.php?id=<?= (int) $hub['id'] ?>">Otwórz panel właściciela i pinguj</a></p>
    </section>
    <?php endif; ?>
    <?php if ($view === 'reviews'): ?>
    <section class="panel" id="opinie">
        <h2>Oceny i komentarze</h2>
        <?php if ($averageRating === null): ?><p class="muted">Ten hub nie ma jeszcze ocen.</p><?php else: ?>
            <p><strong><?= number_format($averageRating, 1, ',', ' ') ?> / 5 ★</strong> · <?= number_format((int) $hub['review_count'], 0, ',', ' ') ?> opinii</p>
        <?php endif; ?>
        <?php if ($reviewNotice !== ''): ?><p class="success"><?= e($reviewNotice) ?></p><?php endif; ?>
        <?php if ($reviewError !== ''): ?><p class="error"><?= e($reviewError) ?></p><?php endif; ?>
        <?php if ($member === null): ?>
            <p><a href="login.php">Zaloguj się</a>, aby ocenić i skomentować ten hub. Nowe konta wymagają zatwierdzenia administratora.</p>
        <?php elseif ($member['status'] !== 'approved'): ?>
            <p class="note">Po zatwierdzeniu konta będzie można dodać ocenę i komentarz.</p>
        <?php else: ?>
            <form method="post" class="grid">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_hub_review">
                <label class="field">Twoja ocena
                    <select name="rating" required>
                        <?php for ($score = 5; $score >= 1; $score--): ?>
                            <option value="<?= $score ?>" <?= (int) ($myReview['rating'] ?? 5) === $score ? 'selected' : '' ?>><?= str_repeat('★', $score) . str_repeat('☆', 5 - $score) ?> (<?= $score ?>/5)</option>
                        <?php endfor; ?>
                    </select>
                </label>
                <label class="field full">Komentarz (maksymalnie 2000 znaków)
                    <textarea name="comment" maxlength="2000" required><?= e($myReview['comment'] ?? '') ?></textarea>
                </label>
                <div class="field full"><button type="submit"><?= $myReview ? 'Zaktualizuj opinię' : 'Dodaj opinię' ?></button></div>
            </form>
            <?php if ($myReview): ?><form method="post" onsubmit="return confirm('Usunąć swoją opinię?')">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_hub_review">
                <button class="secondary" type="submit">Usuń swoją opinię</button>
            </form><?php endif; ?>
        <?php endif; ?>
        <?php if ($reviews === []): ?><p class="empty">Brak komentarzy. Bądź pierwszą osobą, która oceni hub.</p><?php else: ?>
            <div class="review-list">
                <?php foreach ($reviews as $review): $reviewAvatar = (int) ($review['public_avatar'] ?? 0) === 1 && member_avatar_path($review['avatar_path']) !== null; ?>
                    <article class="review-card">
                        <?php if ($reviewAvatar): ?><img src="member_avatar.php?id=<?= (int) $review['user_id'] ?>" alt="" width="40" height="40" class="review-avatar"><?php else: ?><span class="review-avatar review-avatar-placeholder" aria-hidden="true"><?= e(strtoupper(utf8_truncate($review['display_name'], 1))) ?></span><?php endif; ?>
                        <div><strong><?= e($review['display_name']) ?></strong> · <span class="review-stars" aria-label="<?= (int) $review['rating'] ?> na 5 gwiazdek"><?= str_repeat('★', (int) $review['rating']) . str_repeat('☆', 5 - (int) $review['rating']) ?></span>
                            <p><?= nl2br(e($review['comment'])) ?></p><small class="muted">Edytowano <?= e(utc_datetime($review['updated_at'])) ?></small>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
<script>
(() => {
    const button = document.getElementById('favorite-toggle');
    const message = document.getElementById('favorite-message');
    const key = 'hublist:favorites';
    const id = <?= (int) $hub['id'] ?>;
    let favorites;
    try {
        favorites = JSON.parse(localStorage.getItem(key) || '[]');
        if (!Array.isArray(favorites)) {
            throw new Error('Nieprawidłowy zapis ulubionych.');
        }
    } catch (error) {
        button.disabled = true;
        message.textContent = 'Nie można odczytać ulubionych w tej przeglądarce.';
        return;
    }
    const updateButton = () => {
        const saved = favorites.includes(id);
        button.textContent = saved ? '★ Usuń z ulubionych' : '☆ Dodaj do ulubionych';
        button.setAttribute('aria-pressed', saved ? 'true' : 'false');
    };
    updateButton();
    button.addEventListener('click', () => {
        favorites = favorites.includes(id)
            ? favorites.filter((favoriteId) => favoriteId !== id)
            : [...favorites, id];
        try {
            localStorage.setItem(key, JSON.stringify(favorites));
            updateButton();
            message.textContent = favorites.includes(id)
                ? 'Hub zapisany w ulubionych tej przeglądarki.'
                : 'Hub usunięty z ulubionych tej przeglądarki.';
        } catch (error) {
            message.textContent = 'Nie udało się zapisać ulubionych w tej przeglądarce.';
        }
    });
})();
</script>
<?php page_end(); ?>
