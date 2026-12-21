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
    $backupDir = trim((string) ($env['BACKUP_DIR'] ?? '')) !== '' ? (string) $env['BACKUP_DIR'] : App\Backup\BackupDir::default($root);
    $email = trim((string) ($env['BACKUP_NOTIFY_EMAIL'] ?? ''));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException('BACKUP_NOTIFY_EMAIL nie jest poprawnym adresem e-mail.');
    }
    $notifier = $email === '' ? new App\Backup\NullNotifier() : new App\Backup\PhpMailNotifier($email);
    // Podpowiedź przy open_basedir: katalog wewnątrz folderu strony, chroniony przez api/backups/.htaccess.
    $service = new App\Backup\BackupService($db, $config->uploadDir, $backupDir, new App\Support\SystemClock(), $notifier, $root . '/backups');
} catch (Throwable $e) {
    // STDERR trafia w raporcie crona OVH do e-maila - bez danych logowania do bazy.
    fwrite(STDERR, 'Kopia zapasowa NIEUDANA: ' . App\Support\MongoUriRedactor::redact($e->getMessage(), (string) ($env['MONGO_URI'] ?? '')) . "\n");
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
