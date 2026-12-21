<?php
declare(strict_types=1);

// Cron OVH (codziennie, PHP 8.4): php api/bin/backup.php   |   pierwsza kopia / test: --force
// Kopia powstaje co ~14 dni; w pozostałe dni skrypt tylko wypisuje termin następnej.
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$env = $_SERVER;
try {
    App\EnvFile::load($root); // ten sam plik konfiguracji co index.php
    $env = $_ENV + $_SERVER; // $_SERVER: zmienne z `docker run -e` (Dotenv ich nie nadpisuje)
    $config = App\Config::fromEnv($env);
    try {
        $db = App\Database::connect($config);
    } catch (Throwable $e) {
        throw App\Support\MongoUriRedactor::connectError($e, $config->mongoUri);
    }
    // Ta sama konstrukcja co przycisk w panelu admina (BACKUP_DIR, BACKUP_NOTIFY_EMAIL, podpowiedź <api>/backups).
    $service = App\Backup\BackupServiceFactory::create($config, $db, new App\Support\SystemClock(), $env, $root);
} catch (Throwable $e) {
    // STDERR trafia w raporcie crona OVH do e-maila - bez danych logowania do bazy.
    fwrite(STDERR, 'Kopia zapasowa NIEUDANA: ' . App\Support\MongoUriRedactor::message($e, (string) ($env['MONGO_URI'] ?? '')) . "\n");
    exit(1);
}

$result = $service->run(in_array('--force', $argv, true));
switch ($result->status) {
    case 'skipped':
        echo 'Kopia nie jest jeszcze potrzebna, następna od ' . $result->nextDue?->format('Y-m-d H:i') . ".\n";
        exit(0);
    case 'done':
        echo sprintf("Kopia zapasowa gotowa: %s (plików z uploads: %d).\n", $result->archivePath, $result->files);
        if ($result->message !== null) {
            fwrite(STDERR, $result->message . "\n");
            exit(1);
        }
        exit(0);
    default:
        fwrite(STDERR, 'Kopia zapasowa NIEUDANA: ' . $result->message . "\n");
        exit(1);
}
