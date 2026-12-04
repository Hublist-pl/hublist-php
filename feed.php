<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

$format = is_string($_GET['format'] ?? null) ? strtolower($_GET['format']) : 'xml';
if (!in_array($format, ['xml', 'bz2'], true)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("Nieznany format. Użyj ?format=xml lub ?format=bz2.\n");
}

security_headers();
try {
    $pdo = db();
    $hubs = $pdo->query(
        "SELECT h.id,h.name,h.protocol,h.host,h.port,h.description,h.hub_server_description,
                h.hub_owner,h.website,h.hub_min_share,h.hub_min_slots,h.hub_max_hubs,h.hub_max_users,
                h.online_users,h.shared_bytes,h.country,h.pinger_status,
                (SELECT ROUND(100 * AVG(p.is_online), 2) FROM ping_history p
                 WHERE p.hub_id=h.id AND p.checked_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY) AS reliability,
                (SELECT ROUND(AVG(r.rating), 1) FROM hub_reviews r WHERE r.hub_id=h.id) AS rating
         FROM hubs h WHERE h.status='approved' ORDER BY h.name ASC"
    )->fetchAll();
    if ($hubs !== []) {
        $hubIds = array_column($hubs, 'id');
        $placeholders = implode(',', array_fill(0, count($hubIds), '?'));
        $endpointStmt = $pdo->prepare(
            "SELECT hub_id,protocol,host,port FROM hub_endpoints
             WHERE hub_id IN ($placeholders) ORDER BY hub_id,sort_order,id"
        );
        $endpointStmt->execute($hubIds);
        $endpointsByHub = [];
        foreach ($endpointStmt->fetchAll() as $endpoint) {
            $endpointsByHub[(string) $endpoint['hub_id']][] = $endpoint;
        }
        foreach ($hubs as &$hub) {
            $endpoints = $endpointsByHub[(string) $hub['id']] ?? [[
                'protocol' => $hub['protocol'],
                'host' => $hub['host'],
                'port' => $hub['port'],
            ]];
            $protocols = array_values(array_unique(array_column($endpoints, 'protocol')));
            $hub['protocols'] = implode(', ', $protocols);
            $hub['endpoints'] = implode(' | ', array_map('hub_address', $endpoints));
        }
        unset($hub);
    }
    $xml = build_hublist_xml($hubs);
    if ($format === 'bz2') {
        if (!function_exists('bzcompress')) {
            throw new RuntimeException('Kompresja BZip2 nie jest włączona na serwerze.');
        }
        $body = bzcompress($xml, 9);
        if (!is_string($body)) {
            throw new RuntimeException('Nie udało się skompresować listy hubów.');
        }
        header('Content-Type: application/x-bzip2');
        header('Content-Disposition: attachment; filename="hublist.xml.bz2"');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: public, max-age=300');
        echo $body;
        exit;
    }

    header('Content-Type: text/xml; charset=UTF-8');
    header('Content-Disposition: attachment; filename="hublist.xml"');
    header('Cache-Control: public, max-age=300');
    echo $xml;
} catch (Throwable $exception) {
    error_log('Hublist XML feed failed: ' . $exception->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Nie można wygenerować feedu hublisty. Sprawdź konfigurację serwera.\n";
}
