<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Ta metoda żądania nie jest obsługiwana.');
}

$fileName = 'PanelDirectConnect-Client-Demo-Windows.zip';
$filePath = __DIR__ . DIRECTORY_SEPARATOR . $fileName;
if (!is_file($filePath) || is_link($filePath) || !is_readable($filePath)) {
    error_log('Panel Direct Connect Client Demo download archive is missing or unreadable.');
    http_response_code(404);
    exit('Demo klienta DC nie jest obecnie dostępne.');
}

$pdo = db();
$stmt = $pdo->prepare("UPDATE demo_download_stats
    SET request_count=request_count+1,last_requested_at=UTC_TIMESTAMP()
    WHERE download_key=?");
$stmt->execute(['panel-direct-connect-client-demo-windows']);

header('Content-Type: application/zip');
header('Content-Length: ' . (string) filesize($filePath));
header('Content-Disposition: attachment; filename="' . $fileName . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($filePath);
exit;
