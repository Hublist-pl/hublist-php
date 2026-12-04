<?php
declare(strict_types=1);

require_once __DIR__ . '/common.php';
$pdo = db();
$polishOnly = ($_GET['polish'] ?? null) === '1';
enforce_public_global_catalog($polishOnly, $pdo);

$query = substr(trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''), 0, 100);
$protocol = strtoupper(trim(is_string($_GET['protocol'] ?? null) ? $_GET['protocol'] : ''));
if (!in_array($protocol, HUB_PROTOCOLS, true)) {
    $protocol = '';
}
$pageNumber = filter_var(is_scalar($_GET['page'] ?? null) ? (string) $_GET['page'] : '1', FILTER_VALIDATE_INT);
$pageNumber = $pageNumber === false ? 1 : max(1, $pageNumber);
$pageSize = 50;
$where = [];
$parameters = [];
if ($polishOnly) {
    $where[] = polish_global_hub_condition('h');
}
if ($protocol !== '') {
    $where[] = 'h.protocol=?';
    $parameters[] = $protocol;
}
if ($query !== '') {
    $where[] = '(h.name LIKE ? OR h.host LIKE ? OR h.country LIKE ? OR h.description LIKE ? OR h.software LIKE ?)';
    $needle = '%' . $query . '%';
    array_push($parameters, $needle, $needle, $needle, $needle, $needle);
}
$where[] = 'NOT EXISTS (
    SELECT 1 FROM global_hub_admin_exclusions excluded
    WHERE excluded.protocol=h.protocol AND excluded.host=h.host AND excluded.port=h.port
)';
$whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
$count = $pdo->prepare('SELECT COUNT(*) FROM global_hubs h' . $whereSql);
$count->execute($parameters);
$total = (int) $count->fetchColumn();
$pages = max(1, (int) ceil($total / $pageSize));
$pageNumber = min($pageNumber, $pages);
$offset = ($pageNumber - 1) * $pageSize;
$queryHubs = $pdo->prepare(
    'SELECT h.*,
        (SELECT local.name FROM hubs local
         WHERE local.status=\'approved\' AND local.protocol=h.protocol AND local.host=h.host AND local.port=h.port
         ORDER BY local.id LIMIT 1) AS local_hub_name,
        (SELECT local.description FROM hubs local
         WHERE local.status=\'approved\' AND local.protocol=h.protocol AND local.host=h.host AND local.port=h.port
         ORDER BY local.id LIMIT 1) AS local_hub_description
     FROM global_hubs h'
        . $whereSql
        . ' ORDER BY h.online_users IS NULL,h.online_users DESC,h.name ASC LIMIT '
        . $pageSize . ' OFFSET ' . $offset
);
$queryHubs->execute($parameters);
$hubs = $queryHubs->fetchAll();
$sourceMap = [];
if ($hubs !== []) {
    $hubIds = array_map(static fn (array $hub): int => (int) $hub['id'], $hubs);
    $placeholders = implode(',', array_fill(0, count($hubIds), '?'));
    $sourceQuery = $pdo->prepare(
        'SELECT global_hub_id,source_name,feed_url,connection_url,feed_generated_at
         FROM global_hub_sources WHERE global_hub_id IN (' . $placeholders . ') ORDER BY source_name'
    );
    $sourceQuery->execute($hubIds);
    foreach ($sourceQuery->fetchAll() as $source) {
        $sourceMap[(int) $source['global_hub_id']][] = $source;
    }
}
$sourceCount = (int) $pdo->query('SELECT COUNT(*) FROM global_hub_feed_sources WHERE is_active=1')->fetchColumn();
$lastUpdated = $pdo->query('SELECT MAX(last_seen_at) FROM global_hubs')->fetchColumn();

page_start($polishOnly ? 'Polskie huby z list globalnych' : 'HubListGlobal');
?>
<style>
    .global-hublist-main .global-hublist-table{min-width:760px;font-size:.84rem}
    .global-hublist-main .global-hublist-table th,
    .global-hublist-main .global-hublist-table td{padding:8px;overflow-wrap:anywhere}
    .global-hublist-main .global-hublist-table th:nth-child(1){width:21%}
    .global-hublist-main .global-hublist-table th:nth-child(2){width:15%}
    .global-hublist-main .global-hublist-table th:nth-child(3){width:18%}
    .global-hublist-main .global-hublist-table th:nth-child(4){width:11%}
    .global-hublist-main .global-hublist-table th:nth-child(5){width:12%}
    .global-hublist-main .global-hublist-table th:nth-child(6){width:12%}
    .global-hublist-main .global-hublist-table th:nth-child(7){width:11%}
    .global-hublist-main .global-hublist-table td:first-child strong{font-size:.9rem}
    .global-hublist-main .global-hublist-table .protocol-icon{margin:1px}
    @media(max-width:760px){.global-hublist-main .global-hublist-table{min-width:760px}}
</style>
<main class="global-hublist-main">
    <section class="hero home-hero">
        <span class="hero-kicker">Zewnętrzne listy publiczne</span>
        <h1><?= $polishOnly ? 'Polskie huby' : 'HubListGlobal' ?></h1>
        <p><?= $polishOnly ? 'Huby z list globalnych dopasowane po polskim adresie IP, domenie .pl lub nazwie.' : 'Globalny katalog hubów z publicznych hublist. Wpisy są synchronizowane automatycznie i nie można ich tutaj dodawać ani edytować.' ?></p>
    </section>
    <?php if (($_GET['removed'] ?? null) === '1' && admin_logged_in()): ?>
        <p class="notice">Hub został ukryty na liście globalnej i polskich hubów. Dane źródłowe zachowano.</p>
    <?php endif; ?>
    <section class="panel global-hublist-panel">
        <p class="note">To niezależny katalog agregujący publiczne listy hubów, m.in. dchublist.org. Status, liczba użytkowników i rozmiar udostępnionych danych pochodzą z zewnętrznych źródeł i mogą być nieaktualne. HubListGlobal nie zastępuje lokalnej hublisty ani jej moderacji.</p>
        <form method="get" class="grid global-hublist-filters">
            <?php if ($polishOnly): ?><input type="hidden" name="polish" value="1"><?php endif; ?>
            <label class="field">Szukaj nazwy, hosta, kraju lub opisu
                <input type="search" name="q" value="<?= e($query) ?>" maxlength="100" placeholder="Nazwa lub domena">
            </label>
            <label class="field">Protokół
                <select name="protocol">
                    <option value="">Wszystkie protokoły</option>
                    <?php foreach (HUB_PROTOCOLS as $candidate): ?>
                        <option value="<?= e($candidate) ?>" <?= $protocol === $candidate ? 'selected' : '' ?>><?= e($candidate) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="field"><button type="submit">Szukaj</button> <a href="<?= $polishOnly ? 'global_hublist.php?polish=1' : 'global_hublist.php' ?>">Wyczyść</a></div>
        </form>
        <p class="muted global-hublist-summary"><strong><?= number_format($total, 0, ',', ' ') ?></strong> unikalnych hubów <span>·</span> <?= $sourceCount ?> aktywnych źródeł <span>·</span> <?= $pageSize ?> wpisów na stronę
            <?php if (is_string($lastUpdated)): ?> · ostatnia synchronizacja <?= e(utc_datetime($lastUpdated)) ?><?php endif; ?>
        </p>
        <div class="table-wrap global-hublist-table-wrap"><table class="global-hublist-table">
            <thead><tr><th>Hub</th><th>Protokół</th><th>Host huba</th><th>Użytkownicy</th><th>Share</th><th>Status</th><th>Źródło dodania</th></tr></thead>
            <tbody>
            <?php foreach ($hubs as $hub): ?>
                <?php
                $displayName = hub_display_text(
                    (string) $hub['name'],
                    (string) ($hub['local_hub_name'] ?: $hub['host'])
                );
                $hubSources = $sourceMap[(int) $hub['id']] ?? [];
                $detailsUrl = 'global_hub.php?id=' . (int) $hub['id'] . ($polishOnly ? '&polish=1' : '');
                $sourceStatus = trim((string) ($hub['remote_status'] ?? ''));
                $sourceStatusClass = match (strtolower($sourceStatus)) {
                    'online' => 'is-online',
                    'offline' => 'is-offline',
                    default => 'is-unchecked',
                };
                ?>
                <tr>
                    <td><strong><a class="hub-name" href="<?= e($detailsUrl) ?>"><?= e($displayName) ?></a></strong></td>
                    <td><?= protocol_badge((string) $hub['protocol']) ?></td>
                    <td><a class="address" href="<?= e(hub_address($hub)) ?>"><?= e($hub['host']) ?>:<?= (int) $hub['port'] ?></a></td>
                    <td><?= $hub['online_users'] === null ? '—' : number_format((int) $hub['online_users'], 0, ',', ' ') ?></td>
                    <td><?= e(pretty_bytes($hub['shared_bytes'] === null ? null : (int) $hub['shared_bytes'])) ?></td>
                    <td><span class="home-hub-status <?= e($sourceStatusClass) ?>"><?= e($sourceStatus !== '' ? $sourceStatus : 'Brak statusu') ?></span></td>
                    <td><?php if ($hubSources === []): ?>—<?php else: ?>
                        <?php foreach ($hubSources as $sourceIndex => $source): ?>
                            <?php if ($sourceIndex > 0): ?>, <?php endif; ?>
                            <?= e($source['source_name']) ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                        <?php if (admin_logged_in()): ?>
                            <form method="post" action="admin.php" onsubmit="return confirm('Ukryć ten hub na liście globalnej i polskich hubów? Dane synchronizacji pozostaną zachowane.');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="exclude_global_hub">
                                <input type="hidden" name="id" value="<?= (int) $hub['id'] ?>">
                                <input type="hidden" name="page" value="<?= $pageNumber ?>">
                                <input type="hidden" name="polish" value="<?= $polishOnly ? '1' : '0' ?>">
                                <button type="submit" class="button button-small">Usuń z list</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($hubs === []): ?><tr><td colspan="7" class="empty">Brak wpisów. Katalog zapełni się po pierwszej synchronizacji.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
        <?php if ($pages > 1): ?>
            <nav class="pager" aria-label="Strony globalnej hublisty">
                <?php if ($pageNumber > 1): ?><a href="?<?= e(http_build_query(array_merge($_GET, ['page' => $pageNumber - 1]))) ?>">← Poprzednie</a><?php endif; ?>
                <span class="muted">Strona <?= $pageNumber ?> z <?= $pages ?></span>
                <?php if ($pageNumber < $pages): ?><a href="?<?= e(http_build_query(array_merge($_GET, ['page' => $pageNumber + 1]))) ?>">Następne →</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
</main>
<?php page_end(); ?>
