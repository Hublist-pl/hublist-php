<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function health_response(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (!is_file(__DIR__ . '/config.php')) {
    health_response(503, ['status' => 'unavailable', 'reason' => 'not_configured']);
}

try {
    require_once __DIR__ . '/common.php';
    $pdo = db();
    $sourceRows = $pdo->query(
        'SELECT source_name,is_builtin,last_checked_at,last_error
         FROM global_hub_feed_sources WHERE is_active=1 ORDER BY is_builtin DESC,source_name'
    )->fetchAll();
    $hubCount = (int) $pdo->query('SELECT COUNT(*) FROM global_hubs')->fetchColumn();
    $lastSync = $pdo->query(
        "SELECT MAX(created_at) FROM application_error_logs
         WHERE component='global_hublist_sync' AND severity='info'"
    )->fetchColumn();
    $sourceFailures = [];
    $uncheckedSources = 0;
    foreach ($sourceRows as $index => $source) {
        $error = is_string($source['last_error']) ? $source['last_error'] : null;
        if ($source['last_checked_at'] === null) {
            $uncheckedSources++;
        }
        if ($error !== null && $error !== '') {
            $sourceFailures[] = [
                'source' => (int) $source['is_builtin'] === 1
                    ? (string) $source['source_name']
                    : 'Dodatkowe źródło ' . ($index + 1),
                'code' => public_sync_error_code($error),
                'last_checked_at' => $source['last_checked_at'],
            ];
        }
    }

    $status = $sourceRows === [] ? 'no_sources'
        : ($uncheckedSources === count($sourceRows) && $lastSync === false ? 'not_run'
            : ($sourceFailures !== [] ? 'attention' : 'ok'));
    health_response(200, [
        'status' => $status,
        'database' => 'ok',
        'active_sources' => count($sourceRows),
        'sources_not_checked' => $uncheckedSources,
        'sources_with_errors' => count($sourceFailures),
        'source_errors' => $sourceFailures,
        'global_hubs' => $hubCount,
        'last_successful_sync' => $lastSync ?: null,
    ]);
} catch (Throwable $exception) {
    error_log('Hublist public health check failed: ' . $exception->getMessage());
    health_response(503, ['status' => 'unavailable', 'reason' => 'check_failed']);
}
