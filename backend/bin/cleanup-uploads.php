<?php
declare(strict_types=1);

// Cron OVH (raz na dobę): php api/bin/cleanup-uploads.php   |   test: --dry-run
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$env = $_SERVER;
$dry = in_array('--dry-run', $argv, true);
try {
    App\EnvFile::load($root); // ten sam plik konfiguracji co index.php
    $env = $_ENV + $_SERVER; // $_SERVER: zmienne z `docker run -e` (Dotenv ich nie nadpisuje)
    $config = App\Config::fromEnv($env);
    try {
        $db = App\Database::connect($config);
    } catch (Throwable $e) {
        throw App\Support\MongoUriRedactor::connectError($e, $config->mongoUri);
    }
    $cleaner = new App\Upload\UploadCleaner($db, $config, new App\Support\SystemClock());
    $removed = $cleaner->run($dry, in_array('--force', $argv, true));
} catch (Throwable $e) {
    // STDERR trafia w raporcie crona OVH do e-maila - bez danych logowania do bazy.
    fwrite(STDERR, App\Support\MongoUriRedactor::message($e, (string) ($env['MONGO_URI'] ?? '')) . "\n");
    exit(1);
}
echo count($removed) . ' plików ' . ($dry ? 'do usunięcia (dry-run)' : 'usunięto') . "\n" . implode("\n", $removed) . "\n";
if ($cleaner->failed() !== []) {
    fwrite(STDERR, "Nie udało się usunąć:\n" . implode("\n", $cleaner->failed()) . "\n");
    exit(1);
}
