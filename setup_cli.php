<?php
declare(strict_types=1);

// CLI-only entry point used by the Panel Direct Connect installer to perform
// an unattended Hublist.pl setup (the same steps as submitting setup.php's
// form, via the shared install_hublist_database() function). It is safe to
// leave in the web root: it refuses to run outside the CLI SAPI and, like
// setup.php, refuses to run once config.php already exists.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Ten skrypt można uruchomić wyłącznie z wiersza poleceń.');
}

require_once __DIR__ . '/common.php';

$inputPath = $argv[1] ?? null;
$outputPath = $argv[2] ?? null;
if ($inputPath === null || !is_file($inputPath) || $outputPath === null) {
    fwrite(STDERR, "Użycie: php setup_cli.php <plik_wejsciowy.json> <plik_wyjsciowy.json>\n");
    exit(1);
}

$input = json_decode((string) file_get_contents($inputPath), true);
if (!is_array($input)) {
    file_put_contents($outputPath, json_encode(['success' => false, 'error' => 'Nieprawidłowy format pliku wejściowego.']));
    exit(1);
}

try {
    install_hublist_database(
        (string) ($input['db_host'] ?? ''),
        (string) ($input['db_port'] ?? ''),
        (string) ($input['db_name'] ?? ''),
        (string) ($input['db_user'] ?? ''),
        (string) ($input['db_password'] ?? ''),
        (string) ($input['admin_user'] ?? ''),
        (string) ($input['admin_password'] ?? ''),
        (string) ($input['admin_confirm'] ?? '')
    );
    file_put_contents($outputPath, json_encode(['success' => true]));
} catch (Throwable $exception) {
    $error = $exception->getMessage();
    $cause = $exception->getPrevious();
    if ($cause instanceof PDOException) {
        $error .= ' Szczegóły MySQL: ' . $cause->getMessage();
    }
    file_put_contents($outputPath, json_encode(['success' => false, 'error' => $error]));
    exit(1);
}
