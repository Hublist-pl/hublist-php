<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/imports.php';

$lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
    . 'hublist-global-sync-' . hash('sha256', __DIR__) . '.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Inna synchronizacja HubListGlobal jest już uruchomiona.\n");
    exit(1);
}

try {
    $pdo = db();
    $result = sync_global_hublist($pdo);
    printf(
        "%s Global HubList: źródła=%d, wpisy źródłowe=%d, powiązania=%d\n",
        gmdate('c'),
        $result['feeds'],
        $result['hubs_seen'],
        $result['source_links']
    );
    foreach ($result['errors'] as $error) {
        fwrite(STDERR, $error . PHP_EOL);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Global HubList sync error: ' . $exception->getMessage() . PHP_EOL);
    if (isset($pdo) && $pdo instanceof PDO) {
        try {
            log_application_event($pdo, 'error', 'global_hublist_sync', $exception->getMessage(), $exception);
        } catch (Throwable $loggingException) {
            error_log('Hublist could not save a CLI sync error: ' . $loggingException->getMessage());
        }
    }
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
