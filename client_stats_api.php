<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$pdo = db();
$clients = $pdo->query(
    "SELECT c.client_name,c.client_version,SUM(c.user_count) AS observed_users,
        COUNT(DISTINCT c.endpoint_key) AS hubs,MAX(s.observed_at) AS latest
     FROM observed_hub_client_stats c
     JOIN observed_hub_snapshots s ON s.endpoint_key=c.endpoint_key
     WHERE s.observed_at>=UTC_TIMESTAMP()-INTERVAL 24 HOUR
     GROUP BY c.client_name,c.client_version
     ORDER BY observed_users DESC,c.client_name,c.client_version"
)->fetchAll();

echo json_encode(
    ['clients' => $clients],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
